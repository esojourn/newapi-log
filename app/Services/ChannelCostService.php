<?php

namespace App\Services;

use App\Http\Controllers\StatsController;
use App\Models\ChannelCostMultiplier;
use App\Models\ChannelCostRecord;
use App\Support\Quota;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * 渠道 × 模型上游成本录入与我方消费聚合比对服务。
 *
 * 外部 newapi 数据库仅做只读查询（不读取 channels.key 等敏感字段）；
 * 成本台账持久化在本地 alerts SQLite 连接。
 */
class ChannelCostService
{
    private StatsController $statsController;

    public function __construct(StatsController $statsController)
    {
        $this->statsController = $statsController;
    }

    /**
     * 根据查询时间点/日期计算左闭右开的统计窗口 [window_start_at, window_end_at)。
     *
     * - 仅传日期（YYYY-MM-DD）：覆盖该自然日及之前共 windowDays 个完整自然日
     *   （例如 2026-12-07 + 7 天 → 2026-12-01 00:00:00 ~ 2026-12-08 00:00:00）。
     * - 传日期时间（YYYY-MM-DDTHH:ii 或 YYYY-MM-DD HH:ii[:ss]）：精确回溯 windowDays × 24 小时
     *   （例如 2026-12-07 15:30 + 7 天 → 2026-11-30 15:30:00 ~ 2026-12-07 15:30:00）。
     *
     * @return array{
     *     queried_at: Carbon,
     *     window_days: int,
     *     window_start_at: Carbon,
     *     window_end_at: Carbon,
     *     label: string
     * }
     */
    public function resolveWindow(string $queriedAtInput, int $windowDays = ChannelCostRecord::DEFAULT_WINDOW_DAYS): array
    {
        if ($windowDays < 1 || $windowDays > 365) {
            throw new InvalidArgumentException('统计天数必须在 1 到 365 之间。');
        }

        $raw = trim($queriedAtInput);
        $tz = config('app.timezone');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $date = Carbon::createFromFormat('!Y-m-d', $raw, $tz);
            if (!$date instanceof Carbon || $date->format('Y-m-d') !== $raw) {
                throw new InvalidArgumentException('查询时间点日期格式无效。');
            }
            $windowEnd = $date->copy()->addDay();
            $windowStart = $windowEnd->copy()->subDays($windowDays);
            $queriedAt = $date->copy()->setTime(23, 59, 59);
        } else {
            $normalized = str_replace('T', ' ', $raw);
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
                $normalized .= ':00';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $normalized) !== 1) {
                throw new InvalidArgumentException('查询时间点格式无效，请使用 YYYY-MM-DD 或 YYYY-MM-DD HH:mm。');
            }
            $parsed = Carbon::createFromFormat('!Y-m-d H:i:s', $normalized, $tz);
            if (!$parsed instanceof Carbon || $parsed->format('Y-m-d H:i:s') !== $normalized) {
                throw new InvalidArgumentException('查询时间点日期无效。');
            }
            $queriedAt = $parsed;
            $windowEnd = $parsed->copy();
            $windowStart = $windowEnd->copy()->subDays($windowDays);
        }

        return [
            'queried_at' => $queriedAt,
            'window_days' => $windowDays,
            'window_start_at' => $windowStart,
            'window_end_at' => $windowEnd,
            'label' => $windowStart->format('Y-m-d H:i') . ' ~ ' . $windowEnd->format('Y-m-d H:i'),
        ];
    }

    /**
     * 解析自定义起止时间窗口 [window_start_at, window_end_at)（用于 CSV 批量导入）。
     *
     * @return array{
     *     queried_at: Carbon,
     *     window_days: int,
     *     window_start_at: Carbon,
     *     window_end_at: Carbon,
     *     label: string
     * }
     */
    public function resolveCustomWindow(string $startInput, string $endInput): array
    {
        $windowStart = $this->parseDateTimeInput($startInput, false, '统计开始时间');
        $windowEnd = $this->parseDateTimeInput($endInput, true, '统计结束时间');

        if ($windowEnd->lte($windowStart)) {
            throw new InvalidArgumentException('统计结束时间必须晚于开始时间。');
        }

        $seconds = $windowStart->diffInSeconds($windowEnd);
        if ($seconds > 366 * 86400) {
            throw new InvalidArgumentException('单次导入的统计时间跨度不能超过 366 天。');
        }

        $windowDays = max(1, (int) ceil($seconds / 86400));

        return [
            'queried_at' => $windowEnd->copy(),
            'window_days' => $windowDays,
            'window_start_at' => $windowStart,
            'window_end_at' => $windowEnd,
            'label' => $windowStart->format('Y-m-d H:i') . ' ~ ' . $windowEnd->format('Y-m-d H:i'),
        ];
    }

    private function parseDateTimeInput(string $input, bool $dateIsExclusiveEnd, string $label): Carbon
    {
        $raw = trim($input);
        $tz = config('app.timezone');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $date = Carbon::createFromFormat('!Y-m-d', $raw, $tz);
            if (!$date instanceof Carbon || $date->format('Y-m-d') !== $raw) {
                throw new InvalidArgumentException("{$label}日期无效。");
            }

            return $dateIsExclusiveEnd ? $date->copy()->addDay() : $date;
        }

        $normalized = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
            $normalized .= ':00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $normalized) !== 1) {
            throw new InvalidArgumentException("{$label}格式无效，请使用 YYYY-MM-DD 或 YYYY-MM-DD HH:mm。");
        }

        $parsed = Carbon::createFromFormat('!Y-m-d H:i:s', $normalized, $tz);
        if (!$parsed instanceof Carbon || $parsed->format('Y-m-d H:i:s') !== $normalized) {
            throw new InvalidArgumentException("{$label}日期无效。");
        }

        return $parsed;
    }

    /**
     * 读取数据库中已保存的所有渠道上游倍率映射：channel_id => upstream_multiplier。
     *
     * @return array<int, float>
     */
    public function getChannelMultiplierMap(): array
    {
        $rows = ChannelCostMultiplier::query()->get(['channel_id', 'upstream_multiplier']);
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->channel_id] = (float) $row->upstream_multiplier;
        }

        return $map;
    }

    /**
     * 读取指定渠道的上游倍率，未配置时默认 1.0。
     */
    public function getChannelMultiplier(int $channelId): float
    {
        $value = ChannelCostMultiplier::query()
            ->where('channel_id', $channelId)
            ->value('upstream_multiplier');

        return $value !== null ? (float) $value : ChannelCostMultiplier::DEFAULT_MULTIPLIER;
    }

    /**
     * 持久化保存单个渠道的上游倍率。
     */
    public function saveChannelMultiplier(int $channelId, float $multiplier): ChannelCostMultiplier
    {
        return ChannelCostMultiplier::updateOrCreate(
            ['channel_id' => $channelId],
            ['upstream_multiplier' => round($multiplier, 4)]
        );
    }

    /**
     * 批量持久化保存多个渠道的上游倍率。
     *
     * @param  array<int, float>  $multipliers  channel_id => upstream_multiplier
     */
    public function saveChannelMultipliers(array $multipliers): int
    {
        $saved = 0;
        DB::connection('alerts')->transaction(function () use ($multipliers, &$saved): void {
            foreach ($multipliers as $channelId => $multiplier) {
                $id = (int) $channelId;
                if ($id <= 0) {
                    continue;
                }
                $this->saveChannelMultiplier($id, (float) $multiplier);
                $saved++;
            }
        });

        return $saved;
    }

    /**
     * 读取可供选择/筛选的渠道列表（按优先级、权重降序，同配置按 ID 升序），
     * 并补入已录入台账但外部已删除的历史渠道，以及数据库中已保存的上游渠道倍率。
     * 只读 ID、名称、排序字段，不碰密钥。
     *
     * @return array<int, array{id: int, name: string, deleted: bool, upstream_multiplier: float, has_saved_multiplier: bool}>
     */
    public function listChannels(): array
    {
        $multiplierMap = $this->getChannelMultiplierMap();

        $rows = DB::table('channels')
            ->select(['id', 'name'])
            ->orderByRaw('COALESCE(priority, 0) DESC')
            ->orderByRaw('COALESCE(weight, 0) DESC')
            ->orderBy('id')
            ->get();

        $channels = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $seen[$id] = true;
            $name = trim((string) $row->name);
            $channels[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : '未命名渠道',
                'deleted' => false,
                'upstream_multiplier' => $multiplierMap[$id] ?? ChannelCostMultiplier::DEFAULT_MULTIPLIER,
                'has_saved_multiplier' => array_key_exists($id, $multiplierMap),
            ];
        }

        $historical = ChannelCostRecord::query()
            ->select(['channel_id', 'channel_name'])
            ->orderByDesc('id')
            ->get();

        foreach ($historical as $item) {
            $id = (int) $item->channel_id;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $name = trim((string) $item->channel_name);
            $channels[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : '已删除渠道',
                'deleted' => true,
                'upstream_multiplier' => $multiplierMap[$id] ?? ChannelCostMultiplier::DEFAULT_MULTIPLIER,
                'has_saved_multiplier' => array_key_exists($id, $multiplierMap),
            ];
        }

        return $channels;
    }

    public function channelExistsInUpstreamOrLogs(int $channelId): bool
    {
        if (DB::table('channels')->where('id', $channelId)->exists()) {
            return true;
        }

        return DB::table('logs')->where('channel_id', $channelId)->exists();
    }

    public function channelExistsForConfig(int $channelId): bool
    {
        if ($this->channelExistsInUpstreamOrLogs($channelId)) {
            return true;
        }

        return ChannelCostRecord::query()->where('channel_id', $channelId)->exists();
    }

    public function resolveChannelName(int $channelId): string
    {
        $name = DB::table('channels')->where('id', $channelId)->value('name');
        if (is_string($name) && trim($name) !== '') {
            return Str::limit(trim($name), 255, '');
        }

        $saved = ChannelCostRecord::query()
            ->where('channel_id', $channelId)
            ->orderByDesc('id')
            ->value('channel_name');

        if (is_string($saved) && trim($saved) !== '') {
            return Str::limit(trim($saved), 255, '');
        }

        return '渠道 #' . $channelId;
    }

    /**
     * 聚合查询我方 logs 表在 [windowStart, windowEnd) 区间内某渠道、某模型的消耗。
     *
     * @return array{
     *     local_quota: int,
     *     local_cost: float,
     *     request_count: int,
     *     total_tokens: int,
     *     cache_tokens: int,
     *     total_input_tokens: int,
     *     cache_hit_rate: ?float,
     *     local_unit_cost: ?float
     * }
     */
    public function queryLocalUsage(int $channelId, string $modelName, Carbon $windowStart, Carbon $windowEnd): array
    {
        $query = DB::table('logs')
            ->where('created_at', '>=', $windowStart->timestamp)
            ->where('created_at', '<', $windowEnd->timestamp)
            ->where('channel_id', $channelId)
            ->where('model_name', $modelName)
            ->selectRaw('COUNT(*) as request_count')
            ->selectRaw('COALESCE(SUM(quota), 0) as total_quota')
            ->selectRaw('COALESCE(SUM(completion_tokens), 0) as total_completion_tokens');

        $row = $this->statsController->appendCacheTokenTotals($query)->first();

        return $this->formatUsageRow($row);
    }

    /**
     * 单次分组查询某渠道在 [windowStart, windowEnd) 内多个模型的我方消耗（避免 N 次扫表）。
     *
     * @param  array<int, string>  $modelNames
     * @return array<string, array{
     *     local_quota: int,
     *     local_cost: float,
     *     request_count: int,
     *     total_tokens: int,
     *     cache_tokens: int,
     *     total_input_tokens: int,
     *     cache_hit_rate: ?float,
     *     local_unit_cost: ?float
     * }>
     */
    public function queryLocalUsageByModels(int $channelId, array $modelNames, Carbon $windowStart, Carbon $windowEnd): array
    {
        $models = array_values(array_unique(array_filter(
            array_map(fn ($m) => trim((string) $m), $modelNames),
            fn (string $m) => $m !== ''
        )));

        if ($models === []) {
            return [];
        }

        $usage = $this->queryUsageByChannelAndModel([$channelId], $models, $windowStart, $windowEnd);

        return array_replace(array_fill_keys($models, $this->formatUsageRow(null)), $usage[$channelId] ?? []);
    }

    /** 先在只读库一次统计全部目标，再开启本地写事务。结果按渠道 ID、本站模型名索引。 */
    public function queryUsageByChannelAndModel(array $channelIds, array $models, Carbon $windowStart, Carbon $windowEnd): array
    {
        if (!$channelIds || !$models) {
            return [];
        }

        $query = DB::table('logs')
            ->where('created_at', '>=', $windowStart->timestamp)
            ->where('created_at', '<', $windowEnd->timestamp)
            ->whereIn('channel_id', $channelIds)
            ->whereIn('model_name', $models)
            ->groupBy('channel_id', 'model_name')
            ->select(['channel_id', 'model_name'])
            ->selectRaw('COUNT(*) as request_count')
            ->selectRaw('COALESCE(SUM(quota), 0) as total_quota')
            ->selectRaw('COALESCE(SUM(completion_tokens), 0) as total_completion_tokens');

        $rows = $this->statsController->appendCacheTokenTotals($query)->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->channel_id][(string) $row->model_name] = $this->formatUsageRow($row);
        }

        return $result;
    }

    /**
     * 查询同渠道、同窗口下已录入台账的模型集合，用于预览提示与导入去重。
     *
     * @param  array<int, string>  $modelNames
     * @return array<string, int>  model_name => latest record id
     */
    public function findExistingWindowRecordMap(int $channelId, array $modelNames, Carbon $windowStart, Carbon $windowEnd): array
    {
        $models = array_values(array_unique(array_filter(
            array_map(fn ($m) => trim((string) $m), $modelNames),
            fn (string $m) => $m !== ''
        )));

        if ($models === []) {
            return [];
        }

        $rows = ChannelCostRecord::query()
            ->whereNull('supplier_bill_id')
            ->where('channel_id', $channelId)
            ->whereIn('model_name', $models)
            ->where('window_start_at', $windowStart->toDateTimeString())
            ->where('window_end_at', $windowEnd->toDateTimeString())
            ->orderByDesc('id')
            ->get(['id', 'model_name']);

        $map = [];
        foreach ($rows as $row) {
            if (!isset($map[$row->model_name])) {
                $map[$row->model_name] = (int) $row->id;
            }
        }

        return $map;
    }

    /**
     * @param  object|null  $row
     * @return array{
     *     local_quota: int,
     *     local_cost: float,
     *     request_count: int,
     *     total_tokens: int,
     *     cache_tokens: int,
     *     total_input_tokens: int,
     *     cache_hit_rate: ?float,
     *     local_unit_cost: ?float
     * }
     */
    private function formatUsageRow($row): array
    {
        $cacheTokens = (int) ($row->total_cache_tokens ?? 0);
        $cacheCreationTokens = (int) ($row->total_cache_creation_tokens ?? 0);
        $uncachedPromptTokens = (int) ($row->total_uncached_prompt_tokens ?? 0);
        $totalInputTokens = $cacheTokens + $cacheCreationTokens + $uncachedPromptTokens;
        $completionTokens = (int) ($row->total_completion_tokens ?? 0);
        $totalTokens = $totalInputTokens + $completionTokens;
        $localQuota = (int) ($row->total_quota ?? 0);
        $localMultiplier = ChannelCostRecord::LOCAL_COST_MULTIPLIER;
        $localBaseCost = Quota::toAmount($localQuota);
        $localCost = ChannelCostRecord::localAmountFromQuota($localQuota, $localMultiplier);
        $requestCount = (int) ($row->request_count ?? 0);

        $cacheHitRate = $totalInputTokens > 0
            ? round($cacheTokens / $totalInputTokens * 100, 1)
            : null;
        $localUnitCost = $totalTokens > 0
            ? round($localCost / $totalTokens * 1000000, 4)
            : null;

        return [
            'local_quota' => $localQuota,
            'local_base_cost' => $localBaseCost,
            'local_multiplier' => $localMultiplier,
            'local_cost' => $localCost,
            'request_count' => $requestCount,
            'total_tokens' => $totalTokens,
            'cache_tokens' => $cacheTokens,
            'total_input_tokens' => $totalInputTokens,
            'cache_hit_rate' => $cacheHitRate,
            'local_unit_cost' => $localUnitCost,
        ];
    }

    /**
     * 列出某渠道在给定时间窗口内有消耗的模型，按消费金额降序，供录入时一键点选。
     *
     * @return array<int, array{model_name: string, request_count: int, local_cost: float}>
     */
    public function listChannelModels(int $channelId, Carbon $windowStart, Carbon $windowEnd): array
    {
        $rows = DB::table('logs')
            ->where('created_at', '>=', $windowStart->timestamp)
            ->where('created_at', '<', $windowEnd->timestamp)
            ->where('channel_id', $channelId)
            ->whereNotNull('model_name')
            ->where('model_name', '<>', '')
            ->groupBy('model_name')
            ->selectRaw('model_name, COUNT(*) as request_count, COALESCE(SUM(quota), 0) as total_quota')
            ->orderByDesc('total_quota')
            ->limit(30)
            ->get();

        return $rows->map(fn ($row) => [
            'model_name' => (string) $row->model_name,
            'request_count' => (int) $row->request_count,
            'local_cost' => ChannelCostRecord::localAmountFromQuota((int) $row->total_quota),
        ])->all();
    }

    /**
     * 汇总可供模型自动补全/筛选的候选模型名（台账已有模型 + 近 30 天消费模型）。
     *
     * @return array<int, string>
     */
    public function listCandidateModels(): array
    {
        $recorded = ChannelCostRecord::query()
            ->select('model_name')
            ->distinct()
            ->orderBy('model_name')
            ->pluck('model_name');

        $since = Carbon::now()->subDays(30)->timestamp;
        $until = Carbon::now()->addMinute()->timestamp;
        $recent = DB::table('logs')
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $until)
            ->whereNotNull('model_name')
            ->where('model_name', '<>', '')
            ->groupBy('model_name')
            ->selectRaw('model_name, COALESCE(SUM(quota), 0) as total_quota')
            ->orderByDesc('total_quota')
            ->limit(60)
            ->pluck('model_name');

        return $recorded->concat($recent)->unique()->values()->all();
    }

    /**
     * 列出台账中出现过的模型（供页面筛选下拉框使用）。
     *
     * @return array<int, string>
     */
    public function listRecordedModels(): array
    {
        return ChannelCostRecord::query()
            ->select('model_name')
            ->distinct()
            ->orderBy('model_name')
            ->pluck('model_name')
            ->all();
    }

    public function createRecord(
        int $channelId,
        string $modelName,
        string $queriedAtInput,
        float $upstreamRawCost,
        ?string $note = null,
        int $windowDays = ChannelCostRecord::DEFAULT_WINDOW_DAYS,
        ?float $upstreamMultiplier = null
    ): ChannelCostRecord {
        $window = $this->resolveWindow($queriedAtInput, $windowDays);
        $usage = $this->queryLocalUsage($channelId, $modelName, $window['window_start_at'], $window['window_end_at']);
        $channelName = $this->resolveChannelName($channelId);

        return DB::connection('alerts')->transaction(function () use (
            $channelId,
            $channelName,
            $modelName,
            $window,
            $upstreamRawCost,
            $upstreamMultiplier,
            $usage,
            $note
        ): ChannelCostRecord {
            if ($upstreamMultiplier !== null) {
                $multiplier = round($upstreamMultiplier, 4);
                $this->saveChannelMultiplier($channelId, $multiplier);
            } else {
                $multiplier = $this->getChannelMultiplier($channelId);
            }

            $rawCost = round($upstreamRawCost, 4);
            $effectiveUpstreamCost = ChannelCostRecord::applyUpstreamMultiplier($rawCost, $multiplier);

            return ChannelCostRecord::create([
                'channel_id' => $channelId,
                'channel_name' => $channelName,
                'model_name' => trim($modelName),
                'queried_at' => $window['queried_at'],
                'window_days' => $window['window_days'],
                'window_start_at' => $window['window_start_at'],
                'window_end_at' => $window['window_end_at'],
                'upstream_raw_cost' => $rawCost,
                'upstream_multiplier' => $multiplier,
                'upstream_cost' => $effectiveUpstreamCost,
                'source' => ChannelCostRecord::SOURCE_MANUAL,
                'local_quota' => $usage['local_quota'],
                'local_multiplier' => ChannelCostRecord::LOCAL_COST_MULTIPLIER,
                'local_cost' => $usage['local_cost'],
                'request_count' => $usage['request_count'],
                'total_tokens' => $usage['total_tokens'],
                'cache_tokens' => $usage['cache_tokens'],
                'total_input_tokens' => $usage['total_input_tokens'],
                'note' => ($note !== null && trim($note) !== '') ? Str::limit(trim($note), 500, '') : null,
            ]);
        });
    }

    /**
     * 批量导入 CSV 确认后的多模型上游消费记录。
     * 服务端重新按 [windowStart, windowEnd) 聚合我方日志，并按渠道上游倍率折算上游费用，不信任前端计算结果。
     *
     * @param  array<int, array{
     *     model_name: string,
     *     upstream_raw_cost?: float|string,
     *     upstream_cost?: float|string,
     *     upstream_request_count?: ?int,
     *     upstream_tokens?: ?int,
     *     note?: ?string
     * }>  $items
     * @return array{
     *     created: int,
     *     updated: int,
     *     skipped: int,
     *     channel_name: string,
     *     window_days: int,
     *     upstream_multiplier: float
     * }
     */
    public function importBatch(
        int $channelId,
        Carbon $windowStart,
        Carbon $windowEnd,
        array $items,
        string $duplicateMode = 'update',
        ?string $defaultNote = null,
        ?float $upstreamMultiplier = null,
        ?int $supplierBillId = null,
        ?array $supplierUsage = null
    ): array {
        // 合并映射到同一个我方模型的条目，避免重复统计我方同期消耗
        $merged = [];
        foreach ($items as $item) {
            $model = trim((string) ($item['model_name'] ?? ''));
            if ($model === '') {
                continue;
            }
            $rawCost = (isset($item['upstream_raw_cost']) && $item['upstream_raw_cost'] !== '')
                ? (float) $item['upstream_raw_cost']
                : (float) ($item['upstream_cost'] ?? 0);
            $reqCount = isset($item['upstream_request_count']) && $item['upstream_request_count'] !== ''
                ? max(0, (int) $item['upstream_request_count'])
                : null;
            $tokens = isset($item['upstream_tokens']) && $item['upstream_tokens'] !== ''
                ? max(0, (int) $item['upstream_tokens'])
                : null;
            $itemNote = isset($item['note']) && trim((string) $item['note']) !== ''
                ? trim((string) $item['note'])
                : null;

            if (!isset($merged[$model])) {
                $merged[$model] = [
                    'model_name' => $model,
                    'upstream_raw_cost' => $rawCost,
                    'upstream_request_count' => $reqCount,
                    'upstream_tokens' => $tokens,
                    'notes' => $itemNote !== null ? [$itemNote] : [],
                ];
            } else {
                $merged[$model]['upstream_raw_cost'] += $rawCost;
                if ($reqCount !== null) {
                    $merged[$model]['upstream_request_count'] = ($merged[$model]['upstream_request_count'] ?? 0) + $reqCount;
                }
                if ($tokens !== null) {
                    $merged[$model]['upstream_tokens'] = ($merged[$model]['upstream_tokens'] ?? 0) + $tokens;
                }
                if ($itemNote !== null && !in_array($itemNote, $merged[$model]['notes'], true)) {
                    $merged[$model]['notes'][] = $itemNote;
                }
            }
        }

        if ($merged === []) {
            throw new InvalidArgumentException('请至少选择一条有效的模型记录进行导入。');
        }

        $modelNames = array_keys($merged);
        $usageByModel = $supplierUsage ?? $this->queryLocalUsageByModels($channelId, $modelNames, $windowStart, $windowEnd);
        $channelName = $this->resolveChannelName($channelId);
        $windowDays = max(1, (int) ceil($windowStart->diffInSeconds($windowEnd) / 86400));
        $queriedAt = $windowEnd->copy();
        $cleanDefaultNote = ($defaultNote !== null && trim($defaultNote) !== '')
            ? Str::limit(trim($defaultNote), 500, '')
            : null;

        $stats = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'channel_name' => $channelName,
            'window_days' => $windowDays,
            'upstream_multiplier' => ChannelCostMultiplier::DEFAULT_MULTIPLIER,
        ];

        DB::connection('alerts')->transaction(function () use (
            $merged,
            $usageByModel,
            $channelId,
            $channelName,
            $queriedAt,
            $windowDays,
            $windowStart,
            $windowEnd,
            $duplicateMode,
            $supplierBillId,
            $cleanDefaultNote,
            $upstreamMultiplier,
            &$stats
        ): void {
            if ($upstreamMultiplier !== null) {
                $multiplier = round($upstreamMultiplier, 4);
                $this->saveChannelMultiplier($channelId, $multiplier);
            } else {
                $multiplier = $this->getChannelMultiplier($channelId);
            }
            $stats['upstream_multiplier'] = $multiplier;

            $existingMap = $duplicateMode === 'create'
                ? []
                : $this->findExistingWindowRecordMap($channelId, array_keys($merged), $windowStart, $windowEnd);

            $precision = $supplierBillId === null ? 4 : ChannelCostRecord::BILL_PRECISION;
            foreach ($merged as $model => $entry) {
                $usage = $usageByModel[$model] ?? $this->formatUsageRow(null);
                $noteText = $entry['notes'] !== []
                    ? Str::limit(implode('；', $entry['notes']), 500, '')
                    : $cleanDefaultNote;
                $rawCost = round($entry['upstream_raw_cost'], $precision);
                $effectiveUpstreamCost = ChannelCostRecord::applyUpstreamMultiplier($rawCost, $multiplier, $precision);

                $payload = [
                    'supplier_bill_id' => $supplierBillId,
                    'channel_id' => $channelId,
                    'channel_name' => $channelName,
                    'model_name' => $model,
                    'queried_at' => $queriedAt,
                    'window_days' => $windowDays,
                    'window_start_at' => $windowStart,
                    'window_end_at' => $windowEnd,
                    'upstream_raw_cost' => $rawCost,
                    'upstream_multiplier' => $multiplier,
                    'upstream_cost' => $effectiveUpstreamCost,
                    'source' => ChannelCostRecord::SOURCE_CSV,
                    'upstream_request_count' => $entry['upstream_request_count'],
                    'upstream_tokens' => $entry['upstream_tokens'],
                    'local_quota' => $usage['local_quota'],
                    'local_multiplier' => ChannelCostRecord::LOCAL_COST_MULTIPLIER,
                    'local_cost' => $usage['local_cost'],
                    'request_count' => $usage['request_count'],
                    'total_tokens' => $usage['total_tokens'],
                    'cache_tokens' => $usage['cache_tokens'],
                    'total_input_tokens' => $usage['total_input_tokens'],
                    'note' => $noteText,
                ];

                if (isset($existingMap[$model])) {
                    if ($duplicateMode === 'skip') {
                        $stats['skipped']++;
                        continue;
                    }
                    $existing = ChannelCostRecord::find($existingMap[$model]);
                    if ($existing) {
                        $existing->fill($payload);
                        $existing->save();
                        $stats['updated']++;
                        continue;
                    }
                }

                ChannelCostRecord::create($payload);
                $stats['created']++;
            }
        });

        return $stats;
    }

    public function recalculateRecord(ChannelCostRecord $record): ChannelCostRecord
    {
        $usage = $this->queryLocalUsage(
            (int) $record->channel_id,
            (string) $record->model_name,
            $record->window_start_at,
            $record->window_end_at
        );

        $latestName = DB::table('channels')->where('id', $record->channel_id)->value('name');
        if (is_string($latestName) && trim($latestName) !== '') {
            $record->channel_name = Str::limit(trim($latestName), 255, '');
        }

        $currentMultiplier = $this->getChannelMultiplier((int) $record->channel_id);
        $rawUpstream = $record->upstream_raw_cost !== null
            ? (float) $record->upstream_raw_cost
            : (float) $record->upstream_cost;
        $precision = $record->supplier_bill_id === null ? 4 : ChannelCostRecord::BILL_PRECISION;
        $effectiveUpstream = ChannelCostRecord::applyUpstreamMultiplier($rawUpstream, $currentMultiplier, $precision);

        $record->fill([
            'upstream_raw_cost' => round($rawUpstream, $precision),
            'upstream_multiplier' => $currentMultiplier,
            'upstream_cost' => $effectiveUpstream,
            'local_quota' => $usage['local_quota'],
            'local_multiplier' => ChannelCostRecord::LOCAL_COST_MULTIPLIER,
            'local_cost' => $usage['local_cost'],
            'request_count' => $usage['request_count'],
            'total_tokens' => $usage['total_tokens'],
            'cache_tokens' => $usage['cache_tokens'],
            'total_input_tokens' => $usage['total_input_tokens'],
        ]);
        $record->save();

        return $record;
    }

    /**
     * 构建「同模型跨渠道最新成本对比」与汇总 KPI。
     * 每个 (channel_id, model_name) 组合取最近一次录入的 7 天快照参与横向对比。
     *
     * @return array{
     *     rows: array<int, array<string, mixed>>,
     *     summary: array<string, mixed>
     * }
     */
    public function buildComparisonBoard(?int $channelId = null, ?string $modelName = null): array
    {
        $records = ChannelCostRecord::query()
            ->when($channelId !== null, fn ($q) => $q->where('channel_id', $channelId))
            ->when($modelName !== null && $modelName !== '', fn ($q) => $q->where('model_name', $modelName))
            ->orderByDesc('queried_at')
            ->orderByDesc('id')
            ->get();

        $latestByPair = [];
        foreach ($records as $record) {
            $pairKey = $record->channel_id . '|' . $record->model_name;
            if (!isset($latestByPair[$pairKey])) {
                $latestByPair[$pairKey] = $record;
            }
        }

        $channelNameMap = $this->channelNameMap(array_values(array_unique(
            array_map(fn (ChannelCostRecord $r) => (int) $r->channel_id, $latestByPair)
        )));

        $rows = [];
        foreach ($latestByPair as $record) {
            $metrics = $record->metrics();
            $rows[] = [
                'record' => $record,
                'channel_id' => (int) $record->channel_id,
                'channel_name' => $channelNameMap[$record->channel_id] ?? $record->channel_name,
                'model_name' => $record->model_name,
                'queried_at' => $record->queried_at,
                'window_start_at' => $record->window_start_at,
                'window_end_at' => $record->window_end_at,
                'window_days' => (int) $record->window_days,
                'local_cost' => (float) $record->local_cost,
                'local_multiplier' => (float) ($record->local_multiplier ?: 1.0),
                'upstream_raw_cost' => $record->upstream_raw_cost !== null ? (float) $record->upstream_raw_cost : null,
                'upstream_multiplier' => (float) ($record->upstream_multiplier ?? 1.0),
                'upstream_cost' => (float) $record->upstream_cost,
                'request_count' => (int) $record->request_count,
                'total_tokens' => (int) $record->total_tokens,
                'metrics' => $metrics,
                'is_lowest_unit_cost' => false,
                'is_highest_profit_rate' => false,
                'model_channel_count' => 1,
            ];
        }

        // 先按模型名分组排序，同模型内按上游单位成本从低到高（无单位成本排后），其次按利润率从高到低
        usort($rows, function (array $a, array $b): int {
            $modelCmp = strcmp($a['model_name'], $b['model_name']);
            if ($modelCmp !== 0) {
                return $modelCmp;
            }
            $aUnit = $a['metrics']['upstream_unit_cost'];
            $bUnit = $b['metrics']['upstream_unit_cost'];
            if ($aUnit !== null && $bUnit !== null && $aUnit !== $bUnit) {
                return $aUnit <=> $bUnit;
            }
            if ($aUnit !== null xor $bUnit !== null) {
                return $aUnit !== null ? -1 : 1;
            }
            $aRate = $a['metrics']['profit_rate'];
            $bRate = $b['metrics']['profit_rate'];
            if ($aRate !== null && $bRate !== null && $aRate !== $bRate) {
                return $bRate <=> $aRate;
            }

            return $a['channel_id'] <=> $b['channel_id'];
        });

        // 标记同模型（≥2 个渠道）中上游单位成本最低和利润率最高的渠道
        $byModelIndices = [];
        foreach ($rows as $idx => $row) {
            $byModelIndices[$row['model_name']][] = $idx;
        }
        foreach ($byModelIndices as $indices) {
            $count = count($indices);
            foreach ($indices as $idx) {
                $rows[$idx]['model_channel_count'] = $count;
            }
            if ($count < 2) {
                continue;
            }

            $minUnit = null;
            $maxProfitRate = null;
            foreach ($indices as $idx) {
                $unit = $rows[$idx]['metrics']['upstream_unit_cost'];
                if ($unit !== null && ($minUnit === null || $unit < $minUnit)) {
                    $minUnit = $unit;
                }
                $rate = $rows[$idx]['metrics']['profit_rate'];
                if ($rate !== null && ($maxProfitRate === null || $rate > $maxProfitRate)) {
                    $maxProfitRate = $rate;
                }
            }
            foreach ($indices as $idx) {
                if ($minUnit !== null && $rows[$idx]['metrics']['upstream_unit_cost'] === $minUnit) {
                    $rows[$idx]['is_lowest_unit_cost'] = true;
                }
                if ($maxProfitRate !== null && $rows[$idx]['metrics']['profit_rate'] === $maxProfitRate) {
                    $rows[$idx]['is_highest_profit_rate'] = true;
                }
            }
        }

        $totalLocalCost = 0.0;
        $totalUpstreamCost = 0.0;
        $totalTokens = 0;
        $totalCacheTokens = 0;
        $totalInputTokens = 0;
        foreach ($rows as $row) {
            $totalLocalCost += $row['local_cost'];
            $totalUpstreamCost += $row['upstream_cost'];
            $totalTokens += $row['total_tokens'];
            $totalCacheTokens += (int) $row['record']->cache_tokens;
            $totalInputTokens += (int) $row['record']->total_input_tokens;
        }

        $summaryMetrics = ChannelCostRecord::calculateMetrics(
            round($totalLocalCost, 4),
            round($totalUpstreamCost, 4),
            $totalTokens,
            $totalCacheTokens,
            $totalInputTokens
        );

        return [
            'rows' => $rows,
            'summary' => [
                'pair_count' => count($rows),
                'record_count' => $records->count(),
                'total_local_cost' => round($totalLocalCost, 4),
                'total_upstream_cost' => round($totalUpstreamCost, 4),
                'total_tokens' => $totalTokens,
                'profit' => $summaryMetrics['profit'],
                'profit_rate' => $summaryMetrics['profit_rate'],
                'cost_ratio' => $summaryMetrics['cost_ratio'],
                'local_unit_cost' => $summaryMetrics['local_unit_cost'],
                'upstream_unit_cost' => $summaryMetrics['upstream_unit_cost'],
            ],
        ];
    }

    /**
     * 构建历史利润比例与上游单位成本趋势数据，供 Chart.js 绘制。
     *
     * @return array{
     *     labels: array<int, string>,
     *     series: array<int, array{
     *         label: string,
     *         profit_rates: array<int, ?float>,
     *         upstream_unit_costs: array<int, ?float>,
     *         local_unit_costs: array<int, ?float>,
     *         local_costs: array<int, ?float>,
     *         upstream_costs: array<int, ?float>
     *     }>
     * }
     */
    public function buildTrendSeries(?int $channelId = null, ?string $modelName = null): array
    {
        $records = ChannelCostRecord::query()
            ->when($channelId !== null, fn ($q) => $q->where('channel_id', $channelId))
            ->when($modelName !== null && $modelName !== '', fn ($q) => $q->where('model_name', $modelName))
            ->orderBy('queried_at')
            ->orderBy('id')
            ->get();

        if ($records->isEmpty()) {
            return ['labels' => [], 'series' => []];
        }

        $channelNameMap = $this->channelNameMap($records->pluck('channel_id')->unique()->values()->all());

        // 若全部记录时间都在同一天的固定边界（00:00:00 或 23:59:59），横轴只显示日期更简洁
        $allDateOnly = $records->every(function (ChannelCostRecord $r): bool {
            $t = $r->queried_at->format('H:i:s');

            return $t === '00:00:00' || $t === '23:59:59';
        });
        $labelFormat = $allDateOnly ? 'Y-m-d' : 'Y-m-d H:i';

        $labels = [];
        $labelIndex = [];
        foreach ($records as $record) {
            $label = $record->queried_at->format($labelFormat);
            if (!isset($labelIndex[$label])) {
                $labelIndex[$label] = count($labels);
                $labels[] = $label;
            }
        }

        $singleModel = $modelName !== null && $modelName !== '';
        $grouped = [];
        $lastTimeByKey = [];
        foreach ($records as $record) {
            $chName = $channelNameMap[$record->channel_id] ?? $record->channel_name;
            $key = $record->channel_id . '|' . $record->model_name;
            $seriesLabel = $singleModel
                ? "{$chName} (#{$record->channel_id})"
                : "{$chName} · {$record->model_name}";

            if (!isset($grouped[$key])) {
                $empty = array_fill(0, count($labels), null);
                $grouped[$key] = [
                    'label' => $seriesLabel,
                    'profit_rates' => $empty,
                    'upstream_unit_costs' => $empty,
                    'local_unit_costs' => $empty,
                    'local_costs' => $empty,
                    'upstream_costs' => $empty,
                ];
            }

            $idx = $labelIndex[$record->queried_at->format($labelFormat)];
            $metrics = $record->metrics();
            $grouped[$key]['profit_rates'][$idx] = $metrics['profit_rate'];
            $grouped[$key]['upstream_unit_costs'][$idx] = $metrics['upstream_unit_cost'];
            $grouped[$key]['local_unit_costs'][$idx] = $metrics['local_unit_cost'];
            $grouped[$key]['local_costs'][$idx] = round((float) $record->local_cost, 4);
            $grouped[$key]['upstream_costs'][$idx] = round((float) $record->upstream_cost, 4);
            $lastTimeByKey[$key] = $record->queried_at->timestamp;
        }

        // 未指定模型时最多展示最近活跃的 8 条曲线，避免图例过密
        if (!$singleModel && count($grouped) > 8) {
            arsort($lastTimeByKey);
            $topKeys = array_slice(array_keys($lastTimeByKey), 0, 8);
            $filtered = [];
            foreach ($topKeys as $k) {
                $filtered[$k] = $grouped[$k];
            }
            $grouped = $filtered;
        }

        return [
            'labels' => $labels,
            'series' => array_values($grouped),
        ];
    }

    /**
     * @param  array<int, int>  $channelIds
     * @return array<int, string>
     */
    private function channelNameMap(array $channelIds): array
    {
        if ($channelIds === []) {
            return [];
        }

        return DB::table('channels')
            ->whereIn('id', $channelIds)
            ->pluck('name', 'id')
            ->map(fn ($name) => trim((string) $name))
            ->filter(fn ($name) => $name !== '')
            ->all();
    }
}
