<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 玩家轉數獎勵當局 Session
 *
 * @property int    $id
 * @property int    $player_id
 * @property int    $machine_id
 * @property int    $activity_id
 * @property int    $spin_count
 * @property int    $reward_times
 * @property string $session_started_at
 * @property string $last_spin_at
 * @property string $ended_at
 * @property int    $end_reason
 * @property int    $status
 */
class PlayerSpinSession extends Model
{
    protected $table = 'player_spin_session';

    public const STATUS_ACTIVE = 1;
    public const STATUS_ENDED  = 0;

    public const END_REASON_LEAVE   = 1; // 棄台
    public const END_REASON_DOWN    = 2; // 下分
    public const END_REASON_OFFLINE = 3; // 機台掉線/中斷

    protected $fillable = [
        'player_id',
        'machine_id',
        'activity_id',
        'spin_count',
        'reward_times',
        'session_started_at',
        'last_spin_at',
        'ended_at',
        'end_reason',
        'status',
    ];

    protected $casts = [
        'player_id'    => 'integer',
        'machine_id'   => 'integer',
        'activity_id'  => 'integer',
        'spin_count'   => 'integer',
        'reward_times' => 'integer',
        'end_reason'   => 'integer',
        'status'       => 'integer',
    ];
}
