<?php

namespace app\model;

use support\Model;

/**
 * 玩家電子遊戲廠商日明細（保留 90 天）
 *
 * @property int $id
 * @property int $player_id
 * @property string $stat_date
 * @property int $platform_id
 * @property int $game_cnt
 * @property float $bet_amt
 * @property float $win_amt
 *
 * @package app\model
 * @table player_platform_daily
 */
class PlayerPlatformDaily extends Model
{
    protected $table = 'player_platform_daily';

    protected $fillable = [
        'player_id',
        'stat_date',
        'platform_id',
        'game_cnt',
        'bet_amt',
        'win_amt',
    ];

    protected $casts = [
        'player_id' => 'int',
        'platform_id' => 'int',
        'game_cnt' => 'int',
        'bet_amt' => 'float',
        'win_amt' => 'float',
    ];

    public $timestamps = true;
}
