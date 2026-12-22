#!/usr/bin/env php
<?php
/**
 * ATG/ATG2/ATG3 比订单手动结算脚本
 *
 * 用法：
 *   php scripts/atg_manual_settle.php <order_no> <win_amount> [platform]
 *
 * 参数：
 *   order_no   - 订单号 (betId，ATG 传过来的 betId)
 *   win_amount - 派彩金额（元），0 表示全输，正数表示赢
 *   platform   - 平台代码（默认 ATG，可选 ATG2 / ATG3）
 *
 * 示例：
 *   php scripts/atg_manual_settle.php ATG123456 0          # 结算为输
 *   php scripts/atg_manual_settle.php ATG123456 100.50     # 结算，派彩 100.50 元
 *   php scripts/atg_manual_settle.php ATG123456 50.00 ATG2 # ATG2 平台
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require ROOT . '/vendor/autoload.php';

// 加载 .env
if (class_exists(\Dotenv\Dotenv::class) && file_exists(ROOT . '/.env')) {
    \Dotenv\Dotenv::createImmutable(ROOT)->safeLoad();
}

// ─── 颜色 ─────────────────────────────────────────────────────────────────────
const RED    = "\033[0;31m";
const YELLOW = "\033[1;33m";
const GREEN  = "\033[0;32m";
const CYAN   = "\033[0;36m";
const BOLD   = "\033[1m";
const NC     = "\033[0m";

function red(string $s): string    { return RED . $s . NC; }
function yellow(string $s): string { return YELLOW . $s . NC; }
function green(string $s): string  { return GREEN . $s . NC; }
function cyan(string $s): string   { return CYAN . $s . NC; }
function bold(string $s): string   { return BOLD . $s . NC; }

// ─── 参数 ─────────────────────────────────────────────────────────────────────
$orderNo   = trim($argv[1] ?? '');
$winAmount = $argv[2] ?? null;
$platform  = strtoupper(trim($argv[3] ?? 'ATG'));

if ($orderNo === '' || $winAmount === null) {
    echo red("用法: php scripts/atg_manual_settle.php <order_no> <win_amount> [platform]\n");
    echo "  order_no   - 订单号 (betId)\n";
    echo "  win_amount - 派彩金额（元），0=输，正数=赢\n";
    echo "  platform   - 平台代码（默认 ATG，可选 ATG2/ATG3）\n";
    exit(1);
}

if (!in_array($platform, ['ATG', 'ATG2', 'ATG3'], true)) {
    echo red("不支持的平台: {$platform}，仅支持 ATG / ATG2 / ATG3\n");
    exit(1);
}

if (!is_numeric($winAmount) || (float)$winAmount < 0) {
    echo red("win_amount 必须是大于等于 0 的数字\n");
    exit(1);
}

$winAmountFloat = (float)$winAmount;
$winAmountCents = (int)round($winAmountFloat * 100); // 转为"分"

// ─── 数据库连接 ───────────────────────────────────────────────────────────────
$dbHost = $_ENV['DB_HOST']     ?? '127.0.0.1';
$dbPort = $_ENV['DB_PORT']     ?? 3306;
$dbName = $_ENV['DB_DATABASE'] ?? 'forge';
$dbUser = $_ENV['DB_USERNAME'] ?? 'forge';
$dbPass = $_ENV['DB_PASSWORD'] ?? '';

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser, $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]
    );
} catch (PDOException $e) {
    echo red("数据库连接失败: " . $e->getMessage() . "\n");
    exit(1);
}

// ─── Redis 连接 ───────────────────────────────────────────────────────────────
// 读取 config/redis.php
$redisConfig = null;
$redisConfigFile = ROOT . '/config/redis.php';
if (file_exists($redisConfigFile)) {
    $allRedis = include $redisConfigFile;
    $redisConfig = $allRedis['work'] ?? $allRedis['default'] ?? null;
}

$redisHost     = $_ENV['REDIS_HOST']     ?? $redisConfig['host']     ?? '127.0.0.1';
$redisPort     = (int)($_ENV['REDIS_PORT'] ?? $redisConfig['port']   ?? 6379);
$redisPassword = $_ENV['REDIS_PASSWORD'] ?? $redisConfig['password'] ?? null;
$redisDb       = (int)($_ENV['REDIS_DB'] ?? $redisConfig['database'] ?? 0);

$redis = new Redis();
try {
    if (!$redis->connect($redisHost, $redisPort, 5.0)) {
        throw new RuntimeException("无法连接 Redis: {$redisHost}:{$redisPort}");
    }
    if ($redisPassword) {
        $redis->auth($redisPassword);
    }
    if ($redisDb > 0) {
        $redis->select($redisDb);
    }
} catch (Throwable $e) {
    echo red("Redis 连接失败: " . $e->getMessage() . "\n");
    exit(1);
}

// ─── 查询数据库订单 ───────────────────────────────────────────────────────────
$stmt = $pdo->prepare("
    SELECT
        pgr.id,
        pgr.order_no,
        pgr.player_id,
        pgr.platform_id,
        pgr.game_code,
        pgr.bet,
        pgr.win,
        pgr.diff,
        pgr.balance_before,
        pgr.balance_after,
        pgr.settlement_status,
        pgr.created_at,
        pgr.action_at,
        p.account,
        gp.code AS platform_code
    FROM play_game_record pgr
    LEFT JOIN player p ON p.id = pgr.player_id
    LEFT JOIN game_platform gp ON gp.id = pgr.platform_id
    WHERE pgr.order_no = ?
    LIMIT 1
");
$stmt->execute([$orderNo]);
$dbRecord = $stmt->fetch(PDO::FETCH_OBJ);

// ─── 查询 Redis bet 记录 ──────────────────────────────────────────────────────
$betKey    = "game:record:bet:{$platform}:{$orderNo}";
$redisBet  = $redis->hGetAll($betKey);
$betInRedis = !empty($redisBet);

// ─── 展示当前状态 ─────────────────────────────────────────────────────────────
echo "\n" . bold("═══════════════════════════════════════════════════════") . "\n";
echo bold("   ATG 比订单手动结算工具") . "\n";
echo bold("═══════════════════════════════════════════════════════") . "\n\n";

echo cyan("平台：") . $platform . "\n";
echo cyan("单号：") . $orderNo . "\n";

echo "\n" . bold("── 数据库记录 ──────────────────────────────────────────") . "\n";
if (!$dbRecord) {
    echo yellow("  ⚠ 数据库中未找到该订单\n");
} else {
    $statusMap = [0 => red('未结算'), 1 => green('已结算'), 2 => yellow('已取消')];
    echo "  ID           : {$dbRecord->id}\n";
    echo "  玩家         : [{$dbRecord->player_id}] {$dbRecord->account}\n";
    echo "  游戏平台     : {$dbRecord->platform_code}\n";
    echo "  游戏代码     : {$dbRecord->game_code}\n";
    echo "  下注（元）   : " . bold(number_format((float)$dbRecord->bet, 2)) . "\n";
    echo "  派彩（元）   : {$dbRecord->win}\n";
    echo "  输赢（元）   : {$dbRecord->diff}\n";
    echo "  余额前（元） : {$dbRecord->balance_before}\n";
    echo "  余额后（元） : {$dbRecord->balance_after}\n";
    echo "  结算状态     : " . ($statusMap[$dbRecord->settlement_status] ?? $dbRecord->settlement_status) . "\n";
    echo "  下注时间     : {$dbRecord->created_at}\n";
    echo "  结算时间     : " . ($dbRecord->action_at ?: '-') . "\n";
}

echo "\n" . bold("── Redis 记录 ──────────────────────────────────────────") . "\n";
if (!$betInRedis) {
    echo yellow("  ⚠ Redis 中无 bet 记录（可能已过期，3小时 TTL）\n");
    echo "    Key: {$betKey}\n";
} else {
    $rSettleStatus = $redisBet['settlement_status'] ?? '0';
    $rSettleLabel  = $rSettleStatus == '1' ? green('已结算') : red('未结算');
    $rBetCents     = (int)($redisBet['amount'] ?? 0);
    $rWinCents     = (int)($redisBet['win'] ?? 0);
    echo "  玩家ID       : " . ($redisBet['player_id'] ?? '-') . "\n";
    echo "  下注（分）   : {$rBetCents} → " . bold(number_format($rBetCents / 100, 2)) . " 元\n";
    echo "  派彩（分）   : {$rWinCents} → " . number_format($rWinCents / 100, 2) . " 元\n";
    echo "  结算状态     : {$rSettleLabel}\n";
    echo "  Redis Key TTL: " . $redis->ttl($betKey) . " 秒\n";
}

// ─── 检查 Redis 余额 ──────────────────────────────────────────────────────────
$playerId    = $dbRecord ? (int)$dbRecord->player_id : (int)($redisBet['player_id'] ?? 0);
$platformId  = $dbRecord ? (int)$dbRecord->platform_id : (int)($redisBet['platform_id'] ?? 0);
$betAmountDb = $dbRecord ? (float)$dbRecord->bet : 0.0;

$balanceKey  = "wallet:balance:{$playerId}";
$balanceCents = (int)($redis->get($balanceKey) ?? 0);

echo "\n" . bold("── 玩家余额 ────────────────────────────────────────────") . "\n";
echo "  玩家ID       : {$playerId}\n";
echo "  当前余额     : " . bold(number_format($balanceCents / 100, 2)) . " 元（Redis，{$balanceCents} 分）\n";

// ─── 安全检查 ─────────────────────────────────────────────────────────────────
echo "\n" . bold("── 结算操作 ────────────────────────────────────────────") . "\n";

if (!$dbRecord && !$betInRedis) {
    echo red("❌ 数据库和 Redis 中均未找到该订单，无法结算\n\n");
    exit(1);
}

// 已结算检查
if ($dbRecord && $dbRecord->settlement_status == 1) {
    echo yellow("⚠ 该订单数据库已是【已结算】状态\n");
    if (!$betInRedis || ($redisBet['settlement_status'] ?? '0') == '1') {
        echo red("❌ 订单已完整结算，无需重复操作\n\n");
        exit(0);
    }
    echo yellow("  但 Redis 状态可能不一致，仍可继续\n");
}

$betAmountCents = $betInRedis
    ? (int)($redisBet['amount'] ?? 0)
    : (int)round($betAmountDb * 100);

$diffCents = $winAmountCents - $betAmountCents;

echo "  派彩金额     : " . bold(number_format($winAmountFloat, 2)) . " 元（{$winAmountCents} 分）\n";
echo "  下注金额     : " . bold(number_format($betAmountCents / 100, 2)) . " 元（{$betAmountCents} 分）\n";
echo "  输赢（diff） : " . bold(number_format($diffCents / 100, 2)) . " 元（{$diffCents} 分）\n";
echo "  余额变化     : {$balanceCents} 分 → " . ($balanceCents + $winAmountCents) . " 分（+" . $winAmountCents . " 分）\n";
echo "  方式         : " . ($betInRedis ? cyan('Lua 原子结算（Redis bet 记录存在）') : yellow('直接更新（Redis bet 记录已过期）')) . "\n";

echo "\n";

// ─── 确认 ─────────────────────────────────────────────────────────────────────
echo bold("请确认以上信息后输入 yes 继续，或其他键取消：") . " ";
$confirm = strtolower(trim(fgets(STDIN)));
if ($confirm !== 'yes') {
    echo "\n" . yellow("已取消操作\n\n");
    exit(0);
}

echo "\n";

// ─── 执行结算 ─────────────────────────────────────────────────────────────────
$now       = time();
$nowStr    = date('Y-m-d H:i:s', $now);
$actionData = json_encode([
    'manual_settle' => true,
    'operator'      => 'admin_script',
    'platform'      => $platform,
    'order_no'      => $orderNo,
    'win_amount'    => $winAmountFloat,
    'settled_at'    => $nowStr,
], JSON_UNESCAPED_UNICODE);

if ($betInRedis) {
    // ═══════════════════════════════════════════════════════════════════════
    // 路径 A：Redis bet 记录存在，使用 Lua atomicSettle
    // ═══════════════════════════════════════════════════════════════════════
    $redisSettleStatus = (int)($redisBet['settlement_status'] ?? 0);
    $allowDuplicate    = ($redisSettleStatus == 1) ? '1' : '0';

    $luaScript = <<<'LUA'
-- 1. 幂等性检查（先检查记录，再检查锁）
local allowDuplicateSettle = ARGV[13] == '1'
local betExists = redis.call('EXISTS', KEYS[2])
if betExists == 1 then
    local settlementStatus = tonumber(redis.call('HGET', KEYS[2], 'settlement_status') or 0)
    if settlementStatus == 1 and not allowDuplicateSettle then
        local currentBalance = tonumber(redis.call('GET', KEYS[1])) or 0
        return cjson.encode({ok = 0, error = 'duplicate_settle', balance = currentBalance})
    end
end

local settleRecordExists = redis.call('EXISTS', KEYS[6])
if settleRecordExists == 1 then
    local currentBalance = tonumber(redis.call('GET', KEYS[1])) or 0
    return cjson.encode({ok = 0, error = 'duplicate_settle', balance = currentBalance})
end

local lockExists = redis.call('EXISTS', KEYS[5])
if lockExists == 1 and not allowDuplicateSettle then
    local currentBalance = tonumber(redis.call('GET', KEYS[1])) or 0
    return cjson.encode({ok = 0, error = 'duplicate_settle', balance = currentBalance})
end

-- 2. 获取当前余额（整数：分）
local currentBalance = tonumber(redis.call('GET', KEYS[1])) or 0
local winAmount = tonumber(ARGV[1]) or 0
local diffAmount = tonumber(ARGV[2]) or 0

-- 3. 计算余额变化
local balanceChange = winAmount
if allowDuplicateSettle and betExists == 1 then
    local originalWin = tonumber(redis.call('HGET', KEYS[2], 'win') or 0)
    balanceChange = winAmount - originalWin
    local originalBet = tonumber(redis.call('HGET', KEYS[2], 'amount') or 0)
    diffAmount = winAmount - originalBet
elseif betExists == 1 then
    local originalBet = tonumber(redis.call('HGET', KEYS[2], 'amount') or 0)
    diffAmount = winAmount - originalBet
end

-- 4. 更新余额
local newBalance = currentBalance + balanceChange
redis.call('SET', KEYS[1], tostring(math.floor(newBalance)))

-- 5. 设置幂等性锁
redis.call('SETEX', KEYS[5], 300, 1)

-- 6. 更新 bet 记录
if betExists == 1 then
    redis.call('HMSET', KEYS[2],
        'win', ARGV[1],
        'diff', diffAmount,
        'settlement_status', 1,
        'transaction_type', ARGV[3],
        'settle_time', ARGV[4],
        'platform_action_at', ARGV[9],
        'status', 'pending'
    )
else
    local finalOrderNo = ARGV[11] .. '_settle'
    redis.call('HMSET', KEYS[6],
        'platform', ARGV[10],
        'order_no', finalOrderNo,
        'player_id', ARGV[7],
        'platform_id', ARGV[8],
        'amount', 0,
        'win', ARGV[1],
        'diff', ARGV[2],
        'game_code', ARGV[12],
        'settlement_status', 1,
        'transaction_type', ARGV[3],
        'settle_time', ARGV[4],
        'status', 'pending',
        'created_at', ARGV[9],
        'balance_before', tostring(currentBalance),
        'balance_after', tostring(newBalance)
    )
    redis.call('EXPIRE', KEYS[6], ARGV[5])
end

-- 7. 统计计数
redis.call('INCR', KEYS[4])

return cjson.encode({ok = 1, balance = newBalance, old_balance = currentBalance, balance_change = balanceChange, recalculated_diff = diffAmount})
LUA;

    $keys = [
        "wallet:balance:{$playerId}",                       // KEYS[1]
        "game:record:bet:{$platform}:{$orderNo}",           // KEYS[2]
        "game:sync:queue",                                  // KEYS[3]
        "game:stats:{$platform}:settle:count",              // KEYS[4]
        "order:settle:lock:{$orderNo}",                     // KEYS[5]
        "game:record:settle:{$platform}:{$orderNo}",        // KEYS[6]
    ];
    $argv = [
        $winAmountCents,    // ARGV[1]  派彩（分）
        $diffCents,         // ARGV[2]  diff（分）
        'settle',           // ARGV[3]  结算类型
        $now,               // ARGV[4]  时间戳
        3600,               // ARGV[5]  settle 记录 TTL
        0,                  // ARGV[6]  已废弃
        $playerId,          // ARGV[7]
        $platformId,        // ARGV[8]
        $nowStr,            // ARGV[9]
        $platform,          // ARGV[10]
        $orderNo,           // ARGV[11]
        ($dbRecord ? $dbRecord->game_code : null) ?? ($redisBet['game_code'] ?? ''), // ARGV[12]
        $allowDuplicate,    // ARGV[13] 允许重复结算
    ];

    $result = $redis->eval($luaScript, array_merge($keys, $argv), count($keys));

    if ($result === false || $result === null) {
        echo red("❌ Lua 脚本执行失败: " . $redis->getLastError() . "\n\n");
        exit(1);
    }

    $decoded = json_decode($result, true);
    if (!$decoded) {
        echo red("❌ Lua 返回值解析失败: {$result}\n\n");
        exit(1);
    }

    if ($decoded['ok'] !== 1) {
        echo red("❌ 结算失败: " . ($decoded['error'] ?? '未知错误') . "\n");
        $curBal = round($decoded['balance'] / 100, 2);
        echo "  当前余额: {$curBal} 元\n\n";
        exit(1);
    }

    // 追加 settle_type 和 action_data 到 Redis bet 记录
    $redis->hMSet("game:record:bet:{$platform}:{$orderNo}", [
        'settle_type' => 'settle',
        'action_data' => $actionData,
    ]);

    // 加入同步队列
    $redis->zAdd('game:sync:queue', $now, "game:record:bet:{$platform}:{$orderNo}");

    $newBalance  = round($decoded['balance'] / 100, 2);
    $oldBalance  = round($decoded['old_balance'] / 100, 2);

    echo green("✅ Lua 原子结算成功（Redis 已更新，SyncWorker 将同步到数据库）\n");
    echo "   余额：{$oldBalance} 元 → {$newBalance} 元\n";
    echo "   diff：" . number_format($diffCents / 100, 2) . " 元\n";
    echo "   已加入同步队列，SyncWorker 将自动同步 DB 并投递打码量 + 积分队列\n";

} else {
    // ═══════════════════════════════════════════════════════════════════════
    // 路径 B：Redis bet 记录已过期，直接更新余额 + 直接更新数据库
    // ═══════════════════════════════════════════════════════════════════════
    echo yellow("⚠ Redis bet 记录已过期，采用直接更新模式\n\n");

    if (!$dbRecord) {
        echo red("❌ 数据库中也无此订单，无法结算\n\n");
        exit(1);
    }

    if ($dbRecord->settlement_status == 1) {
        echo yellow("⚠ 数据库已是已结算状态，跳过\n\n");
        exit(0);
    }

    // 1. 分布式锁（防止并发双重结算）
    $lockKey = "order:settle:lock:{$orderNo}";
    $locked  = $redis->set($lockKey, 1, ['NX', 'EX' => 30]);
    if (!$locked) {
        echo red("❌ 订单正在被其他进程处理，请稍后重试\n\n");
        exit(1);
    }

    $newBalanceCents = $balanceCents;
    $settled         = false;

    try {
        // 2. 更新 Redis 余额（派彩加入余额）
        if ($winAmountCents > 0) {
            $newBalanceCents = $redis->incrBy($balanceKey, $winAmountCents);
            echo "  Redis 余额更新：{$balanceCents} 分 → {$newBalanceCents} 分（+" . $winAmountCents . " 分）\n";
        } else {
            echo "  Redis 余额：无需变更（派彩为 0，玩家已输掉下注）\n";
        }

        // 3. 直接更新数据库（含 balance_after 快照）
        $newWin       = $winAmountFloat;
        $newDiff      = round($winAmountFloat - $betAmountDb, 2);
        $balanceAfter = round($newBalanceCents / 100, 2);

        $updateStmt = $pdo->prepare("
            UPDATE play_game_record
            SET
                settlement_status  = 1,
                win                = ?,
                diff               = ?,
                balance_after      = ?,
                action_at          = NOW(),
                platform_action_at = NOW(),
                updated_at         = NOW(),
                action_data        = ?
            WHERE order_no = ?
              AND settlement_status = 0
        ");
        $updateStmt->execute([$newWin, $newDiff, $balanceAfter, $actionData, $orderNo]);
        $rows = $updateStmt->rowCount();

        if ($rows === 0) {
            throw new RuntimeException("数据库更新 0 行（可能已被其他进程结算）");
        }

        $settled = true;

        echo green("✅ 数据库直接更新成功（{$rows} 条）\n");
        echo "   win           : {$newWin} 元\n";
        echo "   diff          : {$newDiff} 元\n";
        echo "   balance_after : {$balanceAfter} 元\n";
        echo "   余额（Redis）  : " . number_format($newBalanceCents / 100, 2) . " 元\n";

    } catch (Throwable $e) {
        // 任何异常（PDO/Redis/RuntimeException）都回滚余额
        if ($winAmountCents > 0) {
            $redis->decrBy($balanceKey, $winAmountCents);
            echo yellow("  已回滚 Redis 余额\n");
        }
        echo red("❌ 结算失败：" . $e->getMessage() . "\n\n");
        exit(1);
    } finally {
        // 无论成败都释放锁
        $redis->del($lockKey);
    }

    if (!$settled) {
        exit(1);
    }

    // 3. 投递打码量 + 积分队列（SyncWorker 不参与此路径，需要手动触发）
    if ($betAmountDb > 0) {
        $recordId   = (int)$dbRecord->id;
        $createdAt  = $dbRecord->created_at;
        $batchId    = sprintf('batch_%d_%s_%s', $playerId, date('Y-m-d', strtotime($createdAt)), substr(md5((string)$recordId), 0, 8));

        // 队列消息格式（workerman/redis-queue 协议）
        // Key: {redis-queue}-waiting{queue_name}，lPush 写入
        $makeQueueMsg = function (string $queue, array $data) use ($now): string {
            static $seq = 0;
            return json_encode([
                'id'       => $now . '.' . (++$seq),
                'time'     => $now,
                'delay'    => 0,
                'attempts' => 0,
                'queue'    => $queue,
                'data'     => $data,
            ], JSON_UNESCAPED_UNICODE);
        };

        $betStatsData = [
            'player_id'           => $playerId,
            'stat_type'           => 'game',
            'bet_amount'          => $betAmountDb,
            'platform_amounts'    => [$platformId => $betAmountDb],  // 供红包墙按厂商过滤打码量
            'source'              => 'atg_manual_settle',
            'created_at'          => $createdAt,
            'batch_count'         => 1,
            'batch_id'            => $batchId,
            'record_ids'          => [$recordId],
            'play_game_record_id' => $recordId,
        ];

        $pointsData = [
            'player_id'        => $playerId,
            'platform_amounts' => [$platformId => $betAmountDb],
            'source'           => 'betting',
            'created_at'       => $createdAt,
            'batch_id'         => $batchId,
            'record_ids'       => [$recordId],
        ];

        try {
            $redis->lPush('{redis-queue}-waitingbet-statistics', $makeQueueMsg('bet-statistics', $betStatsData));
            $redis->lPush('{redis-queue}-waitingplayer-points', $makeQueueMsg('player-points', $pointsData));
            echo green("✅ 打码量 + 积分队列已投递\n");
            echo "   bet_amount : {$betAmountDb} 元\n";
            echo "   batch_id   : {$batchId}\n";
        } catch (Throwable $e) {
            echo yellow("⚠ 队列投递失败（结算已完成，可手动补投）：" . $e->getMessage() . "\n");
        }
    } else {
        echo yellow("⚠ 下注金额为 0，跳过打码量 + 积分队列\n");
    }
}

// ─── 最终汇总 ─────────────────────────────────────────────────────────────────
echo "\n" . bold("═══════════════════════════════════════════════════════") . "\n";
echo green("✅ 手动结算完成\n");
echo "   平台  : {$platform}\n";
echo "   单号  : {$orderNo}\n";
echo "   派彩  : " . number_format($winAmountFloat, 2) . " 元\n";
echo "   时间  : {$nowStr}\n";
echo bold("═══════════════════════════════════════════════════════") . "\n\n";
