<?php

namespace app\service;

use app\model\GameType;
use app\model\Machine;
use app\model\MachineSpinActivity;
use app\model\Player;
use app\model\PlayerDeliveryRecord;
use app\model\PlayerPoints;
use app\model\PlayerPointsRecord;
use app\model\PlayerSpinRewardRecord;
use app\model\PlayerSpinSession;
use support\Db;
use support\Log;
use support\Redis;
use Throwable;

/**
 * 轉數獎勵活動服務
 *
 * 對外統一入口：
 *   SpinRewardService::handleTurnChange(Machine $machine, int $playerId, int $spinDelta = 1)
 * 轉數變化時呼叫即可；內部封裝：
 *   - 活動匹配（Redis 快取，不每次查 DB）
 *   - 當局 Session（Redis Hash 熱資料，不每轉寫 DB）
 *   - 累計轉數與門檻判斷（每 N 轉重複觸發）
 *   - 發放積分 / 餘額（含帳變、積分紀錄、獎勵記錄）
 *   - 客戶端 WS 通知
 *
 * 當局活動記錄清理（棄台 / 下分 / 換台 / 掉線 / 管理員踢台）統一呼叫：
 *   SpinRewardService::clearActivityRecord($machine, $playerId, $endReason)
 * 掉線可直接呼叫：
 *   SpinRewardService::onMachineOffline($machine, $playerId)
 */
class SpinRewardService
{
    private const SESSION_KEY_PREFIX     = 'spin:session:player:';
    private const ACTIVITY_CACHE_PREFIX  = 'spin:activity:match:';
    private const ACTIVITY_CACHE_NONE    = '__NONE__';
    private const REWARD_CLAIM_PREFIX    = 'spin:reward:claim:';

    /** 活動匹配快取 TTL（秒） */
    private const ACTIVITY_CACHE_TTL = 60;
    /** 行程內活動快取 TTL（秒） */
    private const ACTIVITY_LOCAL_TTL = 5;
    /** Session Redis TTL（秒） */
    private const SESSION_TTL = 86400;
    /** 獎勵防重 claim TTL（秒） */
    private const REWARD_CLAIM_TTL = 3600;

    /** @var array<string, array{expires_at:int, value:array|null}> */
    private static array $activityLocalCache = [];

    /**
     * 轉數變化統一入口
     *
     * @param Machine $machine   機台
     * @param int     $playerId  玩家 ID
     * @param int     $spinDelta 本次增加轉數（通常為 1）
     * @return array{
     *     active:bool,
     *     session_id?:int,
     *     activity_id?:int,
     *     spin_count?:int,
     *     reward_times?:int,
     *     reward_triggered?:bool,
     *     rewards?:array
     * }
     */
    public static function handleTurnChange(Machine $machine, int $playerId, $spinDelta = 1): array
    {
        $spinDelta = (int)$spinDelta;
        $empty = [
            'active'           => false,
            'session_id'       => 0,
            'activity_id'      => 0,
            'spin_count'       => 0,
            'reward_times'     => 0,
            'reward_triggered' => false,
            'rewards'          => [],
        ];

        if ($playerId <= 0 || $spinDelta <= 0) {
            return $empty;
        }
        if (!in_array((int)$machine->type, [GameType::TYPE_SLOT, GameType::TYPE_STEEL_BALL], true)) {
            return $empty;
        }

        try {
            $redis = Redis::connection()->client();
            $key   = self::sessionKey($playerId, (int)$machine->id);
            $now   = time();

            $session = $redis->hGetAll($key);
            if (empty($session) || empty($session['session_id'])) {
                $session = [];
            } elseif (self::shouldResetSession($session, $now)) {
                // 活動已到期 → 清理舊局活動記錄，重新匹配
                self::clearActivityRecord($machine, $playerId, PlayerSpinSession::END_REASON_OFFLINE, (int)$session['session_id']);
                $session = [];
            }

            if (empty($session)) {
                $activity = self::resolveActiveActivity($machine, $playerId);
                if (!$activity) {
                    return $empty;
                }
                $session = self::createSession($machine, $playerId, $activity);
                if (!$session) {
                    return $empty;
                }
            }

            // 原子累加當局轉數（Redis Hash，不寫 DB）
            $spinCount = (int)$redis->hIncrBy($key, 'spin_count', $spinDelta);
            $redis->hSet($key, 'last_spin_at', (string)$now);
            $redis->expire($key, self::SESSION_TTL);

            $threshold     = max(1, (int)$session['spin_threshold']);
            $rewardTimes   = (int)$redis->hGet($key, 'reward_times');
            $expectedTimes = intdiv($spinCount, $threshold);

            $rewards        = [];
            $rewardTriggered = false;

            if ($expectedTimes > $rewardTimes) {
                for ($cycle = $rewardTimes + 1; $cycle <= $expectedTimes; $cycle++) {
                    $result = self::issueCycleReward(
                        $machine,
                        $playerId,
                        $session,
                        $cycle,
                        $cycle * $threshold,
                        $spinCount
                    );

                    if ($result === null) {
                        // 發獎失敗或已被其他流程處理，停止本次循環；下一個轉數會再次嘗試
                        break;
                    }
                    if (!empty($result['duplicate'])) {
                        $redis->hSet($key, 'reward_times', (string)$cycle);
                        $rewardTimes = $cycle;
                        continue;
                    }

                    $rewards[]       = $result;
                    $rewardTriggered = true;
                    $redis->hSet($key, 'reward_times', (string)$cycle);
                }
            }

            return [
                'active'           => true,
                'session_id'       => (int)$session['session_id'],
                'activity_id'      => (int)$session['activity_id'],
                'spin_count'       => $spinCount,
                'reward_times'     => (int)$redis->hGet($key, 'reward_times'),
                'reward_triggered' => $rewardTriggered,
                'rewards'          => $rewards,
            ];
        } catch (Throwable $e) {
            // 獎勵流程任何錯誤都不可影響遊戲主流程
            Log::warning('SpinRewardService::handleTurnChange 失敗（不影響遊戲）', [
                'machine_id' => $machine->id,
                'player_id'  => $playerId,
                'spin_delta' => $spinDelta,
                'error'      => $e->getMessage(),
            ]);

            return $empty;
        }
    }

    /**
     * 統一清理玩家當局活動記錄（棄台 / 下分 / 換台 / 掉線 / 管理員強制踢台共用）
     *
     * 會將進行中的 player_spin_session 設為已結束、刪除 Redis 當局 Session，
     * 並清除該玩家／機台的活動匹配快取，讓下一局重新匹配活動。
     *
     * @param Machine $machine
     * @param int     $playerId
     * @param int     $endReason PlayerSpinSession::END_REASON_*
     * @param int|null $sessionId 已知的 session_id（可選）
     */
    public static function clearActivityRecord(
        Machine $machine,
        int $playerId,
        int $endReason = PlayerSpinSession::END_REASON_LEAVE,
        ?int $sessionId = null
    ): void {
        try {
            $redis = Redis::connection()->client();
            $key   = self::sessionKey($playerId, (int)$machine->id);
            $hash  = $redis->hGetAll($key);

            $spinCount   = null;
            $rewardTimes = null;
            if (!empty($hash)) {
                if (!empty($hash['session_id'])) {
                    $sessionId = (int)$hash['session_id'];
                }
                if (isset($hash['spin_count'])) {
                    $spinCount = (int)$hash['spin_count'];
                }
                if (isset($hash['reward_times'])) {
                    $rewardTimes = (int)$hash['reward_times'];
                }
            }

            $now = date('Y-m-d H:i:s');
            $update = [
                'status'     => PlayerSpinSession::STATUS_ENDED,
                'ended_at'   => $now,
                'end_reason' => $endReason,
                'updated_at' => $now,
            ];
            if ($spinCount !== null) {
                $update['spin_count'] = $spinCount;
            }
            if ($rewardTimes !== null) {
                $update['reward_times'] = $rewardTimes;
            }

            $query = PlayerSpinSession::query()
                ->where('status', PlayerSpinSession::STATUS_ACTIVE);

            if ($sessionId) {
                $query->where('id', $sessionId);
            } else {
                $query->where('player_id', $playerId)->where('machine_id', (int)$machine->id);
            }
            $query->update($update);

            // 清除 Redis 當局 Session 與活動匹配快取，避免下一局沿用舊資料
            $redis->del($key);
            $redis->del(self::ACTIVITY_CACHE_PREFIX . (int)$machine->id . ':' . $playerId);
            unset(self::$activityLocalCache[(int)$machine->id . ':' . $playerId]);
        } catch (Throwable $e) {
            Log::warning('SpinRewardService::clearActivityRecord 失敗', [
                'machine_id' => $machine->id,
                'player_id'  => $playerId,
                'end_reason' => $endReason,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * 保留舊方法名稱，內部轉呼叫統一清理方法
     */
    public static function endSession(
        Machine $machine,
        int $playerId,
        int $endReason = PlayerSpinSession::END_REASON_LEAVE,
        ?int $sessionId = null
    ): void {
        self::clearActivityRecord($machine, $playerId, $endReason, $sessionId);
    }

    /**
     * 機台掉線時可用：與棄台／下分相同，以「掉線/中斷」原因清理當局活動記錄
     */
    public static function onMachineOffline(Machine $machine, int $playerId): void
    {
        self::clearActivityRecord($machine, $playerId, PlayerSpinSession::END_REASON_OFFLINE);
    }

    /**
     * 清理活動列表快取（後台修改/停用活動時，若有需要可由外部呼叫）
     */
    public static function clearActivityCache(?int $machineId = null): void
    {
        self::$activityLocalCache = [];
        // Redis 快取依 TTL 自動失效，這裡不主動 SCAN 清除，避免高頻操作
    }

    private static function sessionKey(int $playerId, int $machineId): string
    {
        return self::SESSION_KEY_PREFIX . $playerId . ':machine:' . $machineId;
    }

    /**
     * Session 是否應重置
     */
    private static function shouldResetSession(array $session, int $now): bool
    {
        if (empty($session['spin_threshold']) || empty($session['reward_type'])) {
            return true;
        }
        $endTs = (int)($session['activity_end_ts'] ?? 0);
        if ($endTs > 0 && $now > $endTs) {
            return true;
        }
        return false;
    }

    /**
     * 建立新當局 Session（Redis + DB）
     */
    private static function createSession(Machine $machine, int $playerId, array $activity): ?array
    {
        $now    = time();
        $nowStr = date('Y-m-d H:i:s', $now);

        Db::beginTransaction();
        try {
            // 同一玩家只保留一個進行中 Session（換台/舊局殘留時先結束）
            $oldSessions = PlayerSpinSession::query()
                ->where('player_id', $playerId)
                ->where('status', PlayerSpinSession::STATUS_ACTIVE)
                ->get(['id', 'machine_id']);
            PlayerSpinSession::query()
                ->where('player_id', $playerId)
                ->where('status', PlayerSpinSession::STATUS_ACTIVE)
                ->update([
                    'status'     => PlayerSpinSession::STATUS_ENDED,
                    'ended_at'   => $nowStr,
                    'end_reason' => PlayerSpinSession::END_REASON_OFFLINE,
                    'updated_at' => $nowStr,
                ]);

            $row = PlayerSpinSession::create([
                'player_id'          => $playerId,
                'machine_id'         => (int)$machine->id,
                'activity_id'        => (int)$activity['id'],
                'spin_count'         => 0,
                'reward_times'       => 0,
                'session_started_at' => $nowStr,
                'last_spin_at'       => $nowStr,
                'status'             => PlayerSpinSession::STATUS_ACTIVE,
            ]);
            Db::commit();

            // 清除舊機台的 Redis Session（避免玩家回到舊機台誤沿用舊局）
            try {
                $redisClient = Redis::connection()->client();
                foreach ($oldSessions as $oldSession) {
                    if ((int)$oldSession->machine_id !== (int)$machine->id) {
                        $redisClient->del(self::sessionKey($playerId, (int)$oldSession->machine_id));
                    }
                }
            } catch (Throwable $ignore) {
            }
        } catch (Throwable $e) {
            Db::rollBack();
            Log::warning('SpinRewardService::createSession 失敗', [
                'machine_id' => $machine->id,
                'player_id'  => $playerId,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        $key = self::sessionKey($playerId, (int)$machine->id);
        $fields = [
            'session_id'      => (string)$row->id,
            'player_id'       => (string)$playerId,
            'machine_id'      => (string)$machine->id,
            'activity_id'     => (string)$activity['id'],
            'activity_name'   => (string)$activity['name'],
            'department_id'   => (string)($activity['department_id'] ?? 0),
            'spin_threshold'  => (string)$activity['spin_threshold'],
            'reward_type'     => (string)$activity['reward_type'],
            'reward_points'   => (string)$activity['reward_points'],
            'reward_amount'   => (string)$activity['reward_amount'],
            'activity_end_ts' => (string)($activity['activity_end_ts'] ?? 0),
            'spin_count'      => '0',
            'reward_times'    => '0',
            'started_at'      => (string)$now,
            'last_spin_at'    => (string)$now,
        ];

        try {
            $redis = Redis::connection()->client();
            $redis->hMSet($key, $fields);
            $redis->expire($key, self::SESSION_TTL);
        } catch (Throwable $e) {
            Log::warning('SpinRewardService::createSession 寫入 Redis 失敗', [
                'machine_id' => $machine->id,
                'player_id'  => $playerId,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        // 轉成 string 陣列回傳，與 hGetAll 結構一致
        return $fields;
    }

    /**
     * 匹配玩家目前可參與的進行中活動（Redis + 行程內快取，避免每轉查 DB）
     */
    private static function resolveActiveActivity(Machine $machine, int $playerId): ?array
    {
        $cacheKey  = self::ACTIVITY_CACHE_PREFIX . $machine->id . ':' . $playerId;
        $localKey  = $machine->id . ':' . $playerId;
        $now       = time();

        // 行程內快取（高頻轉數變化時優先命中，不查 Redis / DB）
        if (isset(self::$activityLocalCache[$localKey])) {
            $entry = self::$activityLocalCache[$localKey];
            if ($entry['expires_at'] > $now) {
                return $entry['value'];
            }
        }

        // Redis 快取
        try {
            $redis = Redis::connection()->client();
            $cached = $redis->get($cacheKey);
            if ($cached !== false && $cached !== null) {
                $value = $cached === self::ACTIVITY_CACHE_NONE ? null : json_decode($cached, true);
                self::$activityLocalCache[$localKey] = [
                    'expires_at' => $now + self::ACTIVITY_LOCAL_TTL,
                    'value'      => is_array($value) ? $value : null,
                ];
                return is_array($value) ? $value : null;
            }
        } catch (Throwable $e) {
            // Redis 異常時退回 DB（不影響主流程）
            Log::warning('SpinRewardService::resolveActiveActivity Redis 讀取失敗', [
                'machine_id' => $machine->id,
                'player_id'  => $playerId,
                'error'      => $e->getMessage(),
            ]);
        }

        // Cache miss：才查玩家與活動（每個玩家+機台最多每 60 秒一次）
        $player = Player::find($playerId);
        if (!$player) {
            return null;
        }
        $storeId = (int)($player->store_admin_id ?? 0);

        $nowStr = date('Y-m-d H:i:s', $now);
        // 機台線上／線下以 machine_category.machine_source 為準（快取未命中時才讀取）
        $machineSource = (int)($machine->machineCategory->machine_source ?? $machine->machine_source);
        $activity = MachineSpinActivity::query()
            ->where('department_id', (int)$player->department_id)
            ->where('machine_cate_id', (int)$machine->cate_id)
            ->where('machine_source', $machineSource)
            ->where('status', MachineSpinActivity::STATUS_ENABLED)
            ->where(function ($q) use ($nowStr) {
                $q->whereNull('start_time')->orWhere('start_time', '<=', $nowStr);
            })
            ->where(function ($q) use ($nowStr) {
                $q->whereNull('end_time')->orWhere('end_time', '>=', $nowStr);
            })
            ->whereExists(function ($q) use ($storeId) {
                $q->select(Db::raw(1))
                    ->from('machine_spin_activity_store')
                    ->whereColumn('machine_spin_activity_store.activity_id', 'machine_spin_activity.id')
                    ->where('machine_spin_activity_store.store_admin_id', $storeId);
            })
            ->orderByDesc('id')
            ->first();

        $value = null;
        if ($activity) {
            $value = [
                'id'              => (int)$activity->id,
                'name'            => (string)$activity->name,
                'department_id'   => (int)$activity->department_id,
                'machine_cate_id' => (int)$activity->machine_cate_id,
                'machine_source'  => (int)$activity->machine_source,
                'spin_threshold'  => (int)$activity->spin_threshold,
                'reward_type'     => (int)$activity->reward_type,
                'reward_points'   => (float)$activity->reward_points,
                'reward_amount'   => (float)$activity->reward_amount,
                'activity_end_ts' => $activity->end_time ? (int)strtotime($activity->end_time) : 0,
            ];
        }

        // 寫回 Redis 快取（null 也快取，避免無活動時每轉查 DB）
        try {
            $redis = Redis::connection()->client();
            $redis->setex($cacheKey, self::ACTIVITY_CACHE_TTL, $value ? json_encode($value, JSON_UNESCAPED_UNICODE) : self::ACTIVITY_CACHE_NONE);
        } catch (Throwable $e) {
            // ignore
        }
        self::$activityLocalCache[$localKey] = [
            'expires_at' => $now + self::ACTIVITY_LOCAL_TTL,
            'value'      => $value,
        ];

        return $value;
    }

    /**
     * 發放單次門檻獎勵（一個 DB 事務完成：積分/餘額 + 獎勵記錄 + Session 更新）
     */
    private static function issueCycleReward(
        Machine $machine,
        int $playerId,
        array $session,
        int $cycle,
        int $triggerCount,
        int $currentSpinCount
    ): ?array {
        $sessionId = (int)$session['session_id'];
        $claimKey  = self::REWARD_CLAIM_PREFIX . $sessionId . ':' . $cycle;

        try {
            $redis = Redis::connection()->client();
            if (!$redis->set($claimKey, '1', ['NX', 'EX' => self::REWARD_CLAIM_TTL])) {
                // 已被處理或正在處理；交給後續檢查（DB 已有記錄時視為 duplicate）
                $exists = PlayerSpinRewardRecord::where('session_id', $sessionId)->where('reward_times', $cycle)->exists();
                return $exists ? ['duplicate' => true] : null;
            }
        } catch (Throwable $e) {
            Log::warning('SpinRewardService::issueCycleReward Redis claim 失敗', [
                'session_id' => $sessionId,
                'cycle'      => $cycle,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        $rewardType   = (int)$session['reward_type'];
        $rewardPoints = round((float)$session['reward_points'], 2);
        $rewardAmount = round((float)$session['reward_amount'], 2);
        $issuePoints  = in_array($rewardType, [MachineSpinActivity::REWARD_TYPE_POINTS, MachineSpinActivity::REWARD_TYPE_BOTH], true)
            && $rewardPoints > 0;
        $issueBalance = in_array($rewardType, [MachineSpinActivity::REWARD_TYPE_BALANCE, MachineSpinActivity::REWARD_TYPE_BOTH], true)
            && $rewardAmount > 0;

        $pointsResult   = null;
        $balanceResult  = null;
        $recordId       = 0;

        // 先把 Redis 未同步的積分落賬到 MySQL，避免加點時被舊值覆蓋
        if ($issuePoints) {
            try {
                self::flushPlayerPointsToMySQL($playerId);
            } catch (Throwable $e) {
                Log::warning('SpinRewardService::issueCycleReward flush 積分快照失敗', [
                    'player_id' => $playerId,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        Db::beginTransaction();
        try {
            /** @var PlayerSpinSession|null $sessionRow */
            $sessionRow = PlayerSpinSession::query()->lockForUpdate()->find($sessionId);
            if (!$sessionRow || (int)$sessionRow->status !== PlayerSpinSession::STATUS_ACTIVE) {
                throw new \RuntimeException('spin_session_not_found_or_ended');
            }

            $exists = PlayerSpinRewardRecord::query()
                ->where('session_id', $sessionId)
                ->where('reward_times', $cycle)
                ->exists();
            if ($exists) {
                Db::rollBack();
                return ['duplicate' => true];
            }

            $player = Player::find($playerId);
            if (!$player) {
                throw new \RuntimeException('player_not_found');
            }

            $activityName = (string)($session['activity_name'] ?? '');
            $tradeno      = 'spin_' . $sessionId . '_' . $cycle;
            $remark       = "轉數獎勵活動「{$activityName}」累計 {$triggerCount} 轉獎勵";

            if ($issuePoints) {
                $pointsResult = self::addPointsInsideTransaction($player, $rewardPoints, $sessionId, $cycle, $triggerCount, $activityName);
            }

            $nowStr = date('Y-m-d H:i:s');
            // 餘額獎勵比照紅包牆：DB 事務提交後才加款並寫入帳變紀錄
            $record = PlayerSpinRewardRecord::create([
                'player_id'          => $playerId,
                'activity_id'        => (int)$session['activity_id'],
                'machine_id'         => (int)$machine->id,
                'session_id'         => $sessionId,
                'spin_count_trigger' => $triggerCount,
                'reward_times'       => $cycle,
                'reward_type'        => $rewardType,
                'reward_points'      => $issuePoints ? $rewardPoints : 0,
                'reward_amount'      => $issueBalance ? $rewardAmount : 0,
                'delivery_record_id' => null,
                'points_record_id'   => $pointsResult['points_record_id'] ?? null,
                'created_at'         => $nowStr,
            ]);
            $recordId = (int)$record->id;

            // 發獎時才同步 Session 的 DB 統計（高頻轉數不逐筆寫 DB）
            $sessionRow->spin_count   = max((int)$sessionRow->spin_count, $currentSpinCount);
            $sessionRow->reward_times = $cycle;
            $sessionRow->last_spin_at = $nowStr;
            $sessionRow->save();

            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            try {
                Redis::connection()->client()->del($claimKey);
            } catch (Throwable $ignore) {
            }
            Log::error('SpinRewardService::issueCycleReward 發獎失敗', [
                'player_id'  => $playerId,
                'machine_id' => $machine->id,
                'session_id' => $sessionId,
                'cycle'      => $cycle,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        // 事務提交後同步積分 Redis 快取
        if ($pointsResult) {
            try {
                self::syncPointsCacheAfterAdd($playerId, $rewardPoints);
            } catch (Throwable $e) {
                Log::warning('SpinRewardService::issueCycleReward 同步積分快取失敗', [
                    'player_id' => $playerId,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        // 錢包加款與帳變紀錄必須在 DB 事務提交後才執行，
        // 避免 DB 後續 rollback 時 Redis 餘額已增加、WS 已推播但 DB 沒有紀錄。
        if ($issueBalance) {
            try {
                $balanceResult = self::addBalanceAfterCommit(
                    $playerId,
                    $rewardAmount,
                    $tradeno,
                    $remark,
                    $recordId
                );
            } catch (Throwable $e) {
                // 錢包加款失敗：錢包未入帳，將獎勵紀錄的餘額歸零，避免帳面與實際不符
                try {
                    PlayerSpinRewardRecord::where('id', $recordId)->update(['reward_amount' => 0]);
                } catch (Throwable $ignore) {
                }
                Log::critical('SpinRewardService::issueCycleReward 餘額發放失敗（需人工處理）', [
                    'player_id'  => $playerId,
                    'machine_id' => $machine->id,
                    'session_id' => $sessionId,
                    'cycle'      => $cycle,
                    'record_id'  => $recordId,
                    'amount'     => $rewardAmount,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        $reward = [
            'record_id'          => $recordId,
            'session_id'         => $sessionId,
            'activity_id'        => (int)$session['activity_id'],
            'activity_name'      => (string)($session['activity_name'] ?? ''),
            'machine_id'         => (int)$machine->id,
            'spin_count'         => $currentSpinCount,
            'spin_count_trigger' => $triggerCount,
            'reward_times'       => $cycle,
            'reward_type'        => $rewardType,
            'reward_points'      => $issuePoints ? $rewardPoints : 0,
            'reward_amount'      => $balanceResult ? $rewardAmount : 0,
            'points_record_id'   => $pointsResult['points_record_id'] ?? null,
            'delivery_record_id' => $balanceResult['delivery_record_id'] ?? null,
            'available_points'   => $pointsResult['available_points'] ?? null,
            'total_points'       => $pointsResult['total_points'] ?? null,
            'balance'            => $balanceResult['balance'] ?? null,
        ];

        self::pushRewardNotice($playerId, $reward);

        return $reward;
    }

    /**
     * 發放積分（於 issueCycleReward 的 DB 事務內）
     */
    private static function addPointsInsideTransaction(
        Player $player,
        float $points,
        int $sessionId,
        int $cycle,
        int $triggerCount,
        string $activityName
    ): array {
        $points = round($points, 4);
        if ($points <= 0) {
            throw new \RuntimeException('invalid_points');
        }

        $playerPoints = PlayerPoints::getOrCreate((int)$player->id, (int)($player->department_id ?? 0));
        $before       = (float)$playerPoints->available_points;
        $version      = (int)$playerPoints->version;
        $pointsStr    = number_format($points, 4, '.', '');

        $affected = PlayerPoints::query()
            ->where('id', $playerPoints->id)
            ->where('version', $version)
            ->update([
                'available_points' => Db::raw('available_points + ' . $pointsStr),
                'total_points'     => Db::raw('total_points + ' . $pointsStr),
                'version'          => $version + 1,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);
        if ($affected === 0) {
            throw new \RuntimeException('points_optimistic_lock');
        }
        $playerPoints->refresh();

        $remark = "轉數獎勵活動「{$activityName}」累計 {$triggerCount} 轉贈送積分";
        $record = PlayerPointsRecord::create([
            'player_id'     => (int)$player->id,
            'department_id' => (int)($playerPoints->department_id ?? $player->department_id ?? 0),
            'type'          => PlayerPointsRecord::TYPE_SPIN_ACTIVITY,
            'source'        => PlayerPointsRecord::SOURCE_SPIN_ACTIVITY,
            'points'        => $points,
            'points_before' => $before,
            'points_after'  => (float)$playerPoints->available_points,
            'remark'        => $remark,
            'admin_id'      => 0,
            'admin_name'    => 'system',
            'admin_ip'      => '',
            'batch_id'      => 'spin_' . $sessionId . '_' . $cycle,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);

        return [
            'points_record_id' => (int)$record->id,
            'points'           => $points,
            'available_points' => (float)$playerPoints->available_points,
            'total_points'     => (float)$playerPoints->total_points,
        ];
    }

    /**
     * 發放餘額（於 issueCycleReward 的 DB 事務提交後執行，比照紅包牆 issueBalance：
     * 先由 WalletService 原子加款，再寫入帳變紀錄）
     */
    private static function addBalanceAfterCommit(
        int $playerId,
        float $amount,
        string $tradeno,
        string $remark,
        int $recordId
    ): array {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \RuntimeException('invalid_amount');
        }

        $player = Player::find($playerId);
        if (!$player) {
            throw new \RuntimeException('player_not_found');
        }

        $beforeBalance = WalletService::getBalance($playerId);
        $addResult = WalletService::add($playerId, $amount, 1, 'spin_activity_reward', [
            'tradeno' => $tradeno,
        ]);
        if (empty($addResult['success'])) {
            throw new \RuntimeException('wallet_add_failed:' . ($addResult['error'] ?? 'unknown'));
        }
        $afterBalance = (float)($addResult['balance'] ?? ($beforeBalance + $amount));
        $beforeBalance = (float)($addResult['old_balance'] ?? $beforeBalance);

        $result = [
            'delivery_record_id' => null,
            'amount'             => $amount,
            'old_balance'        => $beforeBalance,
            'balance'            => $afterBalance,
        ];

        try {
            $delivery = new PlayerDeliveryRecord();
            $delivery->player_id     = $playerId;
            $delivery->department_id = (int)($player->department_id ?? 0);
            $delivery->target        = 'player_spin_reward_record';
            $delivery->target_id     = $recordId;
            $delivery->type          = PlayerDeliveryRecord::TYPE_SPIN_REWARD;
            $delivery->source        = 'spin_activity';
            $delivery->amount        = $amount;
            $delivery->amount_before = $beforeBalance;
            $delivery->amount_after  = $afterBalance;
            $delivery->tradeno       = $tradeno;
            $delivery->remark        = $remark;
            $delivery->save();

            $result['delivery_record_id'] = (int)$delivery->id;

            if ($recordId > 0) {
                PlayerSpinRewardRecord::where('id', $recordId)->update([
                    'delivery_record_id' => (int)$delivery->id,
                ]);
            }
        } catch (Throwable $e) {
            // 錢包已於 Redis 加款成功，但帳變紀錄寫入失敗，記錄 critical 供人工補救
            Log::critical('SpinRewardService::addBalanceAfterCommit 餘額已入帳但紀錄寫入失敗（需人工處理）', [
                'player_id'  => $playerId,
                'record_id'  => $recordId,
                'tradeno'    => $tradeno,
                'amount'     => $amount,
                'error'      => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * 推送獲獎通知（WS）
     */
    private static function pushRewardNotice(int $playerId, array $reward): void
    {
        try {
            $textParts = [];
            if (($reward['reward_points'] ?? 0) > 0) {
                $textParts[] = '積分 ' . rtrim(rtrim(number_format((float)$reward['reward_points'], 2, '.', ''), '0'), '.');
            }
            if (($reward['reward_amount'] ?? 0) > 0) {
                $textParts[] = '餘額 ' . number_format((float)$reward['reward_amount'], 2, '.', '');
            }
            $message = '恭喜！您已累計使用 ' . $reward['spin_count_trigger'] . ' 轉，獲得 ' . implode(' + ', $textParts) . ' 獎勵！';

            sendSocketMessage('player-' . $playerId, [
                'msg_type'           => 'spin_reward',
                'player_id'          => $playerId,
                'activity_id'        => $reward['activity_id'],
                'activity_name'      => $reward['activity_name'],
                'machine_id'         => $reward['machine_id'],
                'session_id'         => $reward['session_id'],
                'spin_count'         => $reward['spin_count'],
                'spin_count_trigger' => $reward['spin_count_trigger'],
                'reward_times'       => $reward['reward_times'],
                'reward_type'        => $reward['reward_type'],
                'reward_points'      => $reward['reward_points'],
                'reward_amount'      => $reward['reward_amount'],
                'available_points'   => $reward['available_points'],
                'total_points'       => $reward['total_points'],
                'balance'            => $reward['balance'],
                'message'            => $message,
                'timestamp'          => time(),
            ]);
        } catch (Throwable $e) {
            Log::warning('SpinRewardService::pushRewardNotice 推送失敗', [
                'player_id' => $playerId,
                'error'     => $e->getMessage(),
            ]);
        }

        // 積分獎勵另外推送既有 player_points 積分彈窗格式
        if (($reward['reward_points'] ?? 0) > 0) {
            try {
                sendSocketMessage('player-' . $playerId, [
                    'msg_type'         => 'player_points',
                    'player_id'        => $playerId,
                    'source'           => 'spin_activity',
                    'points'           => $reward['reward_points'],
                    'available_points' => $reward['available_points'],
                    'total_points'     => $reward['total_points'],
                    'remark'           => '轉數活動獎勵',
                    'timestamp'        => time(),
                ]);
            } catch (Throwable $e) {
                Log::warning('SpinRewardService::pushRewardNotice 積分彈窗推送失敗', [
                    'player_id' => $playerId,
                    'error'     => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * 將玩家 Redis 積分快照落賬到 MySQL（與 gk_admin PlayerPointsService::flushPlayerToMySQL 對齊）
     */
    private static function flushPlayerPointsToMySQL(int $playerId): void
    {
        $redis = Redis::connection()->client();
        $data  = $redis->hGetAll('gk_api:player_points:' . $playerId);
        if (empty($data) || !isset($data['available_points'])) {
            return;
        }

        $player = Player::find($playerId);
        if (!$player) {
            return;
        }

        $playerPoints = PlayerPoints::getOrCreate($playerId, (int)($player->department_id ?? 0));
        for ($i = 0; $i < 3; $i++) {
            $playerPoints->refresh();
            $currentVersion = (int)$playerPoints->version;
            $affected = PlayerPoints::query()
                ->where('id', $playerPoints->id)
                ->where('version', $currentVersion)
                ->update([
                    'available_points' => round((float)($data['available_points'] ?? 0), 4),
                    'frozen_points'    => round((float)($data['frozen_points'] ?? 0), 4),
                    'total_points'     => round((float)($data['total_points'] ?? 0), 4),
                    'used_points'      => round((float)($data['used_points'] ?? 0), 4),
                    'version'          => $currentVersion + 1,
                    'updated_at'       => date('Y-m-d H:i:s'),
                ]);
            if ($affected > 0) {
                return;
            }
        }
    }

    /**
     * 發放積分後同步 Redis 積分快取（按增量；Redis 無快照則由 DB 載入完整值）
     */
    private static function syncPointsCacheAfterAdd(int $playerId, float $points): void
    {
        $redis = Redis::connection()->client();
        $key   = 'gk_api:player_points:' . $playerId;
        if ($redis->exists($key)) {
            $redis->hIncrByFloat($key, 'available_points', $points);
            $redis->hIncrByFloat($key, 'total_points', $points);
            $redis->hSet($key, 'last_update', (string)time());
            return;
        }

        $playerPoints = PlayerPoints::where('player_id', $playerId)->first();
        if (!$playerPoints) {
            return;
        }
        $redis->hMSet($key, [
            'available_points' => number_format((float)$playerPoints->available_points, 4, '.', ''),
            'frozen_points'    => number_format((float)$playerPoints->frozen_points, 4, '.', ''),
            'total_points'     => number_format((float)$playerPoints->total_points, 4, '.', ''),
            'used_points'      => number_format((float)$playerPoints->used_points, 4, '.', ''),
            'last_update'      => (string)time(),
        ]);
        $redis->expire($key, 86400 * 365);
    }
}
