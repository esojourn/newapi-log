<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 渠道上游消费倍率配置（按 channel_id 持久化在本地 alerts SQLite 库中）。
 */
class ChannelCostMultiplier extends Model
{
    public const DEFAULT_MULTIPLIER = 1.0;

    protected $connection = 'alerts';

    protected $table = 'channel_cost_multipliers';

    protected $fillable = [
        'channel_id',
        'upstream_multiplier',
    ];

    protected $casts = [
        'channel_id' => 'integer',
        'upstream_multiplier' => 'float',
    ];
}
