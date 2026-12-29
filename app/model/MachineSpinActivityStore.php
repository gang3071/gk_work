<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;

/**
 * 轉數獎勵活動參與店家
 *
 * @property int $id
 * @property int $activity_id
 * @property int $store_admin_id
 */
class MachineSpinActivityStore extends Model
{
    protected $table = 'machine_spin_activity_store';

    protected $fillable = [
        'activity_id',
        'store_admin_id',
    ];

    protected $casts = [
        'activity_id'    => 'integer',
        'store_admin_id' => 'integer',
    ];
}
