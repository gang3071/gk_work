<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 玩家紅包選包機會記錄
 *
 * @property int    $id
 * @property int    $activity_id
 * @property int    $player_id
 * @property string $source   wager|manual
 * @property int    $is_used  0=未使用 1=已使用
 * @property int    $used_slot_id
 * @property string $used_at
 */
class RedPacketChance extends Model
{
    protected $table = 'red_packet_chance';

    protected $fillable = [
        'activity_id', 'player_id', 'source', 'is_used',
    ];

    const SOURCE_WAGER  = 'wager';
    const SOURCE_MANUAL = 'manual';
}
