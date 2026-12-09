<?php

namespace app\model;

use support\Model;

/**
 * 玩家行為日統計（保留 90 天）
 *
 * @property int $id
 * @property int $player_id
 * @property int $store_admin_id
 * @property int $department_id
 * @property string $stat_date
 * @property int $login_cnt
 * @property string $last_login_at
 * @property int $machine_cnt
 * @property float $machine_open_amt
 * @property string $last_machine_at
 * @property int $game_cnt
 * @property float $game_bet_amt
 * @property float $game_win_amt
 * @property string $last_game_at
 *
 * @package app\model
 * @table player_behavior_daily
 */
class PlayerBehaviorDaily extends Model
{
    protected $table = 'player_behavior_daily';

    protected $fillable = [
        'player_id',
        'store_admin_id',
        'department_id',
        'stat_date',
        'login_cnt',
        'last_login_at',
        'machine_cnt',
        'machine_open_amt',
        'last_machine_at',
        'game_cnt',
        'game_bet_amt',
        'game_win_amt',
        'last_game_at',
    ];

    protected $casts = [
        'player_id' => 'int',
        'store_admin_id' => 'int',
        'department_id' => 'int',
        'login_cnt' => 'int',
        'machine_cnt' => 'int',
        'machine_open_amt' => 'float',
        'game_cnt' => 'int',
        'game_bet_amt' => 'float',
        'game_win_amt' => 'float',
    ];

    public $timestamps = true;
}
