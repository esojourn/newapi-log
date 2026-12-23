<?php

namespace App\Models;

use App\Support\Quota;
use Illuminate\Database\Eloquent\Model;

/**
 * 渠道 × 模型上游实际成本录入与我方消费比对记录。
 * 持久化在本地 alerts SQLite 库中，外部 newapi 数据库保持只读。
 */
class ChannelCostRecord extends Model
{
    public const DEFAULT_WINDOW_DAYS = 7;
    public const LOCAL_COST_MULTIPLIER = 3.0;
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_CSV = 'csv';

    // 供应商明细保留八位小数，避免逐模型按四位取整后整单产生累计误差。
    public const BILL_PRECISION = 8;

    protected $connection = 'alerts';

    protected $table = 'channel_cost_records';

    protected $fillable = [
        'supplier_bill_id',
        'channel_id',
        'channel_name',
        'model_name',
        'queried_at',
        'window_days',
        'window_start_at',
        'window_end_at',
        'upstream_raw_cost',
        'upstream_multiplier',
        'upstream_cost',
        'source',
        'upstream_request_count',
        'upstream_tokens',
        'local_quota',
        'local_multiplier',
        'local_cost',
        'request_count',
        'total_tokens',
        'cache_tokens',
        'total_input_tokens',
        'note',
    ];

    protected $casts = [
        'channel_id' => 'integer',
        'queried_at' => 'datetime',
        'window_days' => 'integer',
        'window_start_at' => 'datetime',
        'window_end_at' => 'datetime',
        'upstream_raw_cost' => 'float',
        'upstream_multiplier' => 'float',
        'upstream_cost' => 'float',
        'upstream_request_count' => 'integer',
        'upstream_tokens' => 'integer',
        'local_quota' => 'integer',
        'local_multiplier' => 'float',
        'local_cost' => 'float',
        'request_count' => 'integer',
        'total_tokens' => 'integer',
        'cache_tokens' => 'integer',
        'total_input_tokens' => 'integer',
    ];

    /**
     * 将我方 logs.quota 按渠道成本对比专用倍率（默认 ×3）折算为金额。
     * 不修改全局 Quota::toAmount()，以免影响仪表盘、用户页与额度预警口径。
     */
    public static function localAmountFromQuota(int $quota, float $multiplier = self::LOCAL_COST_MULTIPLIER): float
    {
        return round(($quota / Quota::PER_DOLLAR) * $multiplier, 4);
    }

    /**
     * 按上游渠道倍率折算上游实际花费金额。
     */
    public static function applyUpstreamMultiplier(float $rawCost, float $multiplier, int $precision = 4): float
    {
        return round($rawCost * $multiplier, $precision);
    }

    /**
     * 计算单条记录或汇总数据的比对派生指标。
     *
     * @return array{
     *     profit: float,
     *     profit_rate: ?float,
     *     cost_ratio: ?float,
     *     local_unit_cost: ?float,
     *     upstream_unit_cost: ?float,
     *     unit_cost_diff: ?float,
     *     cache_hit_rate: ?float
     * }
     */
    public static function calculateMetrics(
        float $localCost,
        float $upstreamCost,
        int $totalTokens,
        int $cacheTokens = 0,
        int $totalInputTokens = 0
    ): array {
        $profit = round($localCost - $upstreamCost, 4);
        $profitRate = $localCost > 0
            ? round(($localCost - $upstreamCost) / $localCost * 100, 2)
            : null;
        $costRatio = $localCost > 0
            ? round($upstreamCost / $localCost * 100, 2)
            : null;
        $localUnitCost = $totalTokens > 0
            ? round($localCost / $totalTokens * 1000000, 4)
            : null;
        $upstreamUnitCost = $totalTokens > 0
            ? round($upstreamCost / $totalTokens * 1000000, 4)
            : null;
        $unitCostDiff = ($localUnitCost !== null && $upstreamUnitCost !== null)
            ? round($localUnitCost - $upstreamUnitCost, 4)
            : null;
        $cacheHitRate = $totalInputTokens > 0
            ? round($cacheTokens / $totalInputTokens * 100, 1)
            : null;

        return [
            'profit' => $profit,
            'profit_rate' => $profitRate,
            'cost_ratio' => $costRatio,
            'local_unit_cost' => $localUnitCost,
            'upstream_unit_cost' => $upstreamUnitCost,
            'unit_cost_diff' => $unitCostDiff,
            'cache_hit_rate' => $cacheHitRate,
        ];
    }

    public function metrics(): array
    {
        return self::calculateMetrics(
            (float) $this->local_cost,
            (float) $this->upstream_cost,
            (int) $this->total_tokens,
            (int) $this->cache_tokens,
            (int) $this->total_input_tokens
        );
    }
}
