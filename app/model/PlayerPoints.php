<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 玩家積分主表模型（gk_work 頒發積分獎勵使用）
 *
 * @property int   $id
 * @property int   $player_id
 * @property int   $department_id
 * @property float $total_points
 * @property float $available_points
 * @property float $frozen_points
 * @property float $used_points
 * @property int   $version
 */
class PlayerPoints extends Model
{
    protected $table = 'player_points';

    protected $fillable = [
        'player_id',
        'department_id',
        'total_points',
        'available_points',
        'frozen_points',
        'used_points',
        'version',
    ];

    protected $casts = [
        'player_id'        => 'integer',
        'department_id'    => 'integer',
        'total_points'     => 'float',
        'available_points' => 'float',
        'frozen_points'    => 'float',
        'used_points'      => 'float',
        'version'          => 'integer',
    ];

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'player_id', 'id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(PlayerPointsRecord::class, 'player_id', 'player_id');
    }

    public static function getOrCreate(int $playerId, int $departmentId = 0): PlayerPoints
    {
        return static::firstOrCreate(
            ['player_id' => $playerId],
            [
                'department_id'    => $departmentId,
                'total_points'     => 0,
                'available_points' => 0,
                'frozen_points'    => 0,
                'used_points'      => 0,
                'version'          => 0,
            ]
        );
    }
}
