<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 紅包牆活動（gk_work 只讀）
 *
 * @property int    $id
 * @property int    $department_id
 * @property string $name
 * @property float  $wager_per_chance     每多少元打碼獲得 1 次機會
 * @property int    $max_pending_chances  玩家未使用次數上限（0=不限制）
 * @property int    $total_slots
 * @property int    $chance_issued_count
 * @property string $status            draft|active|ended
 * @property string $start_at
 * @property string $end_at
 * @property string $generated_at
 * @property string $deleted_at
 */
class RedPacketActivity extends Model
{
    use SoftDeletes;

    protected $table = 'red_packet_activity';

    const STATUS_ACTIVE = 'active';
}
