<?php

namespace app\service;

use app\model\BehaviorJobLog;
use app\model\GamePlatform;
use app\model\GameType;
use app\model\Machine;
use app\model\MachineLabel;
use app\model\Player;
use app\model\PlayerBehaviorDaily;
use app\model\PlayerBehaviorSummary;
use app\model\PlayerGameLog;
use app\model\PlayerLoginRecord;
use app\model\PlayerMachineDaily;
use app\model\PlayerPlatformDaily;
use app\model\PlayGameRecord;
use Carbon\Carbon;
use support\Db;
use support\Log;
use support\Redis;

/**
 * 玩家行為分析服務
 *
 * 由 process\PlayerBehaviorDailyJob 每天 04:00 呼叫，
 * 也可由 backfill_player_behavior.php 指定日期補跑。
 */
class PlayerBehaviorService
{
    /** 時區 */
    private const TZ = 'Asia/Taipei';

    /** 任務鎖 key */
    private const LOCK_KEY = 'crontab:player_behavior:lock';

    /** 高價值玩家：90 天登入天數 */
    private const VIP_LOGIN_DAYS = 10;

    /** 高價值玩家：30 天機台/電子次數 */
    private const VIP_ACTION_CNT = 15;

    /** 沉睡天數門檻 */
    private const DORMANT_DAYS = 15;

    /** 流失天數門檻 */
    private const LOST_DAYS = 30;

    /** 保留天數（含當天，往前推 89 天） */
    private const KEEP_DAYS = 89;

    /**
     * 執行行為分析
     *
     * @param string|null $targetDate 可傳入補跑日期（Y-m-d），預設昨天
     */
    public static function run(?string $targetDate = null, bool $withAggregation = true): void
    {
        $redis = Redis::connection('queue');
        if (!$redis->set(self::LOCK_KEY, 1, 'NX', 'EX', 3600)) {
            Log::channel('default')->info('[PlayerBehavior] 任務已在執行中，跳過');
            return;
        }

        try {
            ini_set('memory_limit', '512M');
            $targetDate = $targetDate ?: Carbon::now(self::TZ)->subDay()->toDateString();

            self::runStep(1, $targetDate, fn() => self::step1($targetDate));
            // 補跑歷史時可只寫明細、略過彙總，最後再統一跑一次 Step2/3/4（見 backfill_player_behavior.php）
            if ($withAggregation) {
                self::runStep(2, $targetDate, fn() => self::step2());
                self::runStep(3, $targetDate, fn() => self::step3());
                self::runStep(4, $targetDate, fn() => self::step4());
            }

            Log::channel('default')->info('[PlayerBehavior] 完成', ['date' => $targetDate]);
        } catch (\Throwable $e) {
            Log::channel('default')->error('[PlayerBehavior] 執行失敗', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            $redis->del(self::LOCK_KEY);
        }
    }

    /**
     * 執行單一步驟並記錄日誌
     */
    private static function runStep(int $step, string $date, callable $fn): void
    {
        $start = microtime(true);
        BehaviorJobLog::query()->updateOrCreate(
            ['stat_date' => $date, 'step' => $step],
            ['status' => 0, 'updated_at' => date('Y-m-d H:i:s')]
        );

        try {
            $affected = (int)$fn();
            BehaviorJobLog::query()
                ->where('stat_date', $date)
                ->where('step', $step)
                ->update([
                    'status' => 1,
                    'affected_rows' => $affected,
                    'cost_seconds' => (int)round(microtime(true) - $start),
                    'error_msg' => null,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        } catch (\Throwable $e) {
            BehaviorJobLog::query()
                ->where('stat_date', $date)
                ->where('step', $step)
                ->update([
                    'status' => 2,
                    'cost_seconds' => (int)round(microtime(true) - $start),
                    'error_msg' => mb_substr($e->getMessage(), 0, 2000),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            throw $e;
        }
    }

    /**
     * Step1：增量寫入指定日期的登入 / 機台 / 電子遊戲
     */
    private static function step1(string $targetDate): int
    {
        $start = $targetDate . ' 00:00:00';
        $end = Carbon::parse($targetDate, self::TZ)->addDay()->toDateString() . ' 00:00:00';
        $now = date('Y-m-d H:i:s');
        $total = 0;

        // 1a. 登入
        $loginRows = PlayerLoginRecord::query()
            ->join('player', 'player.id', '=', 'player_login_record.player_id')
            ->where('player_login_record.created_at', '>=', $start)
            ->where('player_login_record.created_at', '<', $end)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->selectRaw('player_login_record.player_id as player_id,
                player.store_admin_id as store_admin_id,
                player.department_id as department_id,
                CASE WHEN COUNT(*) > 5 THEN 1 ELSE COUNT(*) END as login_cnt,
                MAX(player_login_record.created_at) as last_login_at')
            ->groupBy('player_login_record.player_id', 'player.store_admin_id', 'player.department_id')
            ->get();

        $data = [];
        foreach ($loginRows as $row) {
            $data[] = [
                'player_id' => (int)$row->player_id,
                'store_admin_id' => (int)$row->store_admin_id,
                'department_id' => (int)$row->department_id,
                'stat_date' => $targetDate,
                'login_cnt' => (int)$row->login_cnt,
                'last_login_at' => $row->last_login_at,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($data) {
            $total += self::upsert(PlayerBehaviorDaily::class, $data, ['player_id', 'stat_date'],
                ['login_cnt', 'last_login_at', 'updated_at']);
        }

        // 1b. 實體機台（日統計）
        $machineRows = PlayerGameLog::query()
            ->join('player', 'player.id', '=', 'player_game_log.player_id')
            ->where('player_game_log.created_at', '>=', $start)
            ->where('player_game_log.created_at', '<', $end)
            ->where('player_game_log.open_point', '>', 0)
            ->where('player_game_log.is_system', 0)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->selectRaw('player_game_log.player_id as player_id,
                player.store_admin_id as store_admin_id,
                player.department_id as department_id,
                COUNT(*) as machine_cnt,
                SUM(player_game_log.open_point) as machine_open_amt,
                MAX(player_game_log.created_at) as last_machine_at')
            ->groupBy('player_game_log.player_id', 'player.store_admin_id', 'player.department_id')
            ->get();

        $data = [];
        foreach ($machineRows as $row) {
            $data[] = [
                'player_id' => (int)$row->player_id,
                'store_admin_id' => (int)$row->store_admin_id,
                'department_id' => (int)$row->department_id,
                'stat_date' => $targetDate,
                'machine_cnt' => (int)$row->machine_cnt,
                'machine_open_amt' => (float)$row->machine_open_amt,
                'last_machine_at' => $row->last_machine_at,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($data) {
            $total += self::upsert(PlayerBehaviorDaily::class, $data, ['player_id', 'stat_date'],
                ['machine_cnt', 'machine_open_amt', 'last_machine_at', 'updated_at']);
        }

        // 1c. 機台明細（只算 Slot / 鋼珠）
        $machineDetailRows = PlayerGameLog::query()
            ->join('player', 'player.id', '=', 'player_game_log.player_id')
            ->join('machine', 'machine.id', '=', 'player_game_log.machine_id')
            ->join('machine_category', 'machine_category.id', '=', 'machine.cate_id')
            ->join('game_type', 'game_type.id', '=', 'machine_category.game_id')
            ->where('player_game_log.created_at', '>=', $start)
            ->where('player_game_log.created_at', '<', $end)
            ->where('player_game_log.open_point', '>', 0)
            ->where('player_game_log.is_system', 0)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->whereIn('game_type.type', [GameType::TYPE_SLOT, GameType::TYPE_STEEL_BALL])
            ->selectRaw('player_game_log.player_id as player_id,
                player_game_log.machine_id as machine_id,
                game_type.type as machine_type,
                COUNT(*) as use_cnt,
                SUM(player_game_log.open_point) as open_amt')
            ->groupBy('player_game_log.player_id', 'player_game_log.machine_id', 'game_type.type')
            ->get();

        $data = [];
        foreach ($machineDetailRows as $row) {
            $data[] = [
                'player_id' => (int)$row->player_id,
                'stat_date' => $targetDate,
                'machine_id' => (int)$row->machine_id,
                'machine_type' => (int)$row->machine_type,
                'use_cnt' => (int)$row->use_cnt,
                'open_amt' => (float)$row->open_amt,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($data) {
            $total += self::upsert(PlayerMachineDaily::class, $data, ['player_id', 'stat_date', 'machine_id'],
                ['machine_type', 'use_cnt', 'open_amt', 'updated_at']);
        }

        // 1d. 電子遊戲（日統計）
        // 口徑：排除「取消」的下注（含未結算/已結算/待確認）
        // game_win_amt 使用 diff（= win - bet，帶號輸贏淨額）
        $gameRows = PlayGameRecord::query()
            ->join('player', 'player.id', '=', 'play_game_record.player_id')
            ->where('play_game_record.created_at', '>=', $start)
            ->where('play_game_record.created_at', '<', $end)
            ->where('play_game_record.type', PlayGameRecord::TYPE_BET)
            ->where('play_game_record.settlement_status', '!=', PlayGameRecord::SETTLEMENT_STATUS_CANCELLED)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->selectRaw('play_game_record.player_id as player_id,
                player.store_admin_id as store_admin_id,
                player.department_id as department_id,
                COUNT(*) as game_cnt,
                SUM(play_game_record.bet) as game_bet_amt,
                SUM(play_game_record.diff) as game_win_amt,
                MAX(play_game_record.created_at) as last_game_at')
            ->groupBy('play_game_record.player_id', 'player.store_admin_id', 'player.department_id')
            ->get();

        $data = [];
        foreach ($gameRows as $row) {
            $data[] = [
                'player_id' => (int)$row->player_id,
                'store_admin_id' => (int)$row->store_admin_id,
                'department_id' => (int)$row->department_id,
                'stat_date' => $targetDate,
                'game_cnt' => (int)$row->game_cnt,
                'game_bet_amt' => (float)$row->game_bet_amt,
                'game_win_amt' => (float)$row->game_win_amt,
                'last_game_at' => $row->last_game_at,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($data) {
            $total += self::upsert(PlayerBehaviorDaily::class, $data, ['player_id', 'stat_date'],
                ['game_cnt', 'game_bet_amt', 'game_win_amt', 'last_game_at', 'updated_at']);
        }

        // 1e. 廠商明細（排除取消）
        $platformRows = PlayGameRecord::query()
            ->join('player', 'player.id', '=', 'play_game_record.player_id')
            ->where('play_game_record.created_at', '>=', $start)
            ->where('play_game_record.created_at', '<', $end)
            ->where('play_game_record.type', PlayGameRecord::TYPE_BET)
            ->where('play_game_record.settlement_status', '!=', PlayGameRecord::SETTLEMENT_STATUS_CANCELLED)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->selectRaw('play_game_record.player_id as player_id,
                play_game_record.platform_id as platform_id,
                COUNT(*) as game_cnt,
                SUM(play_game_record.bet) as bet_amt,
                SUM(play_game_record.diff) as win_amt')
            ->groupBy('play_game_record.player_id', 'play_game_record.platform_id')
            ->get();

        $data = [];
        foreach ($platformRows as $row) {
            $data[] = [
                'player_id' => (int)$row->player_id,
                'stat_date' => $targetDate,
                'platform_id' => (int)$row->platform_id,
                'game_cnt' => (int)$row->game_cnt,
                'bet_amt' => (float)$row->bet_amt,
                'win_amt' => (float)$row->win_amt,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($data) {
            $total += self::upsert(PlayerPlatformDaily::class, $data, ['player_id', 'stat_date', 'platform_id'],
                ['game_cnt', 'bet_amt', 'win_amt', 'updated_at']);
        }

        return $total;
    }

    /**
     * Step2：由日明細重算 summary 的 7/30/90 天指標 + 偏好 TOP1
     */
    private static function step2(): int
    {
        $now = Carbon::now(self::TZ);
        $today = $now->toDateString();
        $date7 = $now->copy()->subDays(6)->toDateString();
        $date30 = $now->copy()->subDays(29)->toDateString();
        $date90 = $now->copy()->subDays(89)->toDateString();
        $nowString = date('Y-m-d H:i:s');

        $baseRows = PlayerBehaviorDaily::query()
            ->join('player', 'player.id', '=', 'player_behavior_daily.player_id')
            ->where('player_behavior_daily.stat_date', '>=', $date90)
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->selectRaw("player_behavior_daily.player_id as player_id,
                player.store_admin_id as store_admin_id,
                player.department_id as department_id,
                player.player_source as player_source,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? AND player_behavior_daily.login_cnt > 0 THEN 1 ELSE 0 END) as login_days_7d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.machine_cnt ELSE 0 END) as machine_cnt_7d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.game_cnt ELSE 0 END) as game_cnt_7d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? AND player_behavior_daily.login_cnt > 0 THEN 1 ELSE 0 END) as login_days_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.machine_cnt ELSE 0 END) as machine_cnt_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.machine_open_amt ELSE 0 END) as machine_open_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.game_cnt ELSE 0 END) as game_cnt_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.game_bet_amt ELSE 0 END) as game_bet_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? THEN player_behavior_daily.game_win_amt ELSE 0 END) as game_win_30d,
                SUM(CASE WHEN player_behavior_daily.stat_date >= ? AND player_behavior_daily.login_cnt > 0 THEN 1 ELSE 0 END) as login_days_90d,
                player.created_at as player_created_at,
                player.is_test as is_test",
                [$date7, $date7, $date7, $date30, $date30, $date30, $date30, $date30, $date30, $date90])
            ->groupBy('player_behavior_daily.player_id', 'player.store_admin_id', 'player.department_id',
                'player.player_source', 'player.created_at', 'player.is_test')
            ->get();

        if ($baseRows->isEmpty()) {
            $affected = self::ensurePlayerSummaries();
            self::syncPlayerMeta();
            self::zeroStaleSummary($today, $nowString);
            return $affected;
        }

        [$machineTop, $machineName] = self::buildMachineTop($date30);
        [$platformTop, $platformName] = self::buildPlatformTop($date30);

        $rows = [];
        foreach ($baseRows as $row) {
            $playerId = (int)$row->player_id;
            $item = [
                'player_id' => $playerId,
                'store_admin_id' => (int)$row->store_admin_id,
                'department_id' => (int)$row->department_id,
                'player_source' => (int)$row->player_source,
                'login_days_7d' => (int)$row->login_days_7d,
                'machine_cnt_7d' => (int)$row->machine_cnt_7d,
                'game_cnt_7d' => (int)$row->game_cnt_7d,
                'login_days_30d' => (int)$row->login_days_30d,
                'machine_cnt_30d' => (int)$row->machine_cnt_30d,
                'machine_open_30d' => (float)$row->machine_open_30d,
                'game_cnt_30d' => (int)$row->game_cnt_30d,
                'game_bet_30d' => (float)$row->game_bet_30d,
                'game_win_30d' => (float)$row->game_win_30d,
                'login_days_90d' => (int)$row->login_days_90d,
                'player_created_at' => $row->player_created_at,
                'is_test' => (int)$row->is_test,
                'stat_date' => $today,
                'created_at' => $nowString,
                'updated_at' => $nowString,
            ];

            foreach ([GameType::TYPE_SLOT => 'slot', GameType::TYPE_STEEL_BALL => 'steel'] as $type => $prefix) {
                $cntPair = $machineTop[$playerId][$type]['cnt'] ?? null;
                $amtPair = $machineTop[$playerId][$type]['amt'] ?? null;

                $item["top_{$prefix}_cnt_machine_id"] = $cntPair[0] ?? null;
                $item["top_{$prefix}_cnt_machine_name"] = $cntPair ? ($machineName[$cntPair[0]] ?? null) : null;
                $item["top_{$prefix}_cnt"] = $cntPair[1] ?? 0;
                $item["top_{$prefix}_amt_machine_id"] = $amtPair[0] ?? null;
                $item["top_{$prefix}_amt_machine_name"] = $amtPair ? ($machineName[$amtPair[0]] ?? null) : null;
                $item["top_{$prefix}_amt"] = $amtPair[1] ?? 0;
            }

            $cntPlatform = $platformTop[$playerId]['cnt'] ?? null;
            $amtPlatform = $platformTop[$playerId]['amt'] ?? null;
            $item['top_cnt_platform_id'] = $cntPlatform[0] ?? null;
            $item['top_cnt_platform_name'] = $cntPlatform ? ($platformName[$cntPlatform[0]] ?? '') : null;
            $item['top_cnt_game_cnt'] = $cntPlatform[1] ?? 0;
            $item['top_bet_platform_id'] = $amtPlatform[0] ?? null;
            $item['top_bet_platform_name'] = $amtPlatform ? ($platformName[$amtPlatform[0]] ?? '') : null;
            $item['top_bet_amt'] = $amtPlatform[1] ?? 0;

            $rows[] = $item;
        }

        $updateColumns = [
            'store_admin_id', 'department_id', 'player_source',
            'login_days_7d', 'machine_cnt_7d', 'game_cnt_7d',
            'login_days_30d', 'machine_cnt_30d', 'machine_open_30d',
            'game_cnt_30d', 'game_bet_30d', 'game_win_30d', 'login_days_90d',
            'top_slot_cnt_machine_id', 'top_slot_cnt_machine_name', 'top_slot_cnt',
            'top_slot_amt_machine_id', 'top_slot_amt_machine_name', 'top_slot_amt',
            'top_steel_cnt_machine_id', 'top_steel_cnt_machine_name', 'top_steel_cnt',
            'top_steel_amt_machine_id', 'top_steel_amt_machine_name', 'top_steel_amt',
            'top_cnt_platform_id', 'top_cnt_platform_name', 'top_cnt_game_cnt',
            'top_bet_platform_id', 'top_bet_platform_name', 'top_bet_amt',
            'player_created_at', 'is_test', 'stat_date', 'updated_at',
        ];

        $affected = self::upsert(PlayerBehaviorSummary::class, $rows, ['player_id'], $updateColumns);
        // 補齊「近 90 天沒有任何 daily 行為」的門店玩家（新戶未入場、長期未活躍）
        $affected += self::ensurePlayerSummaries();
        // 同步玩家基本屬性（轉店、來源變更）並清除已刪除玩家
        self::syncPlayerMeta();
        // 本次沒有 daily 行為的舊 summary：把近期指標歸零，避免用舊數字分群
        self::zeroStaleSummary($today, $nowString);

        return $affected;
    }

    /**
     * 補齊「近 90 天沒有 daily 行為」的門店玩家，讓新戶未入場/長期未活躍也能被分群
     */
    private static function ensurePlayerSummaries(): int
    {
        $today = Carbon::now(self::TZ)->toDateString();
        $nowString = date('Y-m-d H:i:s');
        $count = 0;

        Player::query()
            ->leftJoin('player_behavior_summary', 'player_behavior_summary.player_id', '=', 'player.id')
            ->whereNull('player_behavior_summary.player_id')
            ->where('player.store_admin_id', '>', 0)
            ->where('player.is_test', 0)
            ->select([
                'player.id',
                'player.store_admin_id',
                'player.department_id',
                'player.player_source',
                'player.created_at',
                'player.is_test',
            ])
            ->chunkById(1000, function ($players) use ($today, $nowString, &$count) {
                $rows = [];
                foreach ($players as $player) {
                    $rows[] = [
                        'player_id' => (int)$player->id,
                        'store_admin_id' => (int)$player->store_admin_id,
                        'department_id' => (int)$player->department_id,
                        'player_source' => (int)$player->player_source,
                        'player_created_at' => $player->created_at,
                        'is_test' => (int)$player->is_test,
                        'stat_date' => $today,
                        'created_at' => $nowString,
                        'updated_at' => $nowString,
                    ];
                }
                if ($rows) {
                    $count += self::upsert(PlayerBehaviorSummary::class, $rows, ['player_id'], [
                        'store_admin_id', 'department_id', 'player_source',
                        'player_created_at', 'is_test', 'stat_date', 'updated_at',
                    ]);
                }
            });

        return $count;
    }

    /**
     * 同步玩家基本屬性（處理轉店、來源變更）並清除已刪除／測試玩家的 summary
     */
    private static function syncPlayerMeta(): int
    {
        $nowString = date('Y-m-d H:i:s');

        // 只更新「真正有變更」的列（轉店 / 換渠道 / 來源變更）
        $updated = Db::table('player_behavior_summary')
            ->join('player', 'player.id', '=', 'player_behavior_summary.player_id')
            ->whereNull('player.deleted_at')
            ->where('player.is_test', 0)
            ->where(function ($query) {
                $query->whereColumn('player_behavior_summary.store_admin_id', '!=', 'player.store_admin_id')
                    ->orWhereColumn('player_behavior_summary.department_id', '!=', 'player.department_id')
                    ->orWhereColumn('player_behavior_summary.player_source', '!=', 'player.player_source');
            })
            ->update([
                'player_behavior_summary.store_admin_id' => Db::raw('player.store_admin_id'),
                'player_behavior_summary.department_id' => Db::raw('player.department_id'),
                'player_behavior_summary.player_source' => Db::raw('player.player_source'),
                'player_behavior_summary.player_created_at' => Db::raw('player.created_at'),
                'player_behavior_summary.is_test' => Db::raw('player.is_test'),
                'player_behavior_summary.updated_at' => $nowString,
            ]);

        // 清除已刪除／轉為測試帳號的玩家 summary（用 Eloquent，delete 不碰時間戳、無歧義問題）
        $deleted = PlayerBehaviorSummary::query()
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('player')
                    ->whereColumn('player.id', 'player_behavior_summary.player_id')
                    ->whereNull('player.deleted_at')
                    ->where('player.is_test', 0);
            })
            ->delete();

        return (int)$updated + (int)$deleted;
    }

    /**
     * 本次沒有任何 daily 行為的既有 summary，將近 7/30/90 天指標歸零
     * （last_* 保留給 Step3 計算未活躍；避免舊指標造成錯誤分群）
     */
    private static function zeroStaleSummary(string $today, string $nowString): void
    {
        PlayerBehaviorSummary::query()
            ->where(function ($query) use ($today) {
                $query->where('stat_date', '<', $today)->orWhereNull('stat_date');
            })
            ->update([
                'login_days_7d' => 0,
                'machine_cnt_7d' => 0,
                'game_cnt_7d' => 0,
                'login_days_30d' => 0,
                'machine_cnt_30d' => 0,
                'machine_open_30d' => 0,
                'game_cnt_30d' => 0,
                'game_bet_30d' => 0,
                'game_win_30d' => 0,
                'login_days_90d' => 0,
                'top_slot_cnt_machine_id' => null,
                'top_slot_cnt_machine_name' => null,
                'top_slot_cnt' => 0,
                'top_slot_amt_machine_id' => null,
                'top_slot_amt_machine_name' => null,
                'top_slot_amt' => 0,
                'top_steel_cnt_machine_id' => null,
                'top_steel_cnt_machine_name' => null,
                'top_steel_cnt' => 0,
                'top_steel_amt_machine_id' => null,
                'top_steel_amt_machine_name' => null,
                'top_steel_amt' => 0,
                'top_cnt_platform_id' => null,
                'top_cnt_platform_name' => null,
                'top_cnt_game_cnt' => 0,
                'top_bet_platform_id' => null,
                'top_bet_platform_name' => null,
                'top_bet_amt' => 0,
                'stat_date' => $today,
                'updated_at' => $nowString,
            ]);
    }

    /**
     * Step3：最後活躍時間 / 未活躍天數 / 分群標籤
     */
    private static function step3(): int
    {
        $now = Carbon::now(self::TZ);
        $today = $now->copy()->startOfDay();
        $date90 = $now->copy()->subDays(89)->toDateString();
        $nowString = date('Y-m-d H:i:s');

        // 近90天有行為的玩家最後活躍時間
        $lastRows = PlayerBehaviorDaily::query()
            ->where('stat_date', '>=', $date90)
            ->selectRaw('player_id,
                MAX(last_login_at) as last_login_at,
                MAX(last_machine_at) as last_machine_at,
                MAX(last_game_at) as last_game_at')
            ->groupBy('player_id')
            ->get()
            ->keyBy('player_id');

        $updated = 0;

        // 處理所有 summary（含近90天沒有 daily 的新戶/長期未活躍）
        PlayerBehaviorSummary::query()
            ->chunkById(500, function ($summaries) use ($lastRows, $today, $nowString, &$updated) {
                $rows = [];
                foreach ($summaries as $summary) {
                    $playerId = (int)$summary->player_id;
                    $row = $lastRows[$playerId] ?? null;

                    $lastLogin = $row->last_login_at ?? $summary->last_login_at;
                    $lastMachine = $row->last_machine_at ?? $summary->last_machine_at;
                    $lastGame = $row->last_game_at ?? $summary->last_game_at;

                    $lastActive = null;
                    foreach ([$lastLogin, $lastMachine, $lastGame] as $value) {
                        if (!empty($value)) {
                            $time = Carbon::parse($value, self::TZ);
                            if ($lastActive === null || $time->gt($lastActive)) {
                                $lastActive = $time;
                            }
                        }
                    }

                    if ($lastActive) {
                        $inactiveDays = (int)floor(abs($today->timestamp - $lastActive->copy()->startOfDay()->timestamp) / 86400);
                    } else {
                        // 從未活躍：以註冊日為基準，讓新戶/長期未使用仍能正確分群
                        $inactiveDays = !empty($summary->player_created_at)
                            ? (int)floor(abs($today->timestamp - Carbon::parse($summary->player_created_at, self::TZ)->startOfDay()->timestamp) / 86400)
                            : 9999;
                    }

                    $tag = 0;
                    if ((int)$summary->is_test === 1) {
                        $tag = -1;
                    } elseif ((int)$summary->login_days_90d >= self::VIP_LOGIN_DAYS && $inactiveDays > self::LOST_DAYS) {
                        $tag = 2;
                    } elseif ((int)$summary->login_days_30d >= self::VIP_LOGIN_DAYS
                        && ((int)$summary->machine_cnt_30d >= self::VIP_ACTION_CNT
                            || (int)$summary->game_cnt_30d >= self::VIP_ACTION_CNT)) {
                        $tag = 1;
                    } elseif ($inactiveDays >= self::DORMANT_DAYS && $inactiveDays <= self::LOST_DAYS) {
                        $tag = 3;
                    } elseif ($inactiveDays > self::LOST_DAYS) {
                        $tag = 4;
                    } elseif (!empty($summary->player_created_at)
                        && (int)floor(abs($today->timestamp - Carbon::parse($summary->player_created_at, self::TZ)->startOfDay()->timestamp) / 86400) <= 7
                        && (int)$summary->machine_cnt_30d === 0
                        && (int)$summary->game_cnt_30d === 0) {
                        $tag = 5;
                    }

                    $rows[] = [
                        'player_id' => $playerId,
                        'store_admin_id' => (int)$summary->store_admin_id,
                        'department_id' => (int)$summary->department_id,
                        'player_source' => (int)$summary->player_source,
                        'player_created_at' => $summary->player_created_at,
                        'is_test' => (int)$summary->is_test,
                        'last_login_at' => $lastLogin,
                        'last_machine_at' => $lastMachine,
                        'last_game_at' => $lastGame,
                        'last_active_at' => $lastActive ? $lastActive->toDateTimeString() : null,
                        'inactive_days' => $inactiveDays,
                        'behavior_tag' => $tag,
                        'updated_at' => $nowString,
                    ];
                }

                if ($rows) {
                    self::upsert(PlayerBehaviorSummary::class, $rows, ['player_id'], [
                        'last_login_at', 'last_machine_at', 'last_game_at',
                        'last_active_at', 'inactive_days', 'behavior_tag', 'updated_at',
                    ]);
                    $updated += count($rows);
                }
            });

        return $updated;
    }

    /**
     * Step4：清理 90 天前的日明細
     */
    private static function step4(): int
    {
        $cutoff = Carbon::now(self::TZ)->subDays(self::KEEP_DAYS)->toDateString();
        $batchSize = 5000;
        $total = 0;

        foreach ([PlayerBehaviorDaily::class, PlayerMachineDaily::class, PlayerPlatformDaily::class] as $modelClass) {
            do {
                // 每批先取 id，再用 id 刪除
                $ids = $modelClass::query()
                    ->where('stat_date', '<', $cutoff)
                    ->orderBy('id')
                    ->limit($batchSize)
                    ->pluck('id')
                    ->all();

                if (empty($ids)) {
                    break;
                }

                $total += (int)$modelClass::query()->whereIn('id', $ids)->delete();

                // 不足一批代表已刪完
                if (count($ids) < $batchSize) {
                    break;
                }

                usleep(100000); 
            } while (true);
        }

        return $total;
    }

    /**
     * 偏好機台 TOP1（次數 / 金額）
     *
     * @return array{0: array, 1: array} [topData, machineName]
     */
    private static function buildMachineTop(string $date30): array
    {
        // 用視窗函數直接在 DB 取每個玩家每種機型的「次數 TOP1」與「金額 TOP1」，
        // 避免把近 30 天全量明細載入 PHP 記憶體；並列時取 machine_id 較小者。
        $rows = Db::select(
            "SELECT player_id, machine_id, machine_type, cnt, amt, cnt_rn, amt_rn FROM (
                SELECT player_id, machine_id, machine_type,
                       SUM(use_cnt) AS cnt,
                       SUM(open_amt) AS amt,
                       ROW_NUMBER() OVER (PARTITION BY player_id, machine_type ORDER BY SUM(use_cnt) DESC, machine_id ASC) AS cnt_rn,
                       ROW_NUMBER() OVER (PARTITION BY player_id, machine_type ORDER BY SUM(open_amt) DESC, machine_id ASC) AS amt_rn
                FROM player_machine_daily
                WHERE stat_date >= ? AND machine_type IN (?, ?)
                GROUP BY player_id, machine_id, machine_type
            ) t
            WHERE t.cnt_rn = 1 OR t.amt_rn = 1",
            [$date30, GameType::TYPE_SLOT, GameType::TYPE_STEEL_BALL]
        );

        $top = [];
        foreach ($rows as $row) {
            $playerId = (int)$row->player_id;
            $type = (int)$row->machine_type;
            $machineId = (int)$row->machine_id;
            if ((int)$row->cnt_rn === 1) {
                $top[$playerId][$type]['cnt'] = [$machineId, (int)$row->cnt];
            }
            if ((int)$row->amt_rn === 1) {
                $top[$playerId][$type]['amt'] = [$machineId, (float)$row->amt];
            }
        }

        $machineIds = [];
        foreach ($top as $types) {
            foreach ($types as $metrics) {
                foreach ($metrics as $pair) {
                    $machineIds[] = $pair[0];
                }
            }
        }
        $machineIds = array_values(array_unique($machineIds));

        $machineName = [];
        if (!empty($machineIds)) {
            // withTrashed：機台被刪除後，歷史偏好仍要能解析出機台名稱
            $machines = Machine::query()->withTrashed()->whereIn('id', $machineIds)->get(['id', 'label_id', 'code']);
            $labelIds = $machines->pluck('label_id')->filter()->unique()->values()->all();
            $labels = !empty($labelIds)
                ? MachineLabel::query()->whereIn('id', $labelIds)->pluck('name', 'id')->all()
                : [];

            foreach ($machines as $machine) {
                $name = $labels[$machine->label_id] ?? '';
                if ($name === '' || $name === null) {
                    $name = ($machine->code !== null && $machine->code !== '') ? $machine->code : (string)$machine->id;
                }
                $machineName[$machine->id] = $name;
            }
        }

        return [$top, $machineName];
    }

    /**
     * 偏好廠商 TOP1（局數 / 押注金額）
     *
     * @return array{0: array, 1: array} [topData, platformName]
     */
    private static function buildPlatformTop(string $date30): array
    {
        // 用視窗函數直接在 DB 取每個玩家的「局數 TOP1」與「押注金額 TOP1」
        $rows = Db::select(
            "SELECT player_id, platform_id, cnt, amt, cnt_rn, amt_rn FROM (
                SELECT player_id, platform_id,
                       SUM(game_cnt) AS cnt,
                       SUM(bet_amt) AS amt,
                       ROW_NUMBER() OVER (PARTITION BY player_id ORDER BY SUM(game_cnt) DESC, platform_id ASC) AS cnt_rn,
                       ROW_NUMBER() OVER (PARTITION BY player_id ORDER BY SUM(bet_amt) DESC, platform_id ASC) AS amt_rn
                FROM player_platform_daily
                WHERE stat_date >= ?
                GROUP BY player_id, platform_id
            ) t
            WHERE t.cnt_rn = 1 OR t.amt_rn = 1",
            [$date30]
        );

        $top = [];
        foreach ($rows as $row) {
            $playerId = (int)$row->player_id;
            if ((int)$row->cnt_rn === 1) {
                $top[$playerId]['cnt'] = [(int)$row->platform_id, (int)$row->cnt];
            }
            if ((int)$row->amt_rn === 1) {
                $top[$playerId]['amt'] = [(int)$row->platform_id, (float)$row->amt];
            }
        }

        $platformName = GamePlatform::query()->pluck('name', 'id')->all();

        return [$top, $platformName];
    }

    /**
     * 分批 upsert
     *
     * @param string $modelClass
     * @param array $rows
     * @param array $uniqueBy
     * @param array $updateColumns
     * @param int $chunk
     * @return int
     */
    private static function upsert(string $modelClass, array $rows, array $uniqueBy, array $updateColumns, int $chunk = 500): int
    {
        $count = 0;
        foreach (array_chunk($rows, $chunk) as $chunkRows) {
            $modelClass::upsert($chunkRows, $uniqueBy, $updateColumns);
            $count += count($chunkRows);
        }
        return $count;
    }
}
