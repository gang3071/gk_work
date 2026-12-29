<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 玩家積分變動記錄模型
 *
 * @property int    $id
 * @property int    $player_id
 * @property int    $department_id
 * @property int    $type
 * @property string $source
 * @property float  $points
 * @property float  $points_before
 * @property float  $points_after
 * @property string $remark
 * @property int    $admin_id
 * @property string $admin_name
 * @property string $admin_ip
 * @property string $batch_id
 * @property string $created_at
 */
class PlayerPointsRecord extends Model
{
    protected $table = 'player_points_record';

    public $timestamps = false;

    const TYPE_RED_PACKET   = 16; // 紅包牆積分獎勵
    const TYPE_SPIN_ACTIVITY = 17; // 轉數活動積分獎勵

    const SOURCE_RED_PACKET  = 'red_packet';
    const SOURCE_SPIN_ACTIVITY = 'spin_activity';

    protected $fillable = [
        'player_id',
        'department_id',
        'type',
        'source',
        'points',
        'points_before',
        'points_after',
        'remark',
        'admin_id',
        'admin_name',
        'admin_ip',
        'batch_id',
        'created_at',
    ];

    protected $casts = [
        'player_id'     => 'integer',
        'department_id' => 'integer',
        'type'          => 'integer',
        'points'        => 'float',
        'points_before' => 'float',
        'points_after'  => 'float',
        'admin_id'      => 'integer',
    ];
}
