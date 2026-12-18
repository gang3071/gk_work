<?php

namespace process;

use app\model\GamePlatform;
use app\model\Player;
use app\model\PlayerPlatformCash;
use app\model\PlayGameRecord;
use app\service\GameRecordCacheService;
use app\service\HighScoreBroadcastService;
use app\service\MergeBetPlatformHelper;
use app\service\PlayerPointsQueueService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use support\Db;
use support\Log;
use support\Redis;
use Webman\RedisQueue\Client;
use Workerman\Crontab\Crontab;
use Workerman\Worker;

/**
 * 游戏记录同步进程
 *
 * 职责：
 * - 定时从 Redis 读取待同步记录
 * - 批量写入 MySQL
 * - 更新同步状态
 *
 * 性能：
 * - 每秒同步 100 条记录
 * - 批量事务处理
 * - 失败自动重试
 */
class GameRecordSyncWorker
{
    /**
     * @var Worker
     */
    private Worker $worker;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    private $log;

    /**
     * 每次同步数量
     */
    private const BATCH_SIZE = 200;

    /**
     * 获取排除的平台代码列表
     * 从配置文件读取，便于统一管理
     *
     * @return array
     */
    private function getExcludedPlatformCodes(): array
    {
        return config('platform_filter.excluded_platforms', [
            // 默认值（防止配置文件不存在）
            'WM', 'DG', 'SA', 'RSGLIVE', 'MT', 'O8', 'TNINE',
            'KY', 'KYS', 'OB', 'SPS', 'SPS_DY'
        ]);
    }

    /**
     * 执行锁标志
     */
    private bool $isRunning = false;

    public function __construct()
    {
        $this->log = Log::channel('game_bet_record');
    }

    /**
     * 获取平台专属 logger
     */
    private function getPlatformLogger(string $platform): \Monolog\Logger
    {
        static $loggers = [];

        if (isset($loggers[$platform])) {
            return $loggers[$platform];
        }

        // 平台与 log channel 的映射
        $channelMap = [
            'RSG' => 'rsg_server',
            'ATG' => 'atg_server',
            'MT' => 'mt_server',
            'DG' => 'dg_server',
            'SA' => 'sa_server',
            'SP' => 'sp_server',
            'O8' => 'o8_server',
            'QT' => 'qt_server',
            'BTG' => 'btg_server',
            'KT' => 'kt_server',
            'T9' => 'tnine_server',
            'T9SLOT' => 'tnine_slot_server',
        ];

        $channel = $channelMap[$platform] ?? 'game_bet_record';
        $loggers[$platform] = Log::channel($channel);

        return $loggers[$platform];
    }

    /**
     * Worker 启动时回调
     */
    public function onWorkerStart(Worker $worker): void
    {
        $this->worker = $worker;

        $this->log->info("游戏记录同步进程启动", [
            'worker_id' => $worker->id,
            'batch_size' => self::BATCH_SIZE,
        ]);

        // 🚀 预加载 Lua 脚本到 Redis（极致性能优化）
        // 性能收益：每次节省 ~800 字节网络传输，高并发下节省 95% 带宽
        GameRecordCacheService::preloadScripts();

        // ✅ 显式绑定 $this，避免闭包作用域问题
        $self = $this;

        // 每秒同步记录（保持实时性，避免积压）
        // 性能优化通过 EVALSHA（减少 95% 网络传输）而不是降低频率
        new Crontab('*/1 * * * * *', function () use ($self) {
            $self->syncRecords();
        });
    }

    /**
     * 同步记录（批量处理）
     */
    private function syncRecords(): void
    {
        // ✅ 执行锁：防止重复执行
        if ($this->isRunning) {
            $this->log->debug("上次同步仍在执行，跳过本次");
            return;
        }

        $this->isRunning = true;
        $startTime = microtime(true);

        try {
            // 1. 获取待同步记录
            $records = GameRecordCacheService::getPendingSyncRecords(self::BATCH_SIZE);

            if (empty($records)) {
                // 每10秒记录一次（避免日志刷屏）
                static $lastLogTime = 0;
                if (time() - $lastLogTime >= 10) {
                    $this->log->debug("队列为空，无待同步记录");
                    $lastLogTime = time();
                }
                return;  // 无待同步记录
            }

            $this->log->info("开始同步", [
                'count' => count($records),
            ]);

            // 2. 批量同步
            $result = $this->syncBatchRecords($records);

            $elapsed = (microtime(true) - $startTime) * 1000;

            $this->log->info("同步完成", [
                'total' => count($records),
                'inserted' => $result['inserted'],
                'updated' => $result['updated'],
                'failed' => $result['failed'],
                'elapsed_ms' => round($elapsed, 2),
            ]);

        } catch (\Throwable $e) {
            $this->log->error("同步进程异常", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            // ✅ 释放执行锁
            $this->isRunning = false;
        }
    }

    /**
     * 批量同步记录（减少数据库交互）
     */
    private function syncBatchRecords(array $records): array
    {
        $inserted = 0;
        $updated = 0;
        $failed = 0;

        // [orderNo => redisKey]：被跳过的快速结算待结算记录，初始化在 try 块外
        // 使 catch 块可访问，以便 Fallback 过滤应跳过的记录
        $skippedRecords = [];

        // 用同一连接对象执行 SET TRANSACTION + beginTransaction，避免读写分离场景下路由到不同连接
        $dbConn = Db::connection();
        // READ COMMITTED：让每个进程在查询时能看到其他进程刚提交的记录
        // 避免 REPEATABLE READ 下多进程并发 INSERT 同一行触发唯一键冲突
        $dbConn->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $dbConn->beginTransaction();

        try {
            // 1. 批量查询已存在的记录（一次性查询）
            $orderNos = array_column($records, 'order_no');
            $existingRecords = PlayGameRecord::query()
                ->whereIn('order_no', $orderNos)
                ->get()
                ->keyBy('order_no');

            // 2. 批次内去重：合并同一Redis Key的多次读取
            // ⚠️ 重要：使用redis_key而不是order_no作为去重标识
            // 原因：不同平台的order_no语义不同（T9Slot的gameOrderNumber vs transactionId）
            // Redis Key才是真正的唯一标识
            //
            // 支持场景：
            // - RSG电子：下注→结算（2条记录，同一key）
            // - DG/SA真人：多次下注→结算（N条记录，同一key累加）
            // - T9Slot/QT：子订单（不同key，不会被合并）← 关键！
            //
            // 🎯 关键优化：去重同时重新读取Redis最新状态
            // 原因：Lua脚本标记processing后，平台可能调用BetResult更新了settlement_status
            //       如果不重新读取，会写入过期的数据（未结算版本）
            $mergedRecords = [];
            $uniqueKeys = [];  // 收集唯一的Redis Key

            // 第一遍：收集所有唯一的Redis Key
            foreach ($records as $record) {
                $redisKey = $record['redis_key'] ?? '';
                if (empty($redisKey)) {
                    $this->log->error('记录缺少redis_key', ['record' => $record]);
                    continue;
                }
                $uniqueKeys[$redisKey] = true;
            }

            // ✅ 批量重新读取Redis最新状态（避免竞态条件）
            // 🚀 性能优化：使用原生 PhpRedis pipeline，避免 Illuminate wrapper 中间层导致的歧义
            $redisCli = Redis::connection('work')->client();
            $pipe = $redisCli->pipeline();

            foreach (array_keys($uniqueKeys) as $redisKey) {
                $pipe->hGetAll($redisKey);
            }

            $results = $pipe->exec();
            if ($results === false || !is_array($results)) {
                throw new \RuntimeException('Redis pipeline hGetAll failed: exec() returned false');
            }

            // 组装结果
            $keysList = array_keys($uniqueKeys);
            foreach ($results as $index => $latestData) {
                $redisKey = $keysList[$index];
                if (!empty($latestData)) {
                    $latestData['redis_key'] = $redisKey;
                    $mergedRecords[$redisKey] = $latestData;
                } else {
                    // Redis记录已被删除（不应该发生，因为Lua脚本标记了processing）
                    $this->log->warning('Redis记录已消失', ['redis_key' => $redisKey]);
                }
            }

            // 清理：移除原来的foreach循环，因为已经重新读取了
            // $mergedRecords现在包含的是最新的Redis状态，不是Lua脚本读取时的旧状态
            // 性能：Pipeline批量读取，200条记录从300ms降到~20-30ms（10倍提升）

            // 3. 分组：需要新增 vs 需要更新
            $toInsert = [];
            $toUpdate = [];

            foreach ($mergedRecords as $record) {
                $orderNo = $record['order_no'];
                $settlementStatus = $record['settlement_status'] ?? 0;
                $platform = $record['platform'] ?? '';
                $betTime = $record['bet_time'] ?? 0;

                // ⚠️ 时序竞争防护：快速结算游戏跳过未结算记录
                //
                // 问题场景：电子游戏下注后立即结算（<1秒）
                // - T1: 下注完成 → Redis: settlement_status=0
                // - T2: SyncWorker读取 → 读到未结算状态
                // - T3: 结算完成 → Redis: settlement_status=1, win/diff已更新
                // - T4: SyncWorker写入 → 使用T2读到的旧数据（win=0）
                //
                // 解决策略：
                // 1. 快速结算游戏（RSG、MT等）：跳过未结算记录，等待结算完成
                // 2. 长周期游戏（真人、体育）：立即同步未结算记录，后续更新
                // 3. 超时记录（>60秒未结算）：强制同步，避免永久pending
                //
                // ✅ 快速结算平台列表（通常<5秒内结算）
                // 电子游戏：RSG, MT, ATG, O8(含STM/HS), BTG, SP, KT, TNINE_SLOT, QT
                // 真人：DG, RSGLIVE, SA, TNINE
                $fastSettlePlatforms = [
                    'RSG', 'RSGLIVE', 'MT', 'ATG', 'ATG2', 'ATG3', 'O8', 'STM', 'HS',  // O8及其供应商
                    'BTG', 'SP', 'KT', 'DG', 'SA', 'TNINE', 'TNINE_SLOT', 'QT', 'GW'
                ];
                $isFastSettle = in_array($platform, $fastSettlePlatforms);

                // 计算记录年龄；bet_time 缺失时视为已超时（强制落库，避免永久跳过）
                $recordAge = $betTime > 0 ? (time() - $betTime) : 61;
                if ($betTime == 0) {
                    $this->log->warning('[SyncWorker] 记录缺少 bet_time，强制落库', [
                        'order_no' => $orderNo,
                        'platform' => $platform,
                    ]);
                }

                if ($settlementStatus == 0) {
                    // 快速结算游戏 + 新记录（<60秒）→ 跳过，等待结算
                    if ($isFastSettle && $recordAge < 60) {
                        $this->log->debug('跳过未结算记录（快速结算游戏，等待结算）', [
                            'order_no' => $orderNo,
                            'platform' => $platform,
                            'record_age' => $recordAge,
                            'amount' => isset($record['amount']) ? round($record['amount'] / 100, 2) : 0,
                        ]);

                        $skippedRecords[$orderNo] = $record['redis_key'] ?? '';
                        continue;
                    }

                    // 其他情况：立即同步未结算记录
                    // - 长周期游戏（真人、体育等）
                    // - 超时记录（>60秒未结算，可能是长周期或异常）
                    $this->log->info('同步未结算记录', [
                        'order_no' => $orderNo,
                        'platform' => $platform,
                        'record_age' => $recordAge,
                        'reason' => $isFastSettle ? 'timeout' : 'long_cycle_game',
                    ]);
                }

                if ($existingRecords->has($orderNo)) {
                    // 已存在，准备更新
                    $toUpdate[] = $record;
                } else {
                    // 不存在，准备插入
                    $toInsert[] = $record;
                }
            }

            // 3.5. 批量将跳过记录重置为 pending（pipeline 减少 N 次 RTT）
            // 独立 try-catch：Redis 失败不应触发 DB rollback + syncRecordsFallback
            // 超时后 Lua 脚本会自动将 processing 记录重新入队，安全兜底
            if (!empty($skippedRecords)) {
                try {
                    $redisCli = Redis::connection('work')->client();
                    $pipe = $redisCli->pipeline();
                    foreach ($skippedRecords as $key) {
                        if ($key) {
                            $pipe->hSet($key, 'status', 'pending');
                        }
                    }
                    $pipe->exec();
                } catch (\Throwable $e) {
                    $this->log->warning('[SyncWorker] 重置 pending 状态失败，记录将在超时后自动重入队', [
                        'error' => $e->getMessage(),
                        'count' => count($skippedRecords),
                    ]);
                }
            }

            // 4. 批量插入新记录
            if (!empty($toInsert)) {
                $inserted = $this->batchInsertRecords($toInsert);
            }

            // 5. 批量更新已存在记录
            // 预先记录哪些记录在本次同步前 DB 已是 SETTLED，用于后续触发器过滤
            $preSettledOrderNos = [];
            foreach ($toUpdate as $r) {
                $orderNo = $r['order_no'];
                if (($existingRecords[$orderNo]->settlement_status ?? -1) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
                    $preSettledOrderNos[$orderNo] = true;
                }
            }
            if (!empty($toUpdate)) {
                $updated = $this->batchUpdateRecords($toUpdate, $existingRecords);
            }
            // 本轮实际新完成结算的记录（排除已结算重试），用于触发彩金/广播/打码量
            $freshlySettled = array_values(array_filter(
                $toUpdate,
                fn($r) => !isset($preSettledOrderNos[$r['order_no']])
            ));

            // 6. ✅ 统一查询新插入记录的完整信息（避免重复查询）
            // 这个查询结果会被彩金检查、高分广播、打码量统计、标记已同步四个功能共享使用
            if (!empty($toInsert)) {
                $insertedOrderNos = array_column($toInsert, 'order_no');
                $newlyInserted = PlayGameRecord::query()
                    ->whereIn('order_no', $insertedOrderNos)
                    ->select('id', 'order_no', 'platform_id', 'player_id', 'department_id', 'bet', 'win', 'original_data', 'game_code', 'created_at', 'type', 'settlement_status')
                    ->get()
                    ->keyBy('order_no');

                // 合并到 $existingRecords，后续方法可以直接使用
                foreach ($newlyInserted as $orderNo => $record) {
                    $existingRecords[$orderNo] = $record;
                }
            }

            // 6.5 修复：insertOrIgnore 跳过的已结算记录补做结算更新
            // 场景：进程B以status=0插入，进程A的Redis是status=1但insertOrIgnore跳过了
            //       若不补更新，DB行永远是settlement_status=0（结算数据丢失）
            $settlementReconcile = [];
            foreach ($toInsert as $r) {
                $orderNo = $r['order_no'];
                $dbRecord = $existingRecords[$orderNo] ?? null;
                if ($dbRecord
                    && $dbRecord->settlement_status == PlayGameRecord::SETTLEMENT_STATUS_UNSETTLED
                    && ($r['settlement_status'] ?? 0) == 1) {
                    $settlementReconcile[] = $r;
                }
            }
            if (!empty($settlementReconcile)) {
                $this->batchUpdateRecords($settlementReconcile, $existingRecords);
                // 这些记录是本轮补结算，纳入 freshlySettled 以触发彩金/广播/统计
                $freshlySettled = array_merge($freshlySettled, $settlementReconcile);
            }

            // 7. 批量触发彩金检查（仅对本轮实际新结算的记录触发，避免平台重试重复触发）
            $this->batchTriggerLottery($toInsert, $freshlySettled, $existingRecords);

            // 8. 批量触发高分广播检测（同上）
            $this->batchTriggerHighScoreBroadcast($toInsert, $freshlySettled, $existingRecords);

            // 9. ✅ 批量投递打码量统计（合并 toInsert + 本轮新结算，单次调用）
            $forStats = array_merge($toInsert, $freshlySettled);
            if (!empty($forStats)) {
                $this->batchSendBetStatistics($forStats, $existingRecords);
            }

            // 收集 markAsSynced 所需数据（提交前收集，提交后执行，避免 commit 失败致出队）
            $toSyncAfterCommit = []; // [redisKey => recordId]
            foreach ($mergedRecords as $redisKey => $record) {
                $orderNo = $record['order_no'];
                if (isset($skippedRecords[$orderNo])) {
                    continue;
                }
                $recordId = $existingRecords[$orderNo]->id ?? null;
                if ($recordId) {
                    $toSyncAfterCommit[$redisKey] = $recordId;
                } else {
                    $this->log->warning("无法标记为已同步，记录未找到", [
                        'order_no' => $orderNo,
                        'redis_key' => $redisKey,
                    ]);
                }
            }

            // 提交事务
            $dbConn->commit();

        } catch (\Throwable $e) {
            $dbConn->rollBack();

            // 回退到逐条处理，过滤已被标记为跳过的快速结算待结算记录
            $this->log->warning("批量同步失败，回退到逐条处理", [
                'error' => $e->getMessage(),
            ]);

            $fallbackRecords = empty($skippedRecords)
                ? $records
                : array_values(array_filter($records, fn($r) => !isset($skippedRecords[$r['order_no'] ?? ''])));

            return $this->syncRecordsFallback($fallbackRecords);
        }

        // commit 成功后才从队列移除，确保 DB 写入与出队的原子性（commit 失败则不出队）
        foreach ($toSyncAfterCommit as $redisKey => $recordId) {
            GameRecordCacheService::markAsSynced($redisKey, $recordId);
        }

        return [
            'inserted' => $inserted,
            'updated' => $updated,
            'failed' => $failed,
        ];
    }

    /**
     * 批量插入新记录
     */
    private function batchInsertRecords(array $records): int
    {
        if (empty($records)) {
            return 0;
        }

        // ✅ 从 Redis 缓存记录中补充 balance_before/balance_after 快照
        $records = MergeBetPlatformHelper::enrichInsertRecords($records);

        // 1. 批量查询玩家信息（一次性查询）
        $playerIds = array_unique(array_column($records, 'player_id'));
        $players = Player::query()
            ->whereIn('id', $playerIds)
            ->get()
            ->keyBy('id');

        // 2. 收集需要同步钱包的玩家ID，以及每个玩家的最新快照（bet_time 最大者）
        // 多笔下注在同一批次时，只用最近一笔的快照更新钱包，避免旧快照覆盖新余额
        $latestWalletSnapshot = []; // [player_id => ['after' => float, 'bet_time' => int, 'order_no' => string]]
        foreach ($records as $record) {
            $snapshot = MergeBetPlatformHelper::getBalanceSnapshot($record);
            if (($record['settlement_status'] ?? 0) == 0
                && ($record['amount'] ?? 0) > 0
                && $snapshot['after'] !== null) {
                $playerId = $record['player_id'];
                $betTime = (int)($record['bet_time'] ?? 0);
                if (!isset($latestWalletSnapshot[$playerId])
                    || $betTime > $latestWalletSnapshot[$playerId]['bet_time']) {
                    $latestWalletSnapshot[$playerId] = [
                        'after'    => $snapshot['after'],
                        'bet_time' => $betTime,
                        'order_no' => $record['order_no'],
                    ];
                }
            }
        }

        // 3. 批量查询钱包（用于同步）
        $wallets = [];
        if (!empty($latestWalletSnapshot)) {
            $wallets = PlayerPlatformCash::query()
                ->whereIn('player_id', array_keys($latestWalletSnapshot))
                ->get()
                ->keyBy('player_id');
        }

        // 4. 构建插入数据
        $insertData = [];
        $now = Carbon::now()->toDateTimeString();

        foreach ($records as $record) {
            $playerId = $record['player_id'];
            $player = $players[$playerId] ?? null;

            if (!$player) {
                $this->log->warning("玩家不存在，跳过插入", [
                    'player_id' => $playerId,
                    'order_no' => $record['order_no'],
                ]);
                continue;
            }

            // 🎯 单位转换：Redis 存储的是"分"（整数），MySQL 需要"元"（小数）
            // amount/win/diff 存储为"分"，需要转换为"元"
            $amountInYuan = isset($record['amount']) ? round($record['amount'] / 100, 2) : 0;
            $winInYuan = isset($record['win']) ? round($record['win'] / 100, 2) : 0;
            $diffInYuan = isset($record['diff']) ? round($record['diff'] / 100, 2) : 0;
            // ⚠️ balance_before/after 已经被 enrichInsertRecords 转换为"元"，不需要再除以100
            $balanceBeforeInYuan = isset($record['balance_before']) && $record['balance_before'] !== ''
                ? round($record['balance_before'], 2) : null;
            $balanceAfterInYuan = isset($record['balance_after']) && $record['balance_after'] !== ''
                ? round($record['balance_after'], 2) : null;

            // 🔍 统一日志：记录转换后的值（使用平台专属 logger）
            $platform = $record['platform'] ?? '';
            $platformLogger = $this->getPlatformLogger($platform);
            $platformLogger->info('💰 [金额流转-同步] Redis → Database', [
                'order_no' => $record['order_no'],
                'amount_cents' => $record['amount'] ?? null,
                'amount_yuan' => $amountInYuan,
                'win_cents' => $record['win'] ?? null,
                'win_yuan' => $winInYuan,
                'diff_cents' => $record['diff'] ?? null,
                'diff_yuan' => $diffInYuan,
                'balance_before' => $balanceBeforeInYuan,
                'balance_after' => $balanceAfterInYuan,
            ]);

            $insertData[] = [
                'player_id' => $playerId,
                'parent_player_id' => $player->recommend_id ?? 0,
                'agent_player_id' => $player->recommend_promoter->recommend_id ?? 0,
                'player_uuid' => $player->uuid,
                'department_id' => $player->department_id ?? 0,
                'order_no' => $record['order_no'],
                'platform_id' => $record['platform_id'],
                'bet' => $amountInYuan,
                'win' => $winInYuan,
                'diff' => $diffInYuan,
                'game_code' => $record['game_code'] ?? '',
                'settlement_status' => $record['settlement_status'] ?? 0,
                // ⚠️ status 字段由分佣结算流程单独处理，不在此设置
                'order_time' => $record['created_at'] ?? $now,
                'original_data' => $record['original_data'] ?? '{}',
                'action_data' => $record['action_data'] ?? null,
                'platform_action_at' => $record['platform_action_at'] ?? null,
                'balance_before' => $balanceBeforeInYuan,
                'balance_after' => $balanceAfterInYuan,
                'created_at' => $now,
                'updated_at' => $now,
            ];

        }

        // 5. 统一写入钱包余额（每个玩家只写最新快照，避免旧快照覆盖新余额）
        foreach ($latestWalletSnapshot as $playerId => $snapInfo) {
            $wallet = $wallets[$playerId] ?? null;
            if (!$wallet) {
                continue;
            }
            $beforeBalance = $wallet->money;
            $wallet->money = $snapInfo['after'];
            $wallet->save();

            $this->log->info("批量同步钱包余额（快照）", [
                'player_id' => $playerId,
                'before'    => $beforeBalance,
                'after'     => $wallet->money,
                'order_no'  => $snapInfo['order_no'],
            ]);
        }

        if (empty($insertData)) {
            return 0;
        }

        // 6. 批量插入（一次性插入所有记录）
        // ⚠️ 使用 insertOrIgnore 避免唯一键冲突导致整批回滚
        // 冲突记录（DB 中已存在）会被静默跳过，由后续的 batchUpdateRecords 或下次同步处理
        try {
            PlayGameRecord::query()->insertOrIgnore($insertData);
        } catch (\Throwable $e) {
            $this->log->error('[batchInsertRecords] 插入失败', [
                'error' => $e->getMessage(),
                'count' => count($insertData),
            ]);
            throw $e;
        }

        $this->log->info("批量插入记录", [
            'count' => count($insertData),
        ]);

        // ⚠️ 已删除：批量创建 DeliveryRecord（PlayerDeliveryRecord.TYPE_BET 已废弃，2026-08-18）
        // 理由：PlayGameRecord 已记录完整余额快照，不需要重复写入 PlayerDeliveryRecord
        // 性能收益：减少不必要的数据库查询和循环操作

        return count($insertData);
    }

    /**
     * 批量发送打码量统计到队列（优化版：按玩家+日期分组合并）
     *
     * ⚠️ 优化前：每条记录投递一次 → 100笔游戏 = 100条队列消息
     * ✅ 优化后：按玩家+日期分组 → 100笔游戏 = 1条队列消息
     *
     * 优势：
     * - 减少队列消息数量（最多减少 99%）
     * - 减少消费者处理次数
     * - 减少 Redis Lua 脚本执行次数
     *
     * @param array $insertedRecords 已插入的记录数据（用于获取 order_no）
     * @param Collection $existingRecords 已查询的记录集合（keyBy order_no）
     * @return void
     */
    private function batchSendBetStatistics(array $insertedRecords, Collection $existingRecords): void
    {
        try {
            // ✅ 按 player_id + stat_type + date 分组
            $grouped = [];

            foreach ($insertedRecords as $insertData) {
                $orderNo = $insertData['order_no'];

                // betKind=3 (Free Spin) 不计入打码量（玩家未实际下注，业务规则）
                // 其他平台无 bet_kind 字段，默认值 1 不过滤
                if (($insertData['bet_kind'] ?? 1) == 3) {
                    continue;
                }

                if (!isset($existingRecords[$orderNo])) {
                    continue;
                }

                $record = $existingRecords[$orderNo];

                // ✅ 过滤条件（已结算、下注类型、有押注金额）
                if ($record->settlement_status != PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                    || ($record->type ?? PlayGameRecord::TYPE_BET) != PlayGameRecord::TYPE_BET
                    || $record->bet <= 0) {
                    continue;
                }

                // ✅ 提取日期（仅用于分组，实际时区转换在消费者中进行）
                // ⚠️ 注意：$record->created_at 可能是 UTC 时间（2026-07-31T17:02:01.000000Z）
                // 这里转换为本地时区只是为了按"本地日期"分组
                // 消费者会再次转换以确保统计到正确的日期维度
                $createdAt = \Carbon\Carbon::parse($record->created_at)->setTimezone('Asia/Shanghai');
                $date = $createdAt->format('Y-m-d');

                // ✅ 分组 Key: player_id + date（本地日期）
                $groupKey = "{$record->player_id}_{$date}";

                if (!isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'player_id' => $record->player_id,
                        'date' => $date,  // ✅ 记录日期（用于批次ID）
                        'bet_amount' => 0,
                        'count' => 0,
                        'created_at' => $record->created_at,  // 使用第一条记录的时间
                        'game_codes' => [],
                        'record_ids' => [],  // ✅ 记录所有涉及的 record ID（用于生成唯一批次ID）
                        'platform_amounts' => [],  // 按 platform_id 拆分的打码量，用于积分计算
                    ];
                }

                $grouped[$groupKey]['bet_amount'] += $record->bet;
                $grouped[$groupKey]['count']++;
                $grouped[$groupKey]['game_codes'][] = $record->game_code ?? 'unknown';
                $grouped[$groupKey]['record_ids'][] = $record->id;  // ✅ 收集 record ID
                $platformId = $record->platform_id;
                $grouped[$groupKey]['platform_amounts'][$platformId] =
                    ($grouped[$groupKey]['platform_amounts'][$platformId] ?? 0) + $record->bet;
            }

            // ✅ 批量投递（每组一条消息）
            foreach ($grouped as $groupData) {
                // ✅ 生成唯一批次ID：player_id + date + 所有涉及的 record IDs 的哈希
                // 用途：防止队列重试时重复累加
                // 格式：batch_{player_id}_{date}_{md5}
                $batchId = sprintf(
                    'batch_%d_%s_%s',
                    $groupData['player_id'],
                    $groupData['date'],
                    substr(md5(implode(',', $groupData['record_ids'])), 0, 8)
                );

                // 发送打码量统计队列
                \Webman\RedisQueue\Client::send('bet-statistics', [
                    'player_id'       => $groupData['player_id'],
                    'stat_type'       => 'game',
                    'bet_amount'      => $groupData['bet_amount'],
                    'source'          => 'batch_' . count(array_unique($groupData['game_codes'])) . '_games',
                    'created_at'      => $groupData['created_at'],
                    'batch_count'     => $groupData['count'],
                    'batch_id'        => $batchId,
                    'platform_amounts' => $groupData['platform_amounts'], // { platform_id => amount }，供紅包牆按平台過濾
                ]);

                // ✅ 新增：同时发送积分队列（跨项目投递到 gk_api）
                // 注意：gk_api 和 gk_work 共用同一个 Redis，队列可以跨项目
                // platform_amounts: { platform_id => bet_amount }，消费者按各平台积分基数分别计算
                PlayerPointsQueueService::send([
                    'player_id'        => $groupData['player_id'],
                    'platform_amounts' => $groupData['platform_amounts'],
                    'source'           => 'betting',
                    'created_at'       => $groupData['created_at'],
                    'batch_id'         => $batchId,
                    'record_ids'       => $groupData['record_ids'],
                ]);
            }

            if (!empty($grouped)) {
                $this->log->info('[BetStats] 批量投递打码量统计+积分队列（分组优化）', [
                    'total_records' => count($insertedRecords),
                    'grouped_messages' => count($grouped),
                    'queues_sent' => ['bet-statistics', 'player-points'],
                    'reduction' => count($insertedRecords) > 0
                        ? round((1 - count($grouped) / count($insertedRecords)) * 100, 1) . '%'
                        : '0%',
                ]);
            }
        } catch (\Exception $e) {
            // 统计投递失败不影响主业务
            $this->log->error('[BetStats] 批量投递失败', [
                'error' => $e->getMessage(),
                'count' => count($insertedRecords),
            ]);
        }
    }

    /**
     * 批量更新已存在记录
     */
    private function batchUpdateRecords(array $records, $existingRecords): int
    {
        $updated = 0;

        // 收集需要同步钱包的玩家（合并平台累加下注）
        $walletSyncNeeded = [];

        foreach ($records as $record) {
            $orderNo = $record['order_no'];
            $settlementStatus = $record['settlement_status'] ?? 0;
            $platform = $record['platform'] ?? '';

            /** @var PlayGameRecord $existing */
            $existing = $existingRecords[$orderNo] ?? null;

            if (!$existing) {
                continue;
            }

            $needUpdate = false;

            // ✅ 合并下注平台：允许未结算状态下更新bet和balance_after（DG/RSGLIVE同局多笔下注累加）
            if (MergeBetPlatformHelper::isMergePlatform($platform) && $settlementStatus == 0) {
                if (MergeBetPlatformHelper::updateMergedBetBalance($existing, $record)) {
                    $needUpdate = true;
                }
                // 更新 balance_after 为最新余额（balance_before 保持首次下注前的值不变）
                if (isset($record['balance_after']) && $record['balance_after'] !== '') {
                    // ⚠️ balance_after 在这里还是 Redis 原始值（分），需要除以100
                    // 因为 updateMergedBetBalance 没有经过 enrichInsertRecords 转换
                    $balanceAfterInYuan = round($record['balance_after'] / 100, 2);

                    if ($balanceAfterInYuan != $existing->balance_after) {
                        $existing->balance_after = $balanceAfterInYuan;
                        $needUpdate = true;

                        // 收集钱包同步信息：同一玩家多笔下注时保留 bet_time 最大者，避免旧快照覆盖新余额
                        $betTime = (int)($record['bet_time'] ?? 0);
                        $pid = $existing->player_id;
                        if (!isset($walletSyncNeeded[$pid])
                            || $betTime > $walletSyncNeeded[$pid]['bet_time']) {
                            $walletSyncNeeded[$pid] = [
                                'balance_after' => $balanceAfterInYuan,
                                'order_no'      => $orderNo,
                                'bet_time'      => $betTime,
                            ];
                        }
                    }
                }
            }

            // ✅ 更新结算状态（所有平台）
            if ($settlementStatus == 1) {
                // 平台重试结算回调时 DB 可能已是 SETTLED，跳过重复写入和统计触发
                if ($existing->settlement_status == PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
                    continue;
                }
                // 🎯 单位转换：Redis 存储的是"分"，MySQL 需要"元"
                $existing->win = isset($record['win']) ? round($record['win'] / 100, 2) : 0;
                $existing->diff = isset($record['diff']) ? round($record['diff'] / 100, 2) : 0;
                $existing->settlement_status = PlayGameRecord::SETTLEMENT_STATUS_SETTLED;
                // ⚠️ status 字段（分佣状态）由专门的分佣结算流程处理，不在此更新

                if (isset($record['platform_action_at'])) {
                    $existing->platform_action_at = $record['platform_action_at'];
                }
                if (isset($record['action_data'])) {
                    $existing->action_data = $record['action_data'];
                }

                $needUpdate = true;
            }

            if ($needUpdate) {
                $existing->save();
                $updated++;
            }
        }

        // ✅ 批量同步钱包余额（合并平台累加下注后）
        if (!empty($walletSyncNeeded)) {
            $playerIds = array_keys($walletSyncNeeded);
            $wallets = PlayerPlatformCash::query()
                ->whereIn('player_id', $playerIds)
                ->get()
                ->keyBy('player_id');

            foreach ($walletSyncNeeded as $playerId => $syncInfo) {
                $wallet = $wallets[$playerId] ?? null;
                if ($wallet) {
                    $beforeBalance = $wallet->money;
                    $wallet->money = $syncInfo['balance_after'];
                    $wallet->save();

                    $this->log->info("批量更新：同步钱包余额（合并平台累加）", [
                        'player_id' => $playerId,
                        'before' => $beforeBalance,
                        'after' => $wallet->money,
                        'order_no' => $syncInfo['order_no'],
                    ]);
                }
            }
        }

        return $updated;
    }

    /**
     * 批量触发彩金检查
     */
    private function batchTriggerLottery(array $insertedRecords, array $updatedRecords, $existingRecords): void
    {
        $lotteryTriggers = [];

        // 1. 检查新插入的已结算记录
        // ✅ 直接从 $existingRecords 获取完整信息（已在 syncBatchRecords 中统一查询）
        foreach ($insertedRecords as $record) {
            // betKind=3 (Free Spin) 不参与彩金（玩家未实际下注，业务规则）
            // 其他平台无 bet_kind 字段，默认值 1 不过滤
            if (($record['bet_kind'] ?? 1) == 3) {
                continue;
            }

            // ✅ 只处理正常结算的记录，排除取消记录
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
                $orderNo = $record['order_no'];
                /** @var PlayGameRecord $dbRecord */
                $dbRecord = $existingRecords[$orderNo] ?? null;

                if ($dbRecord && $dbRecord->bet > 0) {
                    $lotteryTriggers[] = [
                        'order_no' => $dbRecord->order_no,
                        'platform_id' => $dbRecord->platform_id,
                        'player_id' => $dbRecord->player_id,
                        'bet' => $dbRecord->bet,
                        'original_data' => $dbRecord->original_data ?? '{}',
                        'record_id' => $dbRecord->id,
                    ];
                }
            }
        }

        // 2. 检查更新后的已结算记录
        foreach ($updatedRecords as $record) {
            // betKind=3 (Free Spin) 不参与彩金（玩家未实际下注，业务规则）
            if (($record['bet_kind'] ?? 1) == 3) {
                continue;
            }

            // ✅ 只处理正常结算的记录，排除取消记录
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
                /** @var PlayGameRecord $existing */
                $existing = $existingRecords[$record['order_no']] ?? null;

                if ($existing && $existing->bet > 0) {
                    $lotteryTriggers[] = [
                        'order_no' => $existing->order_no,
                        'player_id' => $existing->player_id,
                        'bet' => $existing->bet,
                        'original_data' => $existing->original_data ?? '{}',
                        'record_id' => $existing->id,
                        'platform_id' => $existing->platform_id,
                    ];
                }
            }
        }

        // ✅ 性能优化：批量预加载平台信息（避免 N+1 查询）
        $platformIds = array_unique(array_column($lotteryTriggers, 'platform_id'));
        $platforms = [];
        if (!empty($platformIds)) {
            $platforms = \app\model\GamePlatform::query()
                ->whereIn('id', $platformIds)
                ->get()
                ->keyBy('id');
        }

        // 3. 批量发送到彩金队列
        $sentCount = 0;
        $filteredCount = 0;

        foreach ($lotteryTriggers as $trigger) {
            // 获取平台code
            $platform = $platforms[$trigger['platform_id']] ?? null;
            $platformCode = $platform->code ?? '';

            // ✅ 安全检查：未知平台（platformCode为空）一律拦截，防止意外触发彩金
            if (empty($platformCode)) {
                $this->log->warning('⚠️ 未知平台拦截彩金触发', [
                    'order_no' => $trigger['order_no'],
                    'platform_id' => $trigger['platform_id'],
                ]);
                $filteredCount++;
                continue;
            }

            // 应用过滤规则
            if (!$this->shouldTriggerLotteryFromData($trigger, $platformCode)) {
                $filteredCount++;
                continue;
            }

            try {
                Client::send('game-lottery', [
                    'player_id' => $trigger['player_id'],
                    'bet' => $trigger['bet'],
                    'play_game_record_id' => $trigger['record_id'] ?? 0,
                ]);
                $sentCount++;
            } catch (\Throwable $e) {
                $this->log->warning('⚠️ 彩金队列触发失败', [
                    'order_no' => $trigger['order_no'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (count($lotteryTriggers) > 0) {
            $this->log->info('🎰 批量触发彩金检查', [
                'total' => count($lotteryTriggers),
                'sent' => $sentCount,
                'filtered' => $filteredCount,
            ]);
        }
    }

    /**
     * 批量触发高分广播检测
     */
    private function batchTriggerHighScoreBroadcast(array $insertedRecords, array $updatedRecords, $existingRecords): void
    {
        $broadcastTriggers = [];

        // 1. 收集所有需要检查的渠道ID和平台ID
        // ✅ 直接从 $existingRecords 获取完整信息（已在 syncBatchRecords 中统一查询）
        $departmentIds = [];
        $platformIds = [];

        // 从新插入记录中收集
        foreach ($insertedRecords as $record) {
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                && ($record['win'] ?? 0) > 0) {
                $orderNo = $record['order_no'];
                $dbRecord = $existingRecords[$orderNo] ?? null;

                if ($dbRecord) {
                    $departmentIds[] = $dbRecord->department_id ?? 0;
                    $platformIds[] = $dbRecord->platform_id ?? 0;
                }
            }
        }

        // 从已存在记录中获取更新记录的 department_id
        foreach ($updatedRecords as $record) {
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                && ($record['win'] ?? 0) > 0) {
                $existing = $existingRecords[$record['order_no']] ?? null;
                if ($existing) {
                    $departmentIds[] = $existing->department_id ?? 0;
                    $platformIds[] = $existing->platform_id ?? 0;
                }
            }
        }

        if (empty($departmentIds)) {
            return;
        }

        // 4. 批量查询平台信息（通过 code 识别真人视讯平台）
        $platformIds = array_unique(array_filter($platformIds));
        $livePlatformIds = [];
        if (!empty($platformIds)) {
            $platforms = GamePlatform::query()
                ->whereIn('id', $platformIds)
                ->select('id', 'code')
                ->get();

            foreach ($platforms as $platform) {
                // 通过平台唯一 code 判断是否是真人视讯
                if (in_array($platform->code, $this->getExcludedPlatformCodes())) {
                    $livePlatformIds[] = $platform->id;
                    $this->log->debug('真人视讯平台跳过高分广播', [
                        'platform_id' => $platform->id,
                        'platform_code' => $platform->code,
                    ]);
                }
            }
        }

        // 5. 批量获取阈值配置（一次性查询所有渠道）
        $departmentIds = array_unique($departmentIds);
        $thresholds = HighScoreBroadcastService::batchGetThresholds($departmentIds);

        $this->log->info('🔍 高分广播阈值查询结果', [
            'department_ids' => $departmentIds,
            'thresholds' => $thresholds,
            'live_platform_ids' => $livePlatformIds,
        ]);

        // 6. 检查新插入的已结算记录
        // ✅ 使用 $existingRecords 中的完整信息（已包含新插入记录）
        foreach ($insertedRecords as $record) {
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                && ($record['win'] ?? 0) > 0) {
                $orderNo = $record['order_no'];
                /** @var PlayGameRecord $dbRecord */
                $dbRecord = $existingRecords[$orderNo] ?? null;

                if (!$dbRecord) {
                    continue;
                }

                $platformId = $dbRecord->platform_id;

                // 跳过真人视讯平台
                if (in_array($platformId, $livePlatformIds)) {
                    continue;
                }

                $departmentId = $dbRecord->department_id ?? 0;
                $threshold = $thresholds[$departmentId] ?? null;

                $this->log->info('🔍 高分广播新记录检查', [
                    'order_no' => $orderNo,
                    'win' => $dbRecord->win,
                    'threshold' => $threshold,
                    'department_id' => $departmentId,
                    'platform_id' => $platformId,
                    'passed' => ($threshold !== null && $threshold > 0 && $dbRecord->win >= $threshold),
                ]);

                // 只有达到阈值才加入触发列表
                if ($threshold !== null && $threshold > 0 && $dbRecord->win >= $threshold) {
                    $broadcastTriggers[] = [
                        'record_id' => $dbRecord->id,
                        'player_id' => $dbRecord->player_id,
                        'department_id' => $dbRecord->department_id,
                        'win' => $dbRecord->win,
                    ];
                }
            }
        }

        // 7. 检查更新后的已结算记录
        foreach ($updatedRecords as $record) {
            if (($record['settlement_status'] ?? 0) == PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                && ($record['win'] ?? 0) > 0) {
                /** @var PlayGameRecord $existing */
                $existing = $existingRecords[$record['order_no']] ?? null;

                if ($existing) {
                    // 跳过真人视讯平台
                    if (in_array($existing->platform_id, $livePlatformIds)) {
                        continue;
                    }

                    $threshold = $thresholds[$existing->department_id] ?? null;

                    $this->log->info('🔍 高分广播更新记录检查', [
                        'order_no' => $record['order_no'],
                        'existing_win' => $existing->win,
                        'record_win' => $record['win'] ?? null,
                        'threshold' => $threshold,
                        'department_id' => $existing->department_id,
                        'platform_id' => $existing->platform_id,
                        'passed' => ($threshold !== null && $threshold > 0 && $existing->win >= $threshold),
                    ]);

                    // 只有达到阈值才触发
                    if ($threshold !== null && $threshold > 0 && $existing->win >= $threshold) {
                        $broadcastTriggers[] = [
                            'record_id' => $existing->id,
                            'player_id' => $existing->player_id,
                            'department_id' => $existing->department_id,
                            'win' => $existing->win,
                        ];
                    }
                }
            }
        }

        // 8. 批量发送到高分广播队列
        $sentCount = 0;
        foreach ($broadcastTriggers as $trigger) {
            try {
                Client::send('high-score-broadcast', [
                    'record_id' => $trigger['record_id'],
                    'player_id' => $trigger['player_id'],
                    'department_id' => $trigger['department_id'],
                    'win' => $trigger['win'],
                ]);
                $sentCount++;
                $this->log->info('✅ 高分广播队列发送成功', [
                    'record_id' => $trigger['record_id'],
                    'player_id' => $trigger['player_id'],
                    'win' => $trigger['win'],
                ]);
            } catch (\Throwable $e) {
                $this->log->error('❌ 高分广播队列发送失败', [
                    'record_id' => $trigger['record_id'],
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        if (count($broadcastTriggers) > 0) {
            $this->log->info('🎉 批量触发高分广播', [
                'total' => count($broadcastTriggers),
                'sent' => $sentCount,
            ]);
        }
    }

    /**
     * 检查是否应该触发彩金（从原始数据）
     */
    private function shouldTriggerLotteryFromData(array $data, string $platformCode = ''): bool
    {
        // 1. 下注金额必须大于0
        if (($data['bet'] ?? 0) <= 0) {
            return false;
        }

        // 2. 过滤真人视讯和体育平台（只保留电子游戏平台参与彩金）
        if (in_array($platformCode, $this->getExcludedPlatformCodes())) {
            return false;
        }

        // 3. 过滤BTG鱼机游戏
        $originalData = json_decode($data['original_data'] ?? '{}', true);
        if (is_array($originalData)) {
            // 处理关联数组和索引数组两种情况
            $gameType = null;

            // 索引数组：[{...}, {...}]
            if (isset($originalData[0]) && is_array($originalData[0])) {
                $gameType = $originalData[0]['game_type'] ?? null;
            } // 关联数组：{game_type: "fish", ...}
            elseif (isset($originalData['game_type'])) {
                $gameType = $originalData['game_type'];
            }

            if ($gameType === 'fish') {
                return false;
            }
        }

        return true;
    }

    /**
     * 回退到逐条处理（批量失败时）
     */
    private function syncRecordsFallback(array $records): array
    {
        // ⚠️ 注意：此路徑不額外發送 bet-statistics。
        // 批量路徑在 commit 前已發送統計訊息到 Redis 隊列；commit 失敗後那些訊息
        // 仍留在隊列中等待消費，重複發送反而會造成打碼量雙計。
        // 若批量發送也一同失敗（Redis 故障），此輪打碼量會遺漏，屬已知可接受邊界情況。
        $this->log->warning('[Fallback] 批量同步失敗，回退逐條處理，bet-statistics 依賴批量路徑已入隊訊息', [
            'record_count' => count($records),
        ]);

        $synced = 0;
        $failed = 0;

        foreach ($records as $record) {
            try {
                $this->syncSingleRecord($record);
                $synced++;
            } catch (\Throwable $e) {
                $failed++;
                $this->log->error("同步失败", [
                    'order_no' => $record['order_no'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);

                GameRecordCacheService::markAsFailed(
                    $record['redis_key'],
                    $e->getMessage()
                );
            }
        }

        return [
            'inserted' => 0,
            'updated' => $synced,
            'failed' => $failed,
        ];
    }

    /**
     * 同步单条记录
     */
    private function syncSingleRecord(array $record): void
    {
        $orderNo = $record['order_no'];
        $playerId = $record['player_id'];
        $platformId = $record['platform_id'];

        // ⚠️ Fallback 竞态修复：重新从 Redis 读取最新状态
        // 原因：$record 是 Lua 脚本读取时的旧快照，批量路径失败时 settle 可能已完成
        // 如果不重新读取，会把 bet 时的未结算快照写入数据库，导致永久未结算
        $redisKey = $record['redis_key'] ?? '';
        if ($redisKey) {
            $latestData = Redis::connection('work')->client()->hGetAll($redisKey);
            if (!empty($latestData)) {
                // 保留 redis_key，其余字段用最新数据覆盖
                $latestData['redis_key'] = $redisKey;
                $record = $latestData;
                $this->log->info('[Fallback] 已重新读取Redis最新状态', [
                    'order_no' => $orderNo,
                    'settlement_status' => $latestData['settlement_status'] ?? 0,
                    'diff' => $latestData['diff'] ?? 0,
                ]);
            }
        }

        $settlementStatus = $record['settlement_status'] ?? 0;

        // 🎯 单位转换：Redis 存储的是"分"（整数），MySQL 需要"元"（小数）
        // ⚠️ 重要：fallback 路径传入的 $record 是原始 Redis 数据，未经过 enrichInsertRecords 转换
        // 必须在这里手动转换所有金额字段
        $amountInYuan = isset($record['amount']) ? round($record['amount'] / 100, 2) : 0;
        $winInYuan = isset($record['win']) ? round($record['win'] / 100, 2) : 0;
        $diffInYuan = isset($record['diff']) ? round($record['diff'] / 100, 2) : 0;
        $balanceBeforeInYuan = isset($record['balance_before']) && $record['balance_before'] !== ''
            ? round($record['balance_before'] / 100, 2) : null;
        $balanceAfterInYuan = isset($record['balance_after']) && $record['balance_after'] !== ''
            ? round($record['balance_after'] / 100, 2) : null;

        // 🔍 诊断日志：fallback路径金额转换
        $platform = $record['platform'] ?? '';
        $platformLogger = $this->getPlatformLogger($platform);
        $platformLogger->info('💰 [金额流转-Fallback] Redis → Database', [
            'order_no' => $orderNo,
            'amount_cents' => $record['amount'] ?? null,
            'amount_yuan' => $amountInYuan,
            'win_cents' => $record['win'] ?? null,
            'win_yuan' => $winInYuan,
            'diff_cents' => $record['diff'] ?? null,
            'diff_yuan' => $diffInYuan,
            'balance_before_cents' => $record['balance_before'] ?? null,
            'balance_before_yuan' => $balanceBeforeInYuan,
            'balance_after_cents' => $record['balance_after'] ?? null,
            'balance_after_yuan' => $balanceAfterInYuan,
        ]);

        // 开启事务
        Db::beginTransaction();

        try {
            // 1. 检查是否已存在
            /** @var PlayGameRecord $existing */
            $existing = PlayGameRecord::query()->where('order_no', $orderNo)->first();

            if ($existing) {
                // 已存在，更新
                $needUpdate = false;
                $platform = $record['platform'] ?? '';

                // ✅ 合并下注平台：允许未结算状态下更新bet和balance_after（DG/RSGLIVE同局多笔下注累加）
                if (MergeBetPlatformHelper::isMergePlatform($platform) && $settlementStatus == 0) {
                    // 🎯 使用已转换的金额
                    if ($amountInYuan != $existing->bet) {
                        $existing->bet = $amountInYuan;
                        $needUpdate = true;

                        $this->log->info("{$platform}合并下注：更新累计金额", [
                            'order_no' => $orderNo,
                            'new_bet' => $existing->bet,
                            'record_id' => $existing->id,
                        ]);
                    }

                    // 更新 balance_after 为最新余额（balance_before 保持首次下注前的值不变）
                    if ($balanceAfterInYuan !== null) {
                        // 🎯 使用已转换的余额

                        if ($balanceAfterInYuan != $existing->balance_after) {
                            $oldBalanceAfter = $existing->balance_after;
                            $existing->balance_after = $balanceAfterInYuan;
                            $needUpdate = true;

                            // 同步钱包余额（使用已转换的余额）
                            if ($balanceAfterInYuan !== null) {
                                $wallet = PlayerPlatformCash::query()->where('player_id', $playerId)
                                    ->lockForUpdate()
                                    ->first();

                                if ($wallet) {
                                    $beforeWalletBalance = $wallet->money;
                                    $wallet->money = $balanceAfterInYuan;
                                    $wallet->save();

                                    $this->log->info("{$platform}合并下注：同步钱包余额", [
                                        'player_id' => $playerId,
                                        'before' => $beforeWalletBalance,
                                        'after' => $wallet->money,
                                        'order_no' => $orderNo,
                                    ]);
                                }
                            }
                        }
                    }
                }

                // ✅ 更新结算状态（所有平台）
                if ($settlementStatus == 1) {
                    // 🎯 使用已转换的金额
                    $existing->win = $winInYuan;
                    $existing->diff = $diffInYuan;
                    $existing->settlement_status = PlayGameRecord::SETTLEMENT_STATUS_SETTLED;
                    if (isset($record['platform_action_at'])) {
                        $existing->platform_action_at = $record['platform_action_at'];
                    }
                    if (isset($record['action_data'])) {
                        $existing->action_data = $record['action_data'];
                    }
                    $needUpdate = true;

                    $this->log->info("更新结算记录", [
                        'order_no' => $orderNo,
                        'record_id' => $existing->id,
                    ]);

                    // ✅ 触发彩金检查
                    $this->triggerLotteryCheck($existing);
                }

                if ($needUpdate) {
                    $existing->save();
                }

                // 标记为已同步
                GameRecordCacheService::markAsSynced($record['redis_key'], $existing->id);

            } else {
                // 不存在，创建新记录
                $player = Player::query()->find($playerId);
                if (!$player) {
                    throw new \Exception("玩家不存在: {$playerId}");
                }

                // 2. 钱包同步（使用 Lua 脚本执行时的余额快照，而非当前 Redis 余额）
                // 🎯 使用已转换的金额判断
                if ($settlementStatus == 0 && $amountInYuan > 0 && $balanceAfterInYuan !== null) {
                    /** @var PlayerPlatformCash $wallet */
                    $wallet = PlayerPlatformCash::query()->where('player_id', $playerId)
                        ->lockForUpdate()
                        ->first();

                    if ($wallet) {
                        $beforeBalance = $wallet->money;
                        $wallet->money = $balanceAfterInYuan;
                        $wallet->save();

                        $this->log->info("同步钱包余额（快照）", [
                            'player_id' => $playerId,
                            'before' => $beforeBalance,
                            'after' => $wallet->money,
                            'order_no' => $orderNo,
                        ]);
                    }
                }

                // 3. 创建游戏记录
                $gameRecord = new PlayGameRecord();
                $gameRecord->player_id = $playerId;
                $gameRecord->parent_player_id = $player->recommend_id ?? 0;
                $gameRecord->agent_player_id = $player->recommend_promoter->recommend_id ?? 0;
                $gameRecord->player_uuid = $player->uuid;
                $gameRecord->department_id = $player->department_id ?? 0;
                $gameRecord->order_no = $orderNo;
                $gameRecord->platform_id = $platformId;
                // 🎯 使用已转换的金额（元）
                $gameRecord->bet = $amountInYuan;
                $gameRecord->win = $winInYuan;
                $gameRecord->diff = $diffInYuan;
                $gameRecord->game_code = $record['game_code'] ?? '';
                $gameRecord->settlement_status = $settlementStatus;
                $gameRecord->order_time = $record['created_at'] ?? Carbon::now()->toDateTimeString();
                $gameRecord->original_data = $record['original_data'] ?? '{}';
                // 🎯 使用已转换的余额快照
                $gameRecord->balance_before = $balanceBeforeInYuan;
                $gameRecord->balance_after = $balanceAfterInYuan;

                if (isset($record['action_data'])) {
                    $gameRecord->action_data = $record['action_data'];
                }
                if (isset($record['platform_action_at'])) {
                    $gameRecord->platform_action_at = $record['platform_action_at'];
                }

                $gameRecord->save();

                // 🎉 高分广播检测（2026-05-14 优化：改为异步队列，避免阻塞同步流程）
                // ✅ 优化：提前检查是否达到阈值，减少不必要的队列消息
                // ⚠️ 2026-05-18：排除真人视讯平台，不发送高分广播
                if ($gameRecord->settlement_status == PlayGameRecord::SETTLEMENT_STATUS_SETTLED
                    && $gameRecord->win > 0) {
                    try {
                        // 检查是否是真人视讯平台（通过 code 识别）
                        $platform = GamePlatform::query()->find($gameRecord->platform_id);
                        if ($platform && in_array($platform->code, $this->getExcludedPlatformCodes())) {
                            // 真人视讯平台不发送高分广播
                            $this->log->debug('真人视讯平台跳过高分广播', [
                                'record_id' => $gameRecord->id,
                                'platform_code' => $platform->code,
                                'win' => $gameRecord->win,
                            ]);
                        } else {
                            // 获取该渠道的高分广播阈值
                            $threshold = HighScoreBroadcastService::getThreshold($gameRecord->department_id);

                            // 只有达到阈值才发送到队列
                            if ($threshold !== null && $threshold > 0 && $gameRecord->win >= $threshold) {
                                Client::send('high-score-broadcast', [
                                    'record_id' => $gameRecord->id,
                                    'player_id' => $gameRecord->player_id,
                                    'department_id' => $gameRecord->department_id,
                                    'win' => $gameRecord->win,
                                ]);
                            }
                        }
                    } catch (\Throwable $e) {
                        $this->log->error('高分广播队列发送失败', [
                            'record_id' => $gameRecord->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $this->log->info("创建游戏记录", [
                    'order_no' => $orderNo,
                    'record_id' => $gameRecord->id,
                ]);

                // ✅ 如果是已结算状态，触发彩金检查
                if ($settlementStatus == PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
                    $this->triggerLotteryCheck($gameRecord);
                }

                // 标记为已同步
                GameRecordCacheService::markAsSynced($record['redis_key'], $gameRecord->id);
            }

            // 提交事务
            Db::commit();

        } catch (\Throwable $e) {
            Db::rollBack();
            throw $e;
        }
    }

    /**
     * 触发彩金检查
     * 在结算成功后，发送到彩金队列进行抽奖检查
     *
     * @param PlayGameRecord $record
     */
    private function triggerLotteryCheck(PlayGameRecord $record): void
    {
        try {
            // 过滤条件检查
            if (!$this->shouldTriggerLottery($record)) {
                return;
            }

            // 发送到彩金队列
            Client::send('game-lottery', [
                'player_id' => $record->player_id,
                'bet' => $record->bet,
                'play_game_record_id' => $record->id
            ]);

            $this->log->info('🎰 彩金队列已触发', [
                'order_no' => $record->order_no,
                'player_id' => $record->player_id,
                'bet' => $record->bet,
                'record_id' => $record->id
            ]);

        } catch (\Throwable $e) {
            // 彩金触发失败不应阻塞主流程，只记录警告
            $this->log->warning('⚠️ 彩金队列触发失败', [
                'order_no' => $record->order_no,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * 检查是否应该触发彩金
     *
     * @param PlayGameRecord $record
     * @return bool
     */
    private function shouldTriggerLottery(PlayGameRecord $record): bool
    {
        // 1. 下注金额必须大于0（过滤免费游戏）
        if ($record->bet <= 0) {
            return false;
        }

        // 2. 必须是已结算状态
        if ($record->settlement_status != PlayGameRecord::SETTLEMENT_STATUS_SETTLED) {
            return false;
        }

        // 3. 过滤真人视讯和体育平台（只保留电子游戏平台参与彩金）
        $platform = GamePlatform::query()->find($record->platform_id);
        if ($platform && in_array($platform->code, $this->getExcludedPlatformCodes())) {
            $this->log->debug('真人/体育平台拦截彩金触发', [
                'record_id' => $record->id,
                'platform_code' => $platform->code,
                'order_no' => $record->order_no,
            ]);
            return false;
        }

        // 4. 过滤BTG鱼机游戏
        $originalData = json_decode($record->original_data, true);
        if (is_array($originalData)) {
            // 处理关联数组和索引数组两种情况
            $gameType = null;

            // 索引数组：[{...}, {...}]
            if (isset($originalData[0]) && is_array($originalData[0])) {
                $gameType = $originalData[0]['game_type'] ?? null;
            } // 关联数组：{game_type: "fish", ...}
            elseif (isset($originalData['game_type'])) {
                $gameType = $originalData['game_type'];
            }

            if ($gameType === 'fish') {
                return false; // BTG鱼机游戏不参与彩金
            }
        }

        return true;
    }

    /**
     * ❌ 已废弃：批量推送余额变化到客户端
     *
     * 原因：现在通过 Redis Pub/Sub 实时推送
     * 位置：RedisLuaScripts::atomicBet/Settle/Cancel 自动触发 publishBalanceChange()
     * 延迟：< 50ms（相比定时推送降低 90%）
     *
     * ⚠️ 保留此方法仅用于兜底或紧急回退，正常情况下不应调用
     *
     * @param array $records Redis 缓存记录数组
     * @param string $reason 推送原因（bet | settle | cancel）
     * @deprecated 已废弃，使用 Redis Pub/Sub 实时推送
     */
    private function batchPushBalanceChanges(array $records, string $reason): void
    {
        $pushCount = 0;
        $skipCount = 0;

        foreach ($records as $record) {
            try {
                $playerId = $record['player_id'] ?? null;
                $platform = $record['platform'] ?? '';

                // ✅ 统一使用 balance_before 和 balance_after 字段
                $oldBalance = $record['balance_before'] ?? '';
                $newBalance = $record['balance_after'] ?? '';

                // 检查是否有余额信息
                if (!$playerId || $oldBalance === '' || $newBalance === '') {
                    $skipCount++;
                    continue;
                }

                // 调用推送服务
                \app\service\BalancePushService::pushBalanceChange(
                    (int)$playerId,
                    (float)$oldBalance,
                    (float)$newBalance,
                    $reason,
                    [
                        'platform' => $platform,
                        'order_no' => $record['order_no'] ?? '',
                    ]
                );

                $pushCount++;

            } catch (\Throwable $e) {
                // 推送失败不影响同步，仅记录日志
                $this->log->warning('余额推送失败', [
                    'order_no' => $record['order_no'] ?? 'unknown',
                    'reason' => $reason,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($pushCount > 0) {
            $this->log->info('批量推送余额变化', [
                'reason' => $reason,
                'pushed' => $pushCount,
                'skipped' => $skipCount,
            ]);
        }
    }

}
