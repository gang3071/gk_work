<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 玩家紅包打碼進度（Redis checkpoint）
 *
 * 當 Redis 重啟後，透過此表恢復計數器，避免玩家損失整個閾值的進度。
 * 恢復值 = wager_checkpoint % wager_per_chance_in_fen（上次發放後的零頭）
 *
 * @property int $id
 * @property int $activity_id
 * @property int $player_id
 * @property int $wager_checkpoint  最後一次發放機會時的累積打碼量（分）
 * @property int $chances_issued    此玩家在此活動已獲得機會總數
 */
class RedPacketPlayerWager extends Model
{
    protected $table = 'red_packet_player_wager';

    protected $fillable = [
        'activity_id', 'player_id', 'wager_checkpoint', 'chances_issued',
    ];
}
