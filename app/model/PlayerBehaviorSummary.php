<?php

namespace app\model;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use support\Model;

/**
 * 玩家行為彙總（每日更新）
 *
 * @property int $player_id
 * @property int $store_admin_id
 * @property int $department_id
 * @property int $player_source
 * @property string $last_active_at
 * @property int $inactive_days
 * @property int $behavior_tag
 *
 * @package app\model
 * @table player_behavior_summary
 */
class PlayerBehaviorSummary extends Model
{
    protected $table = 'player_behavior_summary';

    protected $primaryKey = 'player_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $guarded = [];

    public $timestamps = true;

    /**
     * 玩家
     */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'player_id')->withTrashed();
    }
}
