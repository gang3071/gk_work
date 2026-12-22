<?php

namespace app\service;

use app\model\Machine;
use app\model\Player;
use app\model\RedPacketActivity;
use app\model\RedPacketChance;
use app\model\RedPacketPlayerWager;
use app\model\RedPacketWagerScope;
use support\Db;
use support\Log;

/**
 * 紅包牆 - 玩家打碼累積機會服務
 *
 * 設計原則：
 * 1. 性能優先：活躍活動列表、範圍配置、玩家信息、機台類別全部 Redis 快取
 * 2. 不多發：Lua 腳本原子操作，只有跨越閾值的那一次呼叫才會 return > 0
 * 3. 不少發：DB 寫入失敗時將機會數存入 pending Redis key，下次打碼自動補發
 * 4. Redis 崩潰恢復：每次發放機會後更新 DB checkpoint，重啟後從 checkpoint % threshold 恢復
 *    最大損失：wager_per_chance - 1 分（上次發放後的零頭，業務可接受）
 *
 * 【重要】數據單位：
 * - Redis 儲存：整數「分」（× 100，與 PlayerBetStatisticsService 一致）
 * - DB 儲存：wager_checkpoint 也是「分」
 * - 外部傳入：bet_amount 是「元」（float）
 */
class RedPacketWagerService
{
    // Redis key 格式
    private const KEY_ACTIVE  = 'gk_work:red_packet:active_dept:';   // {dept_id}
    private const KEY_SCOPE   = 'gk_work:red_packet:scope:';          // {activity_id}
    private const KEY_PLAYER  = 'gk_work:red_packet:player_info:';    // {player_id}
    private const KEY_MCATE   = 'gk_work:red_packet:machine_cate:';   // {machine_id}
    private const KEY_WAGER   = 'gk_work:red_packet:wager:';          // {activity_id}:{player_id}
    private const KEY_PENDING      = 'gk_work:red_packet:pending:';       // {activity_id}:{player_id}
    private const KEY_PENDING_ACTS = 'gk_work:red_packet:pending_acts:';  // {player_id} → SET of activity_ids

    // TTL（秒）
    private const TTL_ACTIVE  = 60;
    private const TTL_SCOPE   = 300;
    private const TTL_PLAYER  = 600;
    private const TTL_MCATE   = 3600;
    private const TTL_PENDING = 86400 * 30;

    // 活動結束後 wager key 多保留 7 天（防邊界問題）
    private const WAGER_KEY_BUFFER = 86400 * 7;

    /**
     * Lua 腳本：原子累加打碼量 + 閾值判斷
     *
     * 返回 [chances_earned, new_total]
     * - 若 key 不存在且 checkpoint > 0，先從 checkpoint 初始化（Redis 崩潰恢復）
     * - INCRBY 是原子操作，多個 worker 並發安全
     */
    private const LUA_ACCUMULATE = <<<'LUA'
local key       = KEYS[1]
local inc       = tonumber(ARGV[1])
local threshold = tonumber(ARGV[2])
local ttl       = tonumber(ARGV[3])
local checkpoint = tonumber(ARGV[4])

if redis.call('EXISTS', key) == 0 then
    local init = checkpoint > 0 and (checkpoint % threshold) or 0
    if init > 0 then
        redis.call('SET', key, init)
    end
end

local new_total = redis.call('INCRBY', key, inc)
redis.call('EXPIRE', key, ttl)

local old_total  = new_total - inc
local old_chance = math.floor(old_total / threshold)
local new_chance = math.floor(new_total / threshold)

return {new_chance - old_chance, new_total}
LUA;

    private $log;

    public function __construct()
    {
        $this->log = Log::channel('red_packet_wager');
    }

    /**
     * 處理一筆打碼事件
     *
     * @param array $data  bet-statistics 訊息（已通過 BetStatistics 去重）
     *   - player_id      int
     *   - stat_type      string  'machine'|'game'
     *   - bet_amount     float   元
     *   - machine_id     int     機台打碼時有值
     *   - platform_id    int     電子遊戲打碼時有值
     */
    public function handle(array $data): void
    {
        $playerId  = intval($data['player_id']);
        $betAmount = floatval($data['bet_amount']);
        $statType  = $data['stat_type'];
        $machineId = intval($data['machine_id'] ?? 0);

        if ($betAmount <= 0) {
            return;
        }

        // 1. 玩家信息（department_id, store_admin_id）
        $playerInfo = $this->getPlayerInfo($playerId);
        if (!$playerInfo) {
            return;
        }

        // 2. 此渠道的活躍活動列表（Redis 快取 60s）
        $activities = $this->getActiveActivities($playerInfo['department_id']);
        if (empty($activities)) {
            return;
        }

        // 3. 機台類別（快取查詢，避免每次打碼都查 DB）
        $machineCateId = 0;
        if ($statType === 'machine' && $machineId > 0) {
            $machineCateId = $this->getMachineCateId($machineId);
        }

        $betFen = intval(round($betAmount * 100)); // 元 → 分
        // 遊戲打碼：{ platform_id => amount } 明細，供按平台 scope 過濾使用
        $platformAmounts = $data['platform_amounts'] ?? [];

        foreach ($activities as $activity) {
            try {
                $this->processActivity(
                    $activity, $playerId, $betFen,
                    $statType, $machineCateId,
                    $playerInfo['store_admin_id'], $platformAmounts
                );
            } catch (\Throwable $e) {
                $this->log->error('[RedPacketWager] 處理活動失敗', [
                    'activity_id' => $activity['id'],
                    'player_id'   => $playerId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // 補發已結束活動的 pending 機會
        // 正常流程只處理 active 活動；若活動在 DB 失敗後已結束，pending 無法透過
        // processActivity 觸發，需在此補發，確保玩家不因活動結束而靜默損失機會
        $this->flushEndedActivityPending($playerId, $activities);
    }

    /**
     * 補發已結束活動的 pending 機會
     * 只在玩家有過 pending 記錄時才查詢 Redis SET，正常路徑零額外開銷
     */
    private function flushEndedActivityPending(int $playerId, array $activeActivities): void
    {
        $redis   = \support\Redis::connection()->client();
        $actsKey = self::KEY_PENDING_ACTS . $playerId;

        $pendingActivityIds = $redis->smembers($actsKey) ?: [];
        if (empty($pendingActivityIds)) {
            return;
        }

        $activeIds = array_map('intval', array_column($activeActivities, 'id'));

        foreach ($pendingActivityIds as $pendingActId) {
            $pendingActId = intval($pendingActId);
            if (in_array($pendingActId, $activeIds, true)) {
                continue; // 活動仍活躍，由 processActivity 內的 flushPending 處理
            }
            // 活動已不在活躍列表（已結束或被移除），補發 pending
            // 只有補發成功（或無 pending 可補）才從 SET 移除；DB/Redis 失敗時保留，下次打碼再試
            try {
                $succeeded = $this->flushPending($pendingActId, $playerId);
            } catch (\Throwable $e) {
                $succeeded = false;
                $this->log->error('[RedPacketWager] 補發已結束活動 pending 失敗', [
                    'activity_id' => $pendingActId,
                    'player_id'   => $playerId,
                    'error'       => $e->getMessage(),
                ]);
            }
            if ($succeeded) {
                $redis->srem($actsKey, $pendingActId);
            }
        }
    }

    // ── 私有方法 ──────────────────────────────────────────────────────────────

    private function processActivity(
        array  $activity,
        int    $playerId,
        int    $betFen,
        string $statType,
        int    $machineCateId,
        int    $storeAdminId,
        array  $platformAmounts  // game 打碼時: { platform_id => amount }，machine 打碼時為空
    ): void {
        $activityId   = $activity['id'];
        $thresholdFen = intval(round($activity['wager_per_chance'] * 100));

        if ($thresholdFen <= 0) {
            return;
        }

        // 快取命中時 end_at 可能在 TTL 內剛好到期，做秒級校驗
        if ($activity['end_at_ts'] > 0 && time() > $activity['end_at_ts']) {
            return;
        }

        // 先補發上次 DB 失敗的 pending 機會
        // ⚠️ 必须在 scope 检查之前执行：活动 scope 收紧后当前打码可能过滤，
        //    但历史 pending 机会仍应补发，不能因 scope 变化而永久丢失。
        $this->flushPending($activityId, $playerId);

        // 範圍判斷（門店 + 打碼類型）
        $scope = $this->getActivityScope($activityId);
        if (!$this->isInScope($scope, $statType, $machineCateId, $storeAdminId)) {
            return;
        }

        // 遊戲打碼 + 有平台 scope：只計入符合 scope 的平台金額
        if ($statType === 'game' && !empty($scope['game_platform'])) {
            // platform_amounts 缺失时无法判断来源平台，直接拒绝计入（不能放行全量）
            if (empty($platformAmounts)) {
                return;
            }
            $filteredFen = 0;
            foreach ($platformAmounts as $pid => $amount) {
                if (in_array(intval($pid), $scope['game_platform'], true)) {
                    $filteredFen += intval(round(floatval($amount) * 100));
                }
            }
            if ($filteredFen <= 0) {
                return; // 本批次無符合平台的打碼
            }
            $betFen = $filteredFen;
        }

        // 計算 wager key TTL
        $endAtTs = $activity['end_at_ts'];
        $ttl = $endAtTs > 0
            ? max(self::WAGER_KEY_BUFFER, $endAtTs - time() + self::WAGER_KEY_BUFFER)
            : 86400 * 90; // 無截止日期活動保留 90 天

        // 只有 Redis key 不存在（重啟/過期）時才查 DB checkpoint，避免每次打碼都查 DB
        $wagerKey   = self::KEY_WAGER . "{$activityId}:{$playerId}";
        $redis      = \support\Redis::connection()->client();
        $checkpoint = $redis->exists($wagerKey) ? 0 : $this->loadCheckpointFen($activityId, $playerId);

        // Lua 原子累加
        [$earned, $newTotal] = $this->atomicAccumulate(
            $activityId, $playerId, $betFen, $thresholdFen, $ttl, $checkpoint
        );

        if ($earned > 0) {
            $this->issueChances(
                $activityId, $playerId, $earned, $newTotal, $thresholdFen,
                intval($activity['max_pending_chances'] ?? 0)
            );
        }
    }

    /**
     * Lua 原子累加並返回本次獲得的機會數
     *
     * @return array [int $chancesEarned, int $newTotalFen]
     */
    private function atomicAccumulate(
        int $activityId,
        int $playerId,
        int $betFen,
        int $thresholdFen,
        int $ttl,
        int $checkpointFen
    ): array {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_WAGER . "{$activityId}:{$playerId}";

        $result = $redis->eval(
            self::LUA_ACCUMULATE,
            [$key, $betFen, $thresholdFen, $ttl, $checkpointFen],
            1
        );

        return [intval($result[0]), intval($result[1])];
    }

    /**
     * 發放機會：寫 DB + 更新 checkpoint
     * 若 DB 失敗，存入 pending key，下次打碼補發
     */
    private function issueChances(
        int $activityId,
        int $playerId,
        int $count,
        int $newTotalFen,
        int $thresholdFen,
        int $maxPendingChances = 0
    ): void {
        // 防止 endActivity() commit 後 60s 內仍有在途 handle() 插入孤兒 chance
        // 快照讀足夠：只需在絕大多數情況下攔截，極小機率的競爭由業務容忍
        $stillActive = RedPacketActivity::where('id', $activityId)
            ->where('status', RedPacketActivity::STATUS_ACTIVE)
            ->exists();
        if (!$stillActive) {
            $this->log->info('[RedPacketWager] 活動已結束，放棄本次機會發放', [
                'activity_id' => $activityId,
                'player_id'   => $playerId,
                'count'       => $count,
            ]);
            return;
        }

        // 未使用次數上限：0 = 不限制
        if ($maxPendingChances > 0) {
            $currentUnused = Db::table('red_packet_chance')
                ->where('activity_id', $activityId)
                ->where('player_id', $playerId)
                ->where('is_used', 0)
                ->count();

            if ($currentUnused >= $maxPendingChances) {
                $this->log->info('[RedPacketWager] 玩家未使用次數已達上限，跳過本次發放', [
                    'activity_id'         => $activityId,
                    'player_id'           => $playerId,
                    'current_unused'      => $currentUnused,
                    'max_pending_chances' => $maxPendingChances,
                ]);
                return;
            }

            // 避免超過上限：只發放剩餘可用的額度
            $count = min($count, $maxPendingChances - $currentUnused);
        }

        try {
            Db::beginTransaction();

            // 批量插入機會記錄
            $rows = [];
            $now  = date('Y-m-d H:i:s');
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'activity_id' => $activityId,
                    'player_id'   => $playerId,
                    'source'      => RedPacketChance::SOURCE_WAGER,
                    'is_used'     => 0,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];
            }
            Db::table('red_packet_chance')->insert($rows);

            // 活動計數器原子遞增
            RedPacketActivity::where('id', $activityId)
                ->increment('chance_issued_count', $count);

            // 更新 checkpoint（機會發放時才寫 DB，不是每次打碼）
            RedPacketPlayerWager::updateOrCreate(
                ['activity_id' => $activityId, 'player_id' => $playerId],
                [
                    'wager_checkpoint' => $newTotalFen,
                    'chances_issued'   => Db::raw("chances_issued + {$count}"),
                ]
            );

            Db::commit();

            $this->log->info('[RedPacketWager] 發放機會成功', [
                'activity_id' => $activityId,
                'player_id'   => $playerId,
                'count'       => $count,
                'new_total_fen' => $newTotalFen,
            ]);

            // 推送可用紅包機會數量變更 WebSocket 通知（只統計本次活動的次數）
            try {
                $available = Db::table('red_packet_chance')
                    ->where('activity_id', $activityId)
                    ->where('player_id', $playerId)
                    ->where('is_used', 0)
                    ->count();

                sendSocketMessage('player-' . $playerId, [
                    'msg_type'          => 'red_packet_chances',
                    'player_id'         => $playerId,
                    'available_chances' => $available,
                    'timestamp'         => time(),
                ]);
            } catch (\Throwable $e) {
                $this->log->warning('[RedPacketWager] WebSocket 推送紅包機會更新失敗', [
                    'player_id' => $playerId,
                    'error'     => $e->getMessage(),
                ]);
            }

        } catch (\Throwable $e) {
            Db::rollBack();

            // DB 失敗 → 存 pending，下次打碼補發，確保不丟失
            $redis = \support\Redis::connection()->client();
            $pendingKey = self::KEY_PENDING . "{$activityId}:{$playerId}";
            $redis->incrby($pendingKey, $count);
            $redis->expire($pendingKey, self::TTL_PENDING);
            // 記錄此玩家在哪些活動有 pending，供活動結束後的 handle() 掃描補發
            $actsKey = self::KEY_PENDING_ACTS . $playerId;
            $redis->sadd($actsKey, $activityId);
            $redis->expire($actsKey, self::TTL_PENDING);

            $this->log->error('[RedPacketWager] DB 寫入失敗，已存入 pending', [
                'activity_id' => $activityId,
                'player_id'   => $playerId,
                'count'       => $count,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * 補發上次 DB 寫入失敗的 pending 機會
     * 使用 Lua 腳本原子性地取出並清除計數，避免並發 worker 雙重補發
     */
    /**
     * 返回 true = 補發成功（或無 pending）；false = DB 失敗、pending 已還原
     * 呼叫方須根據回傳值決定是否從 pending_acts SET 移除此活動
     */
    private function flushPending(int $activityId, int $playerId): bool
    {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_PENDING . "{$activityId}:{$playerId}";

        // 原子取出並置零：只有一個 worker 能拿到非零值
        $pending = intval($redis->eval(
            "local v = redis.call('GET', KEYS[1]); if v and tonumber(v) > 0 then redis.call('SET', KEYS[1], 0) return v else return 0 end",
            [$key],
            1
        ) ?: 0);
        if ($pending <= 0) {
            return true;
        }

        $this->log->info('[RedPacketWager] 補發 pending 機會', [
            'activity_id' => $activityId,
            'player_id'   => $playerId,
            'pending'     => $pending,
        ]);

        try {
            Db::beginTransaction();
            $rows = [];
            $now  = date('Y-m-d H:i:s');
            for ($i = 0; $i < $pending; $i++) {
                $rows[] = [
                    'activity_id' => $activityId,
                    'player_id'   => $playerId,
                    'source'      => RedPacketChance::SOURCE_WAGER,
                    'is_used'     => 0,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];
            }
            Db::table('red_packet_chance')->insert($rows);
            RedPacketActivity::where('id', $activityId)
                ->increment('chance_issued_count', $pending);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollBack();
            // 重新存回 pending
            $redis->incrby($key, $pending);
            $redis->expire($key, self::TTL_PENDING);
            $this->log->error('[RedPacketWager] 補發 pending 失敗', [
                'activity_id' => $activityId,
                'player_id'   => $playerId,
                'error'       => $e->getMessage(),
            ]);
            return false;
        }
    }

    // ── 範圍過濾 ─────────────────────────────────────────────────────────────

    /**
     * 判斷本次打碼是否在活動範圍內
     *
     * 規則：
     * - 無 scope 記錄 → 全部計入
     * - department scope → 玩家的 store_admin_id 必須在 ref_ids
     * - 無來源 scope（machine_category / game_platform 皆無）→ 所有打碼類型計入
     * - 有 machine_category scope → 機台打碼必須符合類別；無此 scope 則機台打碼不計入
     * - 有 game_platform scope → 遊戲打碼計入，具體平台過濾由 processActivity() 透過 platform_amounts 完成
     */
    private function isInScope(
        array  $scope,
        string $statType,
        int    $machineCateId,
        int    $storeAdminId
    ): bool {
        // 無 scope 配置 → 全部計入
        if (empty($scope)) {
            return true;
        }

        // department scope：過濾玩家所屬門店
        if (!empty($scope['department'])) {
            if (!in_array($storeAdminId, $scope['department'], true)) {
                return false;
            }
        }

        // 未設定任何來源 scope → 所有打碼類型計入（UI 說明：不選 = 全部來源）
        $hasMachineScope = !empty($scope['machine_category']);
        $hasGameScope    = !empty($scope['game_platform']);
        if (!$hasMachineScope && !$hasGameScope) {
            return true;
        }

        if ($statType === 'machine') {
            if (!$hasMachineScope) {
                return false; // 只設定了遊戲 scope，機台打碼不計入
            }
            if ($machineCateId === 0 || !in_array($machineCateId, $scope['machine_category'], true)) {
                return false;
            }
            return true;
        }

        if ($statType === 'game') {
            if (!$hasGameScope) {
                return false; // 只設定了機台 scope，遊戲打碼不計入
            }
            // 通過：具體平台過濾由 processActivity() 透過 platform_amounts 完成
            return true;
        }

        return false;
    }

    // ── Redis 快取查詢 ────────────────────────────────────────────────────────

    /**
     * 取得玩家信息（department_id, store_admin_id）
     * 快取 TTL 10 分鐘
     */
    private function getPlayerInfo(int $playerId): ?array
    {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_PLAYER . $playerId;

        $cached = $redis->get($key);
        if ($cached !== false) {
            return json_decode($cached, true);
        }

        $player = Player::select(['department_id', 'store_admin_id'])
            ->where('id', $playerId)
            ->first();

        if (!$player) {
            return null;
        }

        $info = [
            'department_id'  => intval($player->department_id),
            'store_admin_id' => intval($player->store_admin_id),
        ];

        $redis->setex($key, self::TTL_PLAYER, json_encode($info));
        return $info;
    }

    /**
     * 取得渠道的活躍活動列表
     * 快取 TTL 60s；無活躍活動時快取空陣列（防穿透）
     *
     * 返回格式：
     * [
     *   ['id' => 1, 'wager_per_chance' => 1000.0, 'end_at_ts' => 1234567890],
     *   ...
     * ]
     */
    private function getActiveActivities(int $departmentId): array
    {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_ACTIVE . $departmentId;

        $cached = $redis->get($key);
        if ($cached !== false) {
            return json_decode($cached, true) ?? [];
        }

        $activities = RedPacketActivity::where('department_id', $departmentId)
            ->where('status', RedPacketActivity::STATUS_ACTIVE)
            ->whereNotNull('generated_at')   // 未生成的活動不觸發機會
            ->where(function ($q) {          // 開始時間已到（或無開始時間）；對應前端「打碼未開始」狀態
                $q->whereNull('start_at')->orWhere('start_at', '<=', date('Y-m-d H:i:s'));
            })
            ->where(function ($q) {          // 截止時間未到（或無截止時間）
                $q->whereNull('end_at')->orWhere('end_at', '>', date('Y-m-d H:i:s'));
            })
            ->select(['id', 'wager_per_chance', 'max_pending_chances', 'end_at'])
            ->get()
            ->map(fn($a) => [
                'id'                   => $a->id,
                'wager_per_chance'     => floatval($a->wager_per_chance),
                'max_pending_chances'  => intval($a->max_pending_chances ?? 0),
                'end_at_ts'            => $a->end_at ? strtotime($a->end_at) : 0,
            ])
            ->toArray();

        $redis->setex($key, self::TTL_ACTIVE, json_encode($activities));
        return $activities;
    }

    /**
     * 取得活動的打碼範圍配置
     * 快取 TTL 300s
     *
     * 返回格式（依 scope_type 分組，value 為 ref_id 陣列）：
     * [
     *   'machine_category' => [1, 2, 5],
     *   'game_platform'    => [3],
     *   'department'       => [101, 102],
     * ]
     * 無 scope 時返回空陣列
     */
    private function getActivityScope(int $activityId): array
    {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_SCOPE . $activityId;

        $cached = $redis->get($key);
        if ($cached !== false) {
            return json_decode($cached, true) ?? [];
        }

        $scopes = RedPacketWagerScope::where('activity_id', $activityId)->get();
        $result = [];
        foreach ($scopes as $scope) {
            $result[$scope->scope_type][] = intval($scope->ref_id);
        }

        $redis->setex($key, self::TTL_SCOPE, json_encode($result));
        return $result;
    }

    /**
     * 取得機台所屬類別 ID
     * 快取 TTL 1 小時（機台類別幾乎不變）
     */
    private function getMachineCateId(int $machineId): int
    {
        $redis = \support\Redis::connection()->client();
        $key   = self::KEY_MCATE . $machineId;

        $cached = $redis->get($key);
        if ($cached !== false) {
            return intval($cached);
        }

        $cateId = Machine::where('id', $machineId)->value('cate_id') ?? 0;
        $redis->setex($key, self::TTL_MCATE, intval($cateId));
        return intval($cateId);
    }

    /**
     * 從 DB 讀取 checkpoint（分），用於 Redis 重啟後恢復計數器
     * 返回 0 表示無記錄（玩家首次）
     */
    private function loadCheckpointFen(int $activityId, int $playerId): int
    {
        $row = RedPacketPlayerWager::where('activity_id', $activityId)
            ->where('player_id', $playerId)
            ->value('wager_checkpoint');

        return intval($row ?? 0);
    }
}
