<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 轉數獎勵活動
 *
 * @property int    $id
 * @property int    $department_id
 * @property string $name
 * @property int    $machine_cate_id
 * @property int    $machine_source     1=線上 2=線下
 * @property int    $spin_threshold
 * @property int    $reward_type        1=積分 2=餘額 3=積分+餘額
 * @property float  $reward_points
 * @property float  $reward_amount
 * @property string $start_time
 * @property string $end_time
 * @property int    $status             1=啟用 0=停用
 * @property int    $created_by
 */
class MachineSpinActivity extends Model
{
    use SoftDeletes;

    protected $table = 'machine_spin_activity';

    public const STATUS_DISABLED = 0;
    public const STATUS_ENABLED  = 1;

    public const REWARD_TYPE_POINTS  = 1;
    public const REWARD_TYPE_BALANCE = 2;
    public const REWARD_TYPE_BOTH    = 3;

    protected $fillable = [
        'department_id',
        'name',
        'machine_cate_id',
        'machine_source',
        'spin_threshold',
        'reward_type',
        'reward_points',
        'reward_amount',
        'start_time',
        'end_time',
        'status',
        'created_by',
    ];

    protected $casts = [
        'department_id'   => 'integer',
        'machine_cate_id' => 'integer',
        'machine_source'  => 'integer',
        'spin_threshold'  => 'integer',
        'reward_type'     => 'integer',
        'reward_points'   => 'float',
        'reward_amount'   => 'float',
        'status'          => 'integer',
        'created_by'      => 'integer',
    ];

    public function stores()
    {
        return $this->hasMany(MachineSpinActivityStore::class, 'activity_id');
    }
}
