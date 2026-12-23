<?php

namespace App\Services;

use App\Models\ChannelCostBill;
use App\Models\ChannelCostRecord;
use App\Models\ChannelCostSupplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SupplierCostService
{
    public function __construct(private ChannelCostService $costs)
    {
    }

    /** 仅保存前缀匹配之外的例外。以后新建的同前缀渠道会自动加入。 */
    public function configure(array $data): ChannelCostSupplier
    {
        $supplier = isset($data['id']) ? ChannelCostSupplier::findOrFail($data['id']) : new ChannelCostSupplier();
        $prefix = Str::lower($data['prefix']);
        $channels = collect($this->costs->listChannels())->where('deleted', false);
        $selected = array_map('intval', $data['channel_ids']);
        if (array_diff($selected, $channels->pluck('id')->all())) {
            throw new InvalidArgumentException('部分渠道已不存在，请刷新后重试。');
        }

        $matched = $channels->filter(fn ($ch) => Str::startsWith(Str::lower($ch['name']), $prefix))->pluck('id')->all();
        foreach (ChannelCostSupplier::all() as $other) {
            if ($other->is($supplier)) {
                continue;
            }
            if ($other->prefix === $prefix || Str::lower($other->name) === Str::lower($data['name'])) {
                throw new InvalidArgumentException('供应商名称或前缀已被使用。');
            }
            $overlap = array_intersect($selected, $other->channelIds($channels->all()));
            if ($overlap) {
                throw new InvalidArgumentException('渠道 #' . implode('、#', $overlap) . " 已归属 {$other->name}，请先取消重复选择。");
            }
        }

        $supplier->fill([
            'name' => $data['name'],
            'prefix' => $prefix,
            'included_ids' => array_values(array_diff($selected, $matched)),
            'excluded_ids' => array_values(array_diff($matched, $selected)),
        ])->save();

        return $supplier;
    }

    private function channels(ChannelCostSupplier $supplier): array
    {
        $channels = $this->costs->listChannels();
        $ids = $supplier->channelIds($channels);

        return collect($channels)->keyBy('id')->only($ids)->all();
    }

    private function mappingKey(string $key, string $model = ''): string
    {
        return json_encode([$key, $model], JSON_THROW_ON_ERROR);
    }

    private function existingBill(ChannelCostSupplier $supplier, array $window): ?ChannelCostBill
    {
        return ChannelCostBill::where('supplier_id', $supplier->id)
            ->where('window_start_at', $window['window_start_at'])
            ->where('window_end_at', $window['window_end_at'])
            ->first();
    }

    public function preview(ChannelCostSupplier $supplier, array $parsed, array $window): array
    {
        $channels = $this->channels($supplier);
        // 一次查询全部候选渠道。保留完整模型列表，供用户修改本站模型名后即时核对。
        $rows = DB::table('logs')
            ->whereIn('channel_id', array_keys($channels))
            ->where('created_at', '>=', $window['window_start_at']->timestamp)
            ->where('created_at', '<', $window['window_end_at']->timestamp)
            ->groupBy('channel_id', 'model_name')
            ->selectRaw('channel_id, model_name, COUNT(*) AS requests, SUM(quota) AS quota')
            ->get();

        $usage = [];
        $active = [];
        foreach ($rows as $row) {
            $active[$row->model_name][] = (int) $row->channel_id;
            $usage[] = [
                'channel_id' => (int) $row->channel_id,
                'model' => $row->model_name,
                'requests' => (int) $row->requests,
                'local_cost' => ChannelCostRecord::localAmountFromQuota((int) $row->quota),
            ];
        }

        $namedChannels = [];
        foreach ($channels as $id => $channel) {
            $namedChannels[$channel['name']][] = $id;
        }
        $rules = $supplier->mappings ?? [];
        foreach ($parsed['groups'] as &$group) {
            $key = $group['api_key'];
            $model = $group['csv_model'];
            $default = $rules[$this->mappingKey($key)] ?? null;
            $saved = $rules[$this->mappingKey($key, $model)] ?? $default;
            $names = $namedChannels[$key] ?? [];
            $group['target_model'] = $saved['target_model'] ?? $model;
            $group['channel_id'] = null;
            $group['key_channel_id'] = isset($channels[$default['channel_id'] ?? 0]) ? $default['channel_id'] : null;
            $group['match'] = '待分配';
            if ($saved) {
                if ($saved['channel_id'] === null) {
                    $group['match'] = '已记住仅计供应商';
                } elseif (isset($channels[$saved['channel_id']])) {
                    $group['channel_id'] = $saved['channel_id'];
                    $group['match'] = '已记住';
                } else {
                    $group['match'] = '原渠道已失效';
                }
            } elseif (count($names) === 1) {
                $group['channel_id'] = $names[0];
                $group['match'] = '同名匹配';
            } elseif (count($active[$model] ?? []) === 1) {
                $group['suggested_id'] = $active[$model][0];
                $group['match'] = '同期唯一';
            }
        }
        unset($group);

        return [
            'parsed' => $parsed,
            'channels' => array_values($channels),
            'usage' => $usage,
            'existing_bill_id' => $this->existingBill($supplier, $window)?->id,
        ];
    }

    /**
     * 金额、次数和 Tokens 均来自重新解析的原文件。用户只指定归属和本站模型。
     * 每个供应商的同一窗口是一张完整账单，重新分配后也不会遗留旧渠道的费用。
     */
    public function import(ChannelCostSupplier $supplier, array $parsed, array $window, array $data): ChannelCostBill
    {
        $channels = $this->channels($supplier);
        $rules = $supplier->mappings ?? [];
        $items = [];
        $models = [];
        $unassigned = [];
        $choices = $data['choices'];
        if (count($choices) !== count($parsed['groups'])) {
            throw new InvalidArgumentException('账单分组已改变，请重新解析。');
        }
        foreach ($parsed['groups'] as $index => $group) {
            $choice = $choices[$index] ?? [];
            $key = $group['api_key'];
            $model = $group['csv_model'];
            if (($choice['key'] ?? '') !== $key || ($choice['model'] ?? '') !== $model) {
                throw new InvalidArgumentException('账单分组与预览不一致，请重新解析。');
            }

            $id = (int) ($choice['channel_id'] ?? 0);
            $defaultId = (int) ($choice['key_channel_id'] ?? 0);
            if (($id && !isset($channels[$id])) || ($defaultId && !isset($channels[$defaultId]))) {
                throw new InvalidArgumentException('所选渠道不在当前供应商范围内，请重新解析。');
            }
            $target = trim($choice['target_model']);
            if ($target === '') {
                throw new InvalidArgumentException('请填写本站模型名。');
            }
            if ($data['remember'] && $key !== '') {
                if ($defaultId) {
                    $rules[$this->mappingKey($key)] = ['channel_id' => $defaultId];
                } else {
                    unset($rules[$this->mappingKey($key)]);
                }
                // 只为跨渠道或改名的模型保存例外，整个 Key 改绑时其余模型随之迁移。
                $pair = $this->mappingKey($key, $model);
                if ($id && $id === $defaultId && $model === $target) {
                    unset($rules[$pair]);
                } else {
                    $rules[$pair] = ['channel_id' => $id ?: null, 'target_model' => $target];
                }
            }

            if (!$id) {
                $unassigned[] = [
                    'key' => $key,
                    'model' => $model,
                    'requests' => $group['request_count'],
                    'cost' => $group['billed_cost'],
                ];
                continue;
            }

            if (isset($choice['multiplier']) && (float) $choice['multiplier'] !== $channels[$id]['upstream_multiplier']) {
                throw new InvalidArgumentException('渠道采购倍率已更改，请重新核对本站日志。');
            }
            $models[] = $target;
            $items[$id][] = [
                'model_name' => $target,
                'upstream_raw_cost' => $group['billed_cost'],
                'upstream_request_count' => $group['request_count'],
                'upstream_tokens' => $group['upstream_tokens'],
            ];
        }

        $usage = $this->costs->queryUsageByChannelAndModel(
            array_keys($items), array_unique($models), $window['window_start_at'], $window['window_end_at']
        );

        return DB::connection('alerts')->transaction(function () use (
            $supplier, $window, $parsed, $data, $items, $unassigned, $rules, $usage
        ) {
            $existing = $this->existingBill($supplier, $window);
            if ((int) $existing?->id !== (int) ($data['replace_bill_id'] ?? 0)) {
                throw new InvalidArgumentException('该窗口的账单已变化，请重新解析并确认是否替换。');
            }
            if ($existing) {
                $existing->records()->delete();
                $existing->delete();
            }
            $bill = ChannelCostBill::create([
                'supplier_id' => $supplier->id,
                'window_start_at' => $window['window_start_at'],
                'window_end_at' => $window['window_end_at'],
                'file_name' => $parsed['file_name'],
                'unassigned' => $unassigned,
            ]);
            foreach ($items as $channelId => $groups) {
                $this->costs->importBatch(
                    $channelId, $window['window_start_at'], $window['window_end_at'], $groups,
                    duplicateMode: 'create',
                    defaultNote: $data['note'] ?? "供应商账单 · {$supplier->name} · {$parsed['file_name']}",
                    supplierBillId: $bill->id,
                    supplierUsage: $usage[$channelId] ?? []
                );
            }
            if ($data['remember']) {
                $supplier->mappings = $rules;
                $supplier->save();
            }

            return $bill;
        });
    }

    /** 每个供应商默认只展示最近一张账单，避免累加重叠窗口或混用不同时间的模型快照。 */
    public function reports(?int $selectedBillId): array
    {
        $history = ChannelCostBill::orderByDesc('window_end_at')->orderByDesc('id')
            ->get(['id', 'supplier_id', 'window_start_at', 'window_end_at'])->groupBy('supplier_id');
        $ids = $history->map(fn ($bills) => ($bills->firstWhere('id', $selectedBillId) ?? $bills->first())->id);
        $bills = ChannelCostBill::with('records')->whereIn('id', $ids->values())->get();
        $reports = [];
        foreach ($bills as $bill) {
            $channels = $bill->records->groupBy('channel_id');
            $reports[$bill->supplier_id] = [
                'bill' => $bill,
                'history' => $history[$bill->supplier_id],
                'totals' => $this->totals($bill->records, $bill->unassigned),
                'channels' => $channels->map(fn ($records) => [
                    'name' => $records->first()->channel_name,
                    'totals' => $this->totals($records),
                    'records' => $records,
                ]),
            ];
        }

        return $reports;
    }

    private function totals(Collection $records, array $unassigned = []): array
    {
        $local = round($records->sum('local_cost'), 4);
        $pending = array_sum(array_column($unassigned, 'cost'));
        $upstream = round($records->sum('upstream_cost') + $pending, 4);
        $metrics = ChannelCostRecord::calculateMetrics($local, $upstream, 0);

        return [
            'local' => $local,
            'upstream' => $upstream,
            'pending' => round($pending, 4),
            'profit' => $unassigned ? null : $metrics['profit'],
            'profit_rate' => $unassigned ? null : $metrics['profit_rate'],
        ];
    }
}
