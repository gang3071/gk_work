<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 紅包活動打碼來源範圍配置（gk_work 只讀）
 *
 * @property int    $id
 * @property int    $activity_id
 * @property string $scope_type    machine_category|game_platform|department
 * @property int    $ref_id
 * @property array  $game_ids
 */
class RedPacketWagerScope extends Model
{
    protected $table = 'red_packet_wager_scope';

    const TYPE_MACHINE_CATEGORY = 'machine_category';
    const TYPE_GAME_PLATFORM    = 'game_platform';
    const TYPE_DEPARTMENT       = 'department';

    protected $casts = [
        'game_ids' => 'array',
    ];
}
