<?php
/**
 * 查询机台上分记录，排查管理员串通上分
 *
 * 核心逻辑：
 *   1. 从 ClickHouse 查出所有机台上分命令（action='open', log_direction='command'）
 *   2. 批量到 MySQL player_game_log 对比（按机台ID + 时间窗口），找出是否为管理员操作
 *   3. 重点标记：ClickHouse 中机台有玩家（gaming_uid>0）且 MySQL 中是管理员操作（user_id>0）
 *
 * 用法：
 *   php scripts/query_admin_open_score.php [选项]
 *
 * 选项：
 *   --date=YYYY-MM-DD      查询指定日期（默认今天）
 *   --from=YYYY-MM-DD      查询开始日期
 *   --to=YYYY-MM-DD        查询结束日期
 *   --machine-id=N         按机台ID过滤
 *   --operator-id=N        按管理员ID过滤（MySQL user_id）
 *   --player-id=N          按玩家ID过滤（ClickHouse gaming_uid）
 *   --danger-only          只显示危险记录（机台有玩家 + 管理员上分）
 *   --limit=N              ClickHouse 最多返回N条（默认500）
 *   --window=N             MySQL 匹配时间窗口秒数（默认180，即±3分钟）
 *   --raw                  输出原始JSON（每条一行）
 *
 * 环境变量：
 *   CH_HOST / CH_PORT / CH_DATABASE / CH_USER / CH_PASSWORD / CH_TABLE
 *   （MySQL 自动从 .env 读取）
 *
 * 示例：
 *   CH_DATABASE=machine_logs CH_USER=jintest CH_PASSWORD=xxx \
 *     php scripts/query_admin_open_score.php --from=2026-12-01 --danger-only
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

// 加载 .env
$envFile = $root . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $v = trim($v, "\"'");
        putenv("{$k}={$v}");
        $_ENV[$k] = $v;
    }
}

// 初始化 MySQL
$capsule = new \Illuminate\Database\Capsule\Manager;
$capsule->addConnection([
    'driver'    => 'mysql',
    'host'      => getenv('DB_READ_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1',
    'port'      => getenv('DB_PORT') ?: '3306',
    'database'  => getenv('DB_DATABASE') ?: 'forge',
    'username'  => getenv('DB_READ_USERNAME') ?: getenv('DB_USERNAME') ?: 'forge',
    'password'  => getenv('DB_READ_PASSWORD') ?: getenv('DB_PASSWORD') ?: '',
    'charset'   => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix'    => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

// ClickHouse 配置
$CH_HOST     = getenv('CH_HOST')     ?: '127.0.0.1';
$CH_PORT     = (int)(getenv('CH_PORT') ?: 8123);
$CH_DATABASE = getenv('CH_DATABASE') ?: 'default';
$CH_USER     = getenv('CH_USER')     ?: 'default';
$CH_PASSWORD = getenv('CH_PASSWORD') ?: '';
$CH_TABLE    = getenv('CH_TABLE')    ?: 'machine_ctrl';

// 颜色
$isTty = function_exists('posix_isatty') && posix_isatty(STDOUT);
define('C_RED',    $isTty ? "\033[0;31m" : '');
define('C_YELLOW', $isTty ? "\033[1;33m" : '');
define('C_GREEN',  $isTty ? "\033[0;32m" : '');
define('C_CYAN',   $isTty ? "\033[0;36m" : '');
define('C_BOLD',   $isTty ? "\033[1m"    : '');
define('C_NC',     $isTty ? "\033[0m"    : '');

// 解析参数
$opts = getopt('', [
    'date:', 'from:', 'to:',
    'machine-id:', 'operator-id:', 'player-id:',
    'all', 'limit:', 'window:', 'raw',
]);

$today      = date('Y-m-d');
$rawMode    = isset($opts['raw']);
$dangerOnly = !isset($opts['all']); // 默认只显示危险记录，--all 显示全部
$limit      = (int)($opts['limit'] ?? 500);
$window     = (int)($opts['window'] ?? 5); // ±秒数

if (isset($opts['date'])) {
    $dateFrom = $dateTo = $opts['date'];
} else {
    $dateFrom = $opts['from'] ?? $today;
    $dateTo   = $opts['to']   ?? $today;
}

$filterMachineId  = isset($opts['machine-id'])  ? (int)$opts['machine-id']  : null;
$filterOperatorId = isset($opts['operator-id']) ? (int)$opts['operator-id'] : null;
$filterPlayerId   = isset($opts['player-id'])   ? (int)$opts['player-id']   : null;

// ══════════════════════════════════════════════════
// Step 1: 从 ClickHouse 查所有上分命令
// ══════════════════════════════════════════════════
$machineFilter = $filterMachineId ? "AND machine_id = {$filterMachineId}" : '';
$playerFilter  = $filterPlayerId
    ? "AND visitParamExtractInt(machine_state, 'gaming_user_id') = {$filterPlayerId}"
    : '';

$sql = "SELECT
    datetime,
    machine_id,
    source_type,
    action_desc,
    visitParamExtractInt(machine_state, 'gaming_user_id') AS gaming_uid,
    visitParamExtractInt(machine_state, 'point')          AS point,
    visitParamExtractInt(machine_state, 'open_point')     AS open_point
FROM {$CH_DATABASE}.{$CH_TABLE}
WHERE action = 'open'
  AND log_direction = 'command'
  AND datetime >= '{$dateFrom} 00:00:00'
  AND datetime <= '{$dateTo} 23:59:59'
  {$machineFilter}
  {$playerFilter}
ORDER BY datetime DESC
LIMIT {$limit}
FORMAT JSONEachRow";

$ch = curl_init("http://{$CH_HOST}:{$CH_PORT}/");
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $sql,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_USERPWD        => "{$CH_USER}:{$CH_PASSWORD}",
    CURLOPT_HTTPHEADER     => ['Content-Type: text/plain; charset=utf-8'],
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($code !== 200) {
    fwrite(STDERR, C_RED . "ClickHouse 查询失败 (HTTP {$code}): {$body}" . C_NC . "\n");
    exit(1);
}

$chRows = [];
foreach (explode("\n", trim($body)) as $line) {
    $line = trim($line);
    if (!$line) continue;
    $r = json_decode($line, true);
    if ($r) $chRows[] = $r;
}

if (empty($chRows)) {
    echo C_YELLOW . "ClickHouse 中未找到记录（日期: {$dateFrom} ~ {$dateTo}）" . C_NC . "\n";
    exit(0);
}

// ══════════════════════════════════════════════════
// Step 2: 批量查 MySQL player_game_log 对比
// ══════════════════════════════════════════════════
// 收集所有涉及的机台ID和时间范围，批量拉取 MySQL 数据
$machineIds = array_unique(array_column($chRows, 'machine_id'));

// 批量查机台信息（编号、比值）
$machineMap = [];
$machineRows = \Illuminate\Database\Capsule\Manager::table('machine')
    ->whereIn('id', $machineIds)
    ->select(['id', 'code', 'odds_x', 'odds_y'])
    ->get()
    ->toArray();
foreach ($machineRows as $m) {
    $m = (array)$m;
    $machineMap[$m['id']] = $m;
}

// 批量查玩家UUID（gaming_uid 来自 ClickHouse，在 results 组合后才能拿到，这里先占位，后面懒查询）
$playerUuidMap = [];

// 确定 MySQL 查询的时间范围（比 CH 范围多一个 window）
$sqlFrom = date('Y-m-d H:i:s', strtotime("{$dateFrom} 00:00:00") - $window);
$sqlTo   = date('Y-m-d H:i:s', strtotime("{$dateTo} 23:59:59") + $window);

// MySQL 只按机台ID + 时间范围批量拉，不加 user_id 过滤
// 通过时间窗口关联后再判断 user_id 是谁
$mysqlLogs = \Illuminate\Database\Capsule\Manager::table('player_game_log')
    ->where('action', 1)  // ACTION_OPEN
    ->whereIn('machine_id', $machineIds)
    ->whereBetween('created_at', [$sqlFrom, $sqlTo])
    ->select(['id', 'machine_id', 'player_id', 'user_id', 'user_name',
              'open_point', 'game_amount', 'created_at', 'remark'])
    ->get()
    ->toArray();

// 按机台ID分组，便于快速匹配
$mysqlByMachine = [];
foreach ($mysqlLogs as $log) {
    $log = (array)$log;
    $mysqlByMachine[$log['machine_id']][] = $log;
}

// ══════════════════════════════════════════════════
// Step 3: 关联每条 ClickHouse 记录到 MySQL
// ══════════════════════════════════════════════════
function findMysqlMatch(array $chRow, array $mysqlByMachine, int $window): ?array
{
    $machineId = (int)$chRow['machine_id'];
    $chTs      = strtotime($chRow['datetime']);

    if (!isset($mysqlByMachine[$machineId])) return null;

    foreach ($mysqlByMachine[$machineId] as $log) {
        $mysqlTs = strtotime($log['created_at']);
        if (abs($mysqlTs - $chTs) <= $window) {
            return $log;
        }
    }
    return null;
}

// 组合结果
$results = [];
$dangerDedup = []; // 同一机台同一秒内只保留一条危险记录（"開分"+"開分開始"是同一次操作）
foreach ($chRows as $chRow) {
    $mysqlMatch = findMysqlMatch($chRow, $mysqlByMachine, $window);

    $gamingUid  = (int)$chRow['gaming_uid'];
    $isAdminCh  = $chRow['source_type'] === 'admin';
    $isAdminMy  = $mysqlMatch && (int)$mysqlMatch['user_id'] > 0;
    $hasPLayer  = $gamingUid > 0;
    // CH 有记录但 MySQL 无匹配 = 危险，同时满足以下条件：
    // 1. source_type = admin：必须是后台管理员操作
    // 2. gaming_uid > 0：机台上有玩家（否则只是空机台上分，不算串通）
    // 3. MySQL 无匹配：数据库没有对应记录
    $isDanger   = $mysqlMatch === null
        && $gamingUid > 0
        && $chRow['source_type'] === 'admin';

    // 同一机台同一秒的危险记录去重（"開分"和"開分開始"是同一次操作的两条日志）
    if ($isDanger) {
        $dedupKey = $chRow['machine_id'] . '_' . substr($chRow['datetime'], 0, 19);
        if (isset($dangerDedup[$dedupKey])) continue;
        $dangerDedup[$dedupKey] = true;
    }

    $results[] = [
        'ch'          => $chRow,
        'mysql'       => $mysqlMatch,
        'gaming_uid'  => $gamingUid,
        'is_admin_ch' => $isAdminCh,
        'is_admin_my' => $isAdminMy,
        'is_admin'    => $isAdminCh || $isAdminMy,
        'has_player'  => $hasPLayer,
        'is_danger'   => $isDanger,
    ];
}

// ══════════════════════════════════════════════════
// Step 3.5: 对危险记录，查前后心跳确定实际上分量
// ══════════════════════════════════════════════════
$dangerResults = array_filter($results, fn($r) => $r['is_danger']);
if (!empty($dangerResults)) {
    // 收集危险记录涉及的机台ID和时间范围
    $hbMachineIds = [];
    $hbMinTs = PHP_INT_MAX;
    $hbMaxTs = 0;
    foreach ($dangerResults as $r) {
        $hbMachineIds[] = (int)$r['ch']['machine_id'];
        $ts = strtotime($r['ch']['datetime']);
        $hbMinTs = min($hbMinTs, $ts);
        $hbMaxTs = max($hbMaxTs, $ts);
    }
    $hbMachineIds = array_unique($hbMachineIds);
    $hbFrom = date('Y-m-d H:i:s', $hbMinTs - 120); // 前2分钟
    $hbTo   = date('Y-m-d H:i:s', $hbMaxTs + 120); // 后2分钟
    $hbIdList = implode(',', $hbMachineIds);

    $hbSql = "SELECT
        datetime,
        machine_id,
        visitParamExtractInt(machine_state, 'point') AS point
    FROM {$CH_DATABASE}.{$CH_TABLE}
    WHERE action = 'heartbeat'
      AND machine_id IN ({$hbIdList})
      AND datetime >= '{$hbFrom}'
      AND datetime <= '{$hbTo}'
    ORDER BY machine_id ASC, datetime ASC
    LIMIT 50000
    FORMAT JSONEachRow";

    $hbCh = curl_init("http://{$CH_HOST}:{$CH_PORT}/");
    curl_setopt_array($hbCh, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $hbSql,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERPWD        => "{$CH_USER}:{$CH_PASSWORD}",
        CURLOPT_HTTPHEADER     => ['Content-Type: text/plain; charset=utf-8'],
    ]);
    $hbBody = curl_exec($hbCh);
    $hbCode = curl_getinfo($hbCh, CURLINFO_HTTP_CODE);
    curl_close($hbCh);

    // 按机台分组心跳（已按 datetime ASC 排序）
    $hbByMachine = [];
    if ($hbCode === 200) {
        foreach (explode("\n", trim($hbBody)) as $line) {
            $line = trim($line);
            if (!$line) continue;
            $hb = json_decode($line, true);
            if ($hb) $hbByMachine[$hb['machine_id']][] = $hb;
        }
    }

    // 对每条危险记录，找命令时间前后最近的心跳
    foreach ($results as &$r) {
        if (!$r['is_danger']) continue;
        $machineId = (int)$r['ch']['machine_id'];
        $cmdTs     = strtotime($r['ch']['datetime']);
        if (!isset($hbByMachine[$machineId])) continue;

        $pointBefore = null;
        $pointAfter  = null;
        foreach ($hbByMachine[$machineId] as $hb) {
            $hbTs = strtotime($hb['datetime']);
            if ($hbTs <= $cmdTs) {
                $pointBefore = (int)$hb['point']; // 滚动更新，取最近的前心跳
            } elseif ($pointAfter === null && $hbTs > $cmdTs) {
                $pointAfter = (int)$hb['point'];  // 第一个后心跳
            }
        }

        if ($pointBefore !== null && $pointAfter !== null) {
            $r['point_before']  = $pointBefore;
            $r['point_after']   = $pointAfter;
            $r['actual_open']   = max(0, $pointAfter - $pointBefore);
        }
    }
    unset($r);
}

// 批量查玩家 UUID
$allGamingUids = array_unique(array_filter(array_column($results, 'gaming_uid')));
if (!empty($allGamingUids)) {
    $playerRows = \Illuminate\Database\Capsule\Manager::table('player')
        ->whereIn('id', $allGamingUids)
        ->select(['id', 'uuid', 'name'])
        ->get()
        ->toArray();
    foreach ($playerRows as $p) {
        $p = (array)$p;
        $playerUuidMap[$p['id']] = $p;
    }
}

// 过滤（内存中过滤，不影响 MySQL 查询）
if ($dangerOnly) {
    $results = array_values(array_filter($results, fn($r) => $r['is_danger']));
}
if ($filterOperatorId !== null) {
    $results = array_values(array_filter(
        $results,
        fn($r) => $r['mysql'] && (int)$r['mysql']['user_id'] === $filterOperatorId
    ));
}

// ══════════════════════════════════════════════════
// 输出
// ══════════════════════════════════════════════════
if ($rawMode) {
    foreach ($results as $r) {
        echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    exit(0);
}

$dangerCount  = count(array_filter($results, fn($r) => $r['is_danger']));
$adminCount   = count(array_filter($results, fn($r) => $r['is_admin']));
$adminChOnly  = count(array_filter($results, fn($r) => $r['is_admin_ch'] && !$r['is_admin_my'])); // CH有但MySQL无

echo C_CYAN . "══════════════════════════════════════════════════════════" . C_NC . "\n";
echo C_BOLD  . "  机台上分记录 × 管理员串通排查" . C_NC . "\n";
echo C_CYAN  . "  日期: {$dateFrom}" . ($dateFrom !== $dateTo ? " ~ {$dateTo}" : '') . C_NC . "\n";
if ($filterMachineId !== null)  echo C_CYAN . "  机台ID过滤: #{$filterMachineId}" . C_NC . "\n";
if ($filterOperatorId !== null) echo C_CYAN . "  管理员ID过滤: #{$filterOperatorId}" . C_NC . "\n";
if ($filterPlayerId !== null)   echo C_CYAN . "  玩家ID过滤: #{$filterPlayerId}" . C_NC . "\n";
echo C_CYAN  . "  ClickHouse 返回: " . count($chRows) . " 条上分命令（limit {$limit}）" . C_NC . "\n";
echo C_CYAN  . "  管理员操作: " . C_BOLD . $adminCount . " 条" . C_NC
    . ($adminChOnly > 0 ? C_YELLOW . "（其中 {$adminChOnly} 条 CH 有记录但无 MySQL 匹配）" . C_NC : '') . "\n";
echo ($dangerCount > 0 ? C_RED : C_GREEN)
    . "  ⚠ 危险（CH有上分记录但MySQL无匹配）: " . C_BOLD . $dangerCount . " 条" . C_NC . "\n";
echo C_CYAN  . "══════════════════════════════════════════════════════════" . C_NC . "\n\n";

if (empty($results)) {
    echo C_YELLOW . "  无记录" . C_NC . "\n\n";
    exit(0);
}

foreach ($results as $i => $r) {
    $ch    = $r['ch'];
    $mysql = $r['mysql'];
    $idx   = $i + 1;

    // 状态标签：只要 MySQL 无匹配就是危险
    if ($r['is_danger']) {
        $tag = C_RED . C_BOLD . '[!危险-无日志]' . C_NC;
    } elseif ($r['is_admin_my']) {
        $tag = C_YELLOW . '[管理员]' . C_NC;
    } elseif ($r['has_player']) {
        $tag = C_CYAN . '[有玩家]' . C_NC;
    } else {
        $tag = '[普通]';
    }

    $machInfo = $machineMap[$ch['machine_id']] ?? null;
    $machCode = $machInfo ? $machInfo['code'] : '?';
    $oddsX    = (float)($machInfo['odds_x'] ?? 1);
    $oddsY    = (float)($machInfo['odds_y'] ?? 1);

    echo C_BOLD . "  [{$idx}] " . C_NC . $tag . ' ' . C_CYAN . $ch['datetime'] . C_NC . "\n";
    echo "       机台     : " . C_BOLD . "#{$ch['machine_id']}" . C_NC
        . "  编号=" . C_BOLD . $machCode . C_NC . "\n";

    // 玩家ID（来自 ClickHouse machine_state.gaming_user_id）
    if ($r['gaming_uid'] > 0) {
        echo "       玩家ID   : " . C_BOLD . C_YELLOW . "#{$r['gaming_uid']}" . C_NC . "（机台当前玩家）\n";
    } else {
        echo "       玩家ID   : 无（机台无玩家）\n";
    }

    // 上分量取值优先级：
    //   1. MySQL open_point（有匹配时最权威）
    //   2. 心跳前后差值（after.point - before.point）
    //   3. action_desc 解析 開分量=N
    //   4. CH machine_state.open_point
    if ($mysql) {
        $actualOpen = (float)($mysql['open_point'] ?? 0);
        $openLabel  = C_GREEN . "{$actualOpen} 分（MySQL）" . C_NC;
    } elseif (isset($r['actual_open'])) {
        $actualOpen  = $r['actual_open'];
        $pointBefore = $r['point_before'];
        $pointAfter  = $r['point_after'];
        $openLabel   = C_GREEN . "{$actualOpen} 分（心跳差值）" . C_NC
            . "  上分前: {$pointBefore} 分  上分后: {$pointAfter} 分";
    } else {
        $actualOpen  = null;
        if (preg_match('/開分量=(\d+)/', $ch['action_desc'], $m)) $actualOpen = (int)$m[1];
        if ($actualOpen === null && isset($ch['open_point']) && (int)$ch['open_point'] > 0) {
            $actualOpen = (int)$ch['open_point'];
        }
        $openLabel = $actualOpen !== null
            ? C_GREEN . "{$actualOpen} 分" . C_NC
            : C_YELLOW . "未知（{$ch['action_desc']}）" . C_NC;
    }
    // 换算金额
    $amountLabel = '';
    if ($actualOpen !== null && $oddsY > 0) {
        // 对齐 machineOpenAnyFree: money = openScore / odds_y × odds_x
        $amount      = round($actualOpen / $oddsY * $oddsX, 2);
        $amountLabel = "  = " . C_BOLD . C_RED . "{$amount} 元" . C_NC
            . "（比值 {$oddsX}:{$oddsY}）";
    }
    echo "       上分量   : " . C_BOLD . $openLabel . $amountLabel . "\n";

    // 来源（CH）
    $srcLabel = $r['is_admin_ch']
        ? C_RED . 'admin（后台管理员）' . C_NC
        : $ch['source_type'];
    echo "       CH来源   : {$srcLabel}\n";

    // MySQL 匹配
    if ($mysql) {
        if ((int)$mysql['user_id'] > 0) {
            $adminLabel = C_RED . C_BOLD . "管理员 #{$mysql['user_id']} {$mysql['user_name']}" . C_NC;
        } else {
            $adminLabel = '玩家自主上分（user_id=0）';
        }
        echo "       MySQL    : player_id=#{$mysql['player_id']}  {$adminLabel}"
            . "  open_point={$mysql['open_point']}  时间={$mysql['created_at']}\n";
        if ($mysql['remark']) {
            echo "       备注      : {$mysql['remark']}\n";
        }
    } else {
        $hint = $r['is_admin_ch']
            ? C_RED . "CH已确认为管理员操作，但 ±{$window}s 内无 player_game_log 记录" . C_NC
            : C_YELLOW . "±{$window}s 内 player_game_log 无匹配" . C_NC;
        echo "       MySQL    : {$hint}\n";
    }

    echo "\n";
}

// ══════════════════════════════════════════════════
// 汇总
// ══════════════════════════════════════════════════
echo C_CYAN . "══════════════════════════════════════════════════════════" . C_NC . "\n";
echo C_BOLD  . "  汇总\n" . C_NC;
echo "  总上分记录   : " . count($results) . " 条\n";
echo "  管理员操作   : {$adminCount} 条\n";
echo ($dangerCount > 0 ? C_RED : C_GREEN)
    . "  ⚠ 危险（串通）: {$dangerCount} 条" . C_NC . "\n\n";

if ($dangerCount > 0) {
    echo C_RED . C_BOLD . "  危险记录明细：\n" . C_NC;
    $dangerList   = array_filter($results, fn($r) => $r['is_danger']);
    $totalPoints  = 0.0;
    $totalAmount  = 0.0;
    foreach ($dangerList as $r) {
        $ch    = $r['ch'];
        $mysql = $r['mysql'];
        // 上分量取值优先级：MySQL > 心跳差值 > action_desc > CH open_point
        if ($r['mysql']) {
            $open = (float)($r['mysql']['open_point'] ?? 0);
        } elseif (isset($r['actual_open'])) {
            $open = $r['actual_open'];
        } else {
            $open = 0;
            if (preg_match('/開分量=(\d+)/', $ch['action_desc'], $m)) {
                $open = (int)$m[1];
            } elseif (isset($ch['open_point']) && (int)$ch['open_point'] > 0) {
                $open = (int)$ch['open_point'];
            }
        }

        $machInfo = $machineMap[$ch['machine_id']] ?? null;
        $oddsX    = (float)($machInfo['odds_x'] ?? 1);
        $oddsY    = (float)($machInfo['odds_y'] ?? 1);
        $amount   = $oddsY > 0 ? round($open / $oddsY * $oddsX, 2) : 0;

        $totalPoints += $open;
        $totalAmount += $amount;

        $playerInfo = $playerUuidMap[$r['gaming_uid']] ?? null;
        $playerUuid = $playerInfo ? $playerInfo['uuid'] : '?';

        printf("    %s  机台#%-5s  玩家#%-6d(%s)  上分量=%-6g 分  金额=%-8.2f 元  管理员#%d %s\n",
            $ch['datetime'],
            ($machInfo['code'] ?? $ch['machine_id']),
            $r['gaming_uid'],
            $playerUuid,
            $open,
            $amount,
            $mysql['user_id'] ?? 0,
            $mysql['user_name'] ?? ''
        );
    }
    echo C_RED . C_BOLD;
    printf("    %s  合计上分: %g 分  合计金额: %.2f 元\n", str_repeat('-', 20), $totalPoints, $totalAmount);
    echo C_NC . "\n";
}
