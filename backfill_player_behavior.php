<?php
/**
 * 玩家行為分析：歷史資料補跑
 *
 * 用法：
 *   php backfill_player_behavior.php
 *   php backfill_player_behavior.php 2026-09-01 2026-12-07
 *
 * 預設補「最近 90 天 ~ 昨天」，逐日呼叫
 * app\service\PlayerBehaviorService::run($date)。
 *
 * 說明：
 *   - Step1 依指定日期寫入該日登入/機台/電子明細。
 *   - Step2/Step3 以「現在」為基準重算 summary，
 *     補跑結束後 summary 即為最新狀態。
 */

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/support/bootstrap.php';

use app\service\PlayerBehaviorService;
use Carbon\Carbon;

$tz = 'Asia/Taipei';
$start = $argv[1] ?? Carbon::now($tz)->subDays(90)->toDateString();
$end = $argv[2] ?? Carbon::now($tz)->subDay()->toDateString();

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
    fwrite(STDERR, "日期格式錯誤，請用 YYYY-MM-DD\n");
    exit(1);
}
if (Carbon::parse($start)->gt(Carbon::parse($end))) {
    fwrite(STDERR, "起始日不可大於結束日\n");
    exit(1);
}

echo "玩家行為分析補跑：{$start} ~ {$end}\n";
echo str_repeat('=', 50) . "\n";

$cursor = Carbon::parse($start, $tz);
$last = Carbon::parse($end, $tz);
$days = 0;

while ($cursor->lte($last)) {
    $date = $cursor->toDateString();
    echo "[{$date}] ";
    $t0 = microtime(true);
    // 逐日只跑 Step1（寫明細），避免 90 天每天都重複重算彙總
    PlayerBehaviorService::run($date, false);
    printf("done (%.1fs)\n", microtime(true) - $t0);
    $days++;
    $cursor->addDay();
}

echo str_repeat('=', 50) . "\n";
echo "逐日寫入完成，共 {$days} 天；開始重算彙總與分群...\n";

$t0 = microtime(true);
// 最後統一跑一次 Step2/3/4（會連同昨天一起補上）
PlayerBehaviorService::run(null, true);
printf("彙總完成 (%.1fs)\n", microtime(true) - $t0);

echo str_repeat('=', 50) . "\n";
echo "完成，共 {$days} 天\n";
