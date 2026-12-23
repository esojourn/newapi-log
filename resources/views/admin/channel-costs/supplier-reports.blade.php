@if ($supplierReports)
    <section id="supplier-reports" class="bg-white rounded-lg shadow p-5 space-y-4" aria-labelledby="supplier-report-heading">
        <div>
            <h2 class="text-lg font-semibold" id="supplier-report-heading">供应商利润汇总</h2>
            <p class="text-xs text-gray-500 mt-1">默认展示各供应商结束时间最近的一张账单。请核对统计窗口后比较。未分配费用按账单金额计入上游花费，分配完成前暂不计算整单毛利。</p>
        </div>
        @foreach ($suppliers as $supplier)
            @continue(!isset($supplierReports[$supplier->id]))
            @php
                $report = $supplierReports[$supplier->id];
                $bill = $report['bill'];
                $totals = $report['totals'];
            @endphp
            <article id="supplier-report-{{ $supplier->id }}" class="border alz-divider rounded-lg text-sm">
                <div class="px-4 py-3 alz-thead flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <span class="font-semibold">{{ $supplier->name }}</span>
                        <span class="text-xs ml-2">{{ count($report['channels']) }} 个渠道 · {{ $bill->records->count() }} 组</span>
                    </div>
                    <select class="alz-input text-xs max-w-full" aria-label="选择 {{ $supplier->name }} 账单"
                            onchange="location.href = this.value">
                        @foreach ($report['history'] as $entry)
                            <option value="{{ route('admin.channel-costs', ['bill_id' => $entry->id]) }}#supplier-report-{{ $supplier->id }}"
                                    {{ $bill->id === $entry->id ? 'selected' : '' }}>
                                {{ $entry->window_start_at->format('Y-m-d H:i') }} 至 {{ $entry->window_end_at->format('Y-m-d H:i') }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="grid grid-cols-2 md:grid-cols-5 gap-4 p-4">
                    @foreach (['upstream' => '上游花费', 'pending' => '其中未分配', 'local' => '已分配本站收入', 'profit' => '毛利', 'profit_rate' => '毛利率'] as $key => $label)
                        <div>
                            <div class="text-xs text-gray-500">{{ $label }}</div>
                            <div class="font-semibold mt-1 {{ $totals[$key] < 0 ? 'text-red-600' : '' }}">
                                {{ $totals[$key] === null ? '—' : ($key === 'profit_rate' ? number_format($totals[$key], 2) . '%' : '$' . number_format($totals[$key], 4)) }}
                            </div>
                        </div>
                    @endforeach
                </div>
                <details class="px-4 pb-3" @if ($bill->unassigned || (int) request('bill_id') === $bill->id) open @endif>
                    <summary class="cursor-pointer alz-link text-xs">查看渠道、模型和账单明细</summary>
                    @if ($bill->unassigned)
                        <div class="bg-yellow-50 text-yellow-900 text-xs p-3 mt-3 rounded space-y-1">
                            <div class="font-medium">仅计入供应商 · {{ count($bill->unassigned) }} 组待分配</div>
                            @foreach ($bill->unassigned as $item)
                                <p class="break-words">{{ $item['key'] ?: '无 Key 名称' }} · {{ $item['model'] }} · {{ number_format($item['requests']) }} 次 · ${{ number_format($item['cost'], 6) }}</p>
                            @endforeach
                        </div>
                    @endif
                    @if ($report['channels']->isNotEmpty())
                        <div class="overflow-x-auto mt-3">
                            <table class="text-xs w-full text-right whitespace-nowrap">
                                <thead class="text-gray-500">
                                    <tr>
                                        <th class="p-2 text-left">渠道 / 模型</th><th class="p-2">上游花费</th>
                                        <th class="p-2">本站收入</th><th class="p-2">毛利</th><th class="p-2">毛利率</th>
                                    </tr>
                                </thead>
                                @foreach ($report['channels'] as $channelId => $group)
                                    <tbody class="divide-y alz-divider">
                                        @php $sub = $group['totals']; @endphp
                                        <tr class="bg-gray-50 font-semibold">
                                            <td class="text-left p-2"><a class="alz-link" href="{{ route('admin.channel-costs', ['channel_id' => $channelId]) }}">{{ $group['name'] }} #{{ $channelId }}</a></td>
                                            <td class="p-2">${{ number_format($sub['upstream'], 4) }}</td>
                                            <td class="p-2">${{ number_format($sub['local'], 4) }}</td>
                                            <td class="p-2">${{ number_format($sub['profit'], 4) }}</td>
                                            <td class="p-2">{{ $sub['profit_rate'] === null ? '—' : $sub['profit_rate'] . '%' }}</td>
                                        </tr>
                                        @foreach ($group['records'] as $item)
                                            @php $metrics = $item->metrics(); @endphp
                                            <tr class="alz-tr">
                                                <td class="p-2 pl-6 text-left"><a class="alz-link" href="{{ route('admin.channel-costs', ['model_name' => $item->model_name]) }}#compare-heading">{{ $item->model_name }}</a></td>
                                                <td class="p-2">${{ number_format($item->upstream_cost, 4) }}</td>
                                                <td class="p-2">${{ number_format($item->local_cost, 4) }}</td>
                                                <td class="p-2">${{ number_format($metrics['profit'], 4) }}</td>
                                                <td class="p-2">{{ $metrics['profit_rate'] === null ? '—' : $metrics['profit_rate'] . '%' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                @endforeach
                            </table>
                        </div>
                    @endif
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <span class="text-gray-500 break-all">{{ $bill->file_name }}</span>
                        <form method="POST" action="{{ route('admin.channel-costs.bills.destroy', $bill) }}"
                              onsubmit="return confirm('删除此账单及其所有关联渠道记录？此操作无法撤销。')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">删除整单</button>
                        </form>
                    </div>
                </details>
            </article>
        @endforeach
    </section>
@endif
