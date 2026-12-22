<?php

namespace app\model;

use support\Model;

/**
 * 玩家實體機台日明細（保留 90 天）
 *
 * @property int $id
 * @property int $player_id
 * @property string $stat_date
 * @property int $machine_id
 * @property int $machine_type
 * @property int $use_cnt
 * @property float $open_amt
 *
 * @package app\model
 * @table player_machine_daily
 */
class PlayerMachineDaily extends Model
{
    protected $table = 'player_machine_daily';

    protected $fillable = [
        'player_id',
        'stat_date',
        'machine_id',
        'machine_type',
        'use_cnt',
        'open_amt',
    ];

    protected $casts = [
        'player_id' => 'int',
        'machine_id' => 'int',
        'machine_type' => 'int',
        'use_cnt' => 'int',
        'open_amt' => 'float',
    ];

    public $timestamps = true;
}
