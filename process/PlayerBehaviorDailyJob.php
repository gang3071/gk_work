<?php

namespace process;

use app\service\PlayerBehaviorService;
use Workerman\Crontab\Crontab;

/**
 * 玩家行為分析：每日 04:00 彙總任務
 *
 * 實際邏輯在 app\service\PlayerBehaviorService，
 */
class PlayerBehaviorDailyJob
{
    public function onWorkerStart(): void
    {
        new Crontab('0 0 4 * * *', function () {
            PlayerBehaviorService::run();
        });
    }
}
