<?php

namespace app\model;

use support\Model;

/**
 * 行為分析定時任務執行日誌
 *
 * @property int $id
 * @property string $stat_date
 * @property int $step
 * @property int $status
 * @property int $affected_rows
 * @property int $cost_seconds
 * @property string $error_msg
 *
 * @package app\model
 * @table behavior_job_log
 */
class BehaviorJobLog extends Model
{
    protected $table = 'behavior_job_log';

    protected $fillable = [
        'stat_date',
        'step',
        'status',
        'affected_rows',
        'cost_seconds',
        'error_msg',
    ];

    protected $casts = [
        'step' => 'int',
        'status' => 'int',
        'affected_rows' => 'int',
        'cost_seconds' => 'int',
    ];

    public $timestamps = true;
}
