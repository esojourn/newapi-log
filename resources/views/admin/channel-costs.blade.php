<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>渠道成本对比 - API Log</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <style>
        body { background-color: #E7F8FF; }
        .alz-nav { background: white; border-bottom: 2px solid #1D93AB; box-shadow: 0 1px 3px rgba(29,147,171,0.1); }
        .alz-link { color: #1D93AB; }
        .alz-link:hover { color: #0f5a6b; }
        .alz-btn { background: #1D93AB; color: white; padding: .5rem 1.25rem; border-radius: .375rem; font-size: .875rem; }
        .alz-btn:hover { background: #177b8f; }
        .alz-btn-active { background-color: #1D93AB !important; color: white !important; border-color: #1D93AB !important; }
        .alz-btn-day:hover { background-color: #e8f7fc !important; }
        .alz-input { padding: .5rem .65rem; border: 1px solid #d1d5db; border-radius: .375rem; background: white; min-width: 0; }
        .alz-input:focus { outline: none; box-shadow: 0 0 0 2px #1D93AB; border-color: transparent; }
        .alz-thead { background: #f0fafc; color: #0f5a6b; }
        .alz-tr:hover { background: #f5fbfd; }
        .alz-divider { border-color: #d0eff5; }
    </style>
</head>
<body class="min-h-screen text-gray-800">
    {{-- 顶部导航 --}}
    <nav class="alz-nav" aria-label="管理员导航">
        <div class="max-w-7xl mx-auto px-4 py-3 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <a href="{{ route('admin.dashboard') }}" class="text-gray-500 hover:text-gray-700" title="返回仪表盘">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                    </svg>
                </a>
                <h1 class="text-xl font-bold">渠道成本对比</h1>
            </div>
            <div class="flex items-center gap-4 text-sm">
                <a href="{{ route('admin.dashboard') }}" class="text-gray-500 hover:text-gray-700">统计仪表盘</a>
                <a href="{{ route('admin.alerts') }}" class="text-gray-500 hover:text-gray-700">预警通知</a>
                <a href="{{ route('admin.channel-recovery') }}" class="text-gray-500 hover:text-gray-700">渠道恢复</a>
                <form method="POST" action="{{ route('admin.logout') }}" class="inline">
                    @csrf
                    <button type="submit" class="text-gray-500 hover:text-red-600">登出</button>
                </form>
            </div>
        </div>
    </nav>

    <main class="max-w-7xl mx-auto px-4 py-6 space-y-6">
        @if (session('status'))
            <div role="status" class="bg-green-50 text-green-800 p-4 rounded-lg text-sm">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div role="alert" class="bg-red-50 text-red-700 p-4 rounded-lg text-sm space-y-1">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        {{-- 总览 KPI 卡片（基于当前筛选下各渠道×模型的最新一次快照） --}}
        <section class="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-5 gap-4" aria-label="成本对比总览">
            <div class="bg-white rounded-lg shadow p-5">
                <div class="text-sm text-gray-500">已分配渠道 × 模型</div>
                <div class="text-2xl font-bold text-gray-800 mt-1">{{ number_format($summary['pair_count']) }} 组</div>
                <div class="text-xs text-gray-400 mt-1">累计录入 {{ number_format($summary['record_count']) }} 条台账</div>
            </div>
            <div class="bg-white rounded-lg shadow p-5">
                <div class="text-sm text-gray-500">
                    渠道快照我方消耗
                    <span class="ml-1 px-1.5 py-0.5 text-xs rounded bg-blue-50 text-blue-700 font-medium">×{{ rtrim(rtrim(number_format($localCostMultiplier, 4, '.', ''), '0'), '.') }}</span>
                </div>
                <div class="text-2xl font-bold text-gray-800 mt-1">${{ number_format($summary['total_local_cost'], 4) }}</div>
                <div class="text-xs text-gray-400 mt-1">
                    单位成本 {{ $summary['local_unit_cost'] === null ? '-' : '$' . number_format($summary['local_unit_cost'], 4) . '/1M' }}
                </div>
            </div>
            <div class="bg-white rounded-lg shadow p-5">
                <div class="text-sm text-gray-500">渠道快照上游花费</div>
                <div class="text-2xl font-bold text-gray-800 mt-1">${{ number_format($summary['total_upstream_cost'], 4) }}</div>
                <div class="text-xs text-gray-400 mt-1">
                    单位成本 {{ $summary['upstream_unit_cost'] === null ? '-' : '$' . number_format($summary['upstream_unit_cost'], 4) . '/1M' }}
                </div>
            </div>
            <div class="bg-white rounded-lg shadow p-5">
                <div class="text-sm text-gray-500">综合毛利</div>
                <div class="text-2xl font-bold mt-1 {{ $summary['profit'] < 0 ? 'text-red-600' : 'text-green-600' }}">
                    {{ $summary['profit'] < 0 ? '-$' . number_format(abs($summary['profit']), 4) : '$' . number_format($summary['profit'], 4) }}
                </div>
                <div class="text-xs text-gray-400 mt-1">我方消耗 − 上游花费</div>
            </div>
            <div class="bg-white rounded-lg shadow p-5" title="利润比例 = (我方消耗 - 上游花费) / 我方消耗">
                <div class="text-sm text-gray-500">综合利润比例</div>
                <div class="text-2xl font-bold mt-1 {{ $summary['profit_rate'] !== null && $summary['profit_rate'] < 0 ? 'text-red-600' : '' }}"
                     @if ($summary['profit_rate'] === null || $summary['profit_rate'] >= 0) style="color:#1D93AB;" @endif>
                    {{ $summary['profit_rate'] === null ? '-' : number_format($summary['profit_rate'], 2) . '%' }}
                </div>
                <div class="text-xs text-gray-400 mt-1">
                    成本占比 {{ $summary['cost_ratio'] === null ? '-' : number_format($summary['cost_ratio'], 2) . '%' }}
                </div>
            </div>
        </section>

        {{-- 倍率配置栏：展示我方固定倍率并支持统一编辑保存各上游渠道倍率 --}}
        @php
            $localMultLabel = rtrim(rtrim(number_format($localCostMultiplier, 4, '.', ''), '0'), '.');
            $customMultiplierCount = collect($channels)->filter(fn ($ch) => !empty($ch['has_saved_multiplier']))->count();
        @endphp
        <section class="bg-white rounded-lg shadow p-4 md:p-5" aria-labelledby="multipliers-heading">
            <details @if ($errors->has('multipliers') || $errors->has('multipliers.*')) open @endif>
                <summary class="cursor-pointer list-none flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2.5 text-sm">
                        <h2 id="multipliers-heading" class="font-semibold text-gray-800">倍率配置</h2>
                        <span class="px-2 py-0.5 text-xs rounded bg-blue-50 text-blue-700 font-medium">
                            我方消耗固定 ×{{ $localMultLabel }}
                        </span>
                        <span class="text-xs text-gray-500">
                            各上游渠道倍率持久化保存于数据库（已设置 {{ $customMultiplierCount }} / {{ count($channels) }} 个渠道，默认 ×1）
                        </span>
                    </div>
                    <span class="text-xs alz-link font-medium">展开 / 收起全部渠道倍率 ▾</span>
                </summary>

                @if (empty($channels))
                    <div class="mt-4 text-xs text-gray-500">暂无可配置的渠道。</div>
                @else
                    <form method="POST" action="{{ route('admin.channel-costs.multipliers') }}" class="mt-4 pt-4 border-t alz-divider space-y-4">
                        @csrf
                        @if ($filters['channel_id'])
                            <input type="hidden" name="filter_channel_id" value="{{ $filters['channel_id'] }}">
                        @endif
                        @if ($filters['model_name'])
                            <input type="hidden" name="filter_model_name" value="{{ $filters['model_name'] }}">
                        @endif
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3">
                            @foreach ($channels as $channel)
                                @php
                                    $chMultVal = rtrim(rtrim(number_format((float) $channel['upstream_multiplier'], 4, '.', ''), '0'), '.');
                                @endphp
                                <div class="flex items-center justify-between gap-2 p-2.5 rounded-md border border-gray-200 bg-gray-50">
                                    <label for="cfg_mult_{{ $channel['id'] }}" class="text-xs text-gray-700 truncate" title="{{ $channel['name'] }} (#{{ $channel['id'] }})">
                                        <span class="font-medium">{{ $channel['name'] }}</span>
                                        <span class="text-gray-400">#{{ $channel['id'] }}</span>
                                    </label>
                                    <div class="flex items-center gap-1 shrink-0">
                                        <span class="text-xs text-gray-400">×</span>
                                        <input type="number"
                                            id="cfg_mult_{{ $channel['id'] }}"
                                            name="multipliers[{{ $channel['id'] }}]"
                                            data-channel-multiplier-input="{{ $channel['id'] }}"
                                            value="{{ old('multipliers.' . $channel['id'], $chMultVal) }}"
                                            min="0" max="1000" step="0.0001" required
                                            class="alz-input w-24 text-xs text-right py-1 px-2">
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-xs text-gray-500">
                                上游实际花费 = 上游原始账单金额 × 对应渠道倍率。修改倍率后，对已有历史记录点「重算」可按最新倍率重新核算。
                            </p>
                            <button type="submit" class="alz-btn text-xs font-medium py-1.5 px-4">保存全部渠道倍率</button>
                        </div>
                    </form>
                @endif
            </details>
        </section>

        {{-- 录入区域：支持手工单条录入与 CSV 账单批量导入 --}}
        <section class="bg-white rounded-lg shadow p-5 md:p-6" aria-labelledby="entry-heading">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                <div>
                    <h2 id="entry-heading" class="text-lg font-semibold text-gray-800">录入上游消费数据</h2>
                    <p id="entryModeSubtitle" class="text-xs text-gray-500 mt-1">
                        本站收入按 ×{{ $localMultLabel }} 折算。每个渠道可单独设置采购倍率。
                    </p>
                </div>
                <div class="inline-flex flex-wrap rounded-md shadow-sm" role="tablist" aria-label="数据录入方式">
                    <button type="button" id="tabSupplierBtn" role="tab" aria-selected="true"
                        class="entry-tab-btn px-3 py-1.5 text-sm font-medium border rounded-l-md alz-btn-active">
                        供应商 CSV
                    </button>
                    <button type="button" id="tabManualBtn" role="tab" aria-selected="false"
                        class="entry-tab-btn px-3 py-1.5 text-sm font-medium border border-l-0 bg-white text-gray-700 border-gray-300 alz-btn-day">
                        手工录入
                    </button>
                    <button type="button" id="tabCsvBtn" role="tab" aria-selected="false"
                        class="entry-tab-btn px-3.5 py-1.5 text-sm font-medium border border-l-0 rounded-r-md bg-white text-gray-700 border-gray-300 alz-btn-day">
                        单渠道 CSV
                    </button>
                </div>
            </div>

            @include('admin.channel-costs.supplier-import')
            <div id="manualEntryPanel" class="hidden">
            <form method="POST" action="{{ route('admin.channel-costs.store') }}" class="space-y-4" id="costEntryForm">
                @csrf
                @if ($filters['channel_id'])
                    <input type="hidden" name="filter_channel_id" value="{{ $filters['channel_id'] }}">
                @endif
                @if ($filters['model_name'])
                    <input type="hidden" name="filter_model_name" value="{{ $filters['model_name'] }}">
                @endif

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4">
                    <div>
                        <label for="entry_channel_id" class="block text-sm font-medium text-gray-700 mb-1">上游渠道</label>
                        <select id="entry_channel_id" name="channel_id" required class="alz-input w-full text-sm">
                            <option value="">请选择渠道</option>
                            @foreach ($channels as $channel)
                                @php
                                    $optMult = rtrim(rtrim(number_format((float) $channel['upstream_multiplier'], 4, '.', ''), '0'), '.');
                                @endphp
                                <option value="{{ $channel['id'] }}"
                                    data-multiplier="{{ $optMult }}"
                                    {{ (string) old('channel_id', $filters['channel_id'] ?? '') === (string) $channel['id'] ? 'selected' : '' }}>
                                    {{ $channel['name'] }}（#{{ $channel['id'] }}{{ (float) $channel['upstream_multiplier'] !== 1.0 ? ' · ×' . $optMult : '' }}{{ $channel['deleted'] ? ' · 已删除' : '' }}）
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label for="entry_queried_at" class="block text-sm font-medium text-gray-700">查询时间点</label>
                            <div class="flex items-center gap-2 text-xs">
                                <button type="button" id="setNowBtn" class="alz-link hover:underline">此刻</button>
                                <button type="button" id="setTodayStartBtn" class="alz-link hover:underline">今日 00:00</button>
                            </div>
                        </div>
                        <input type="datetime-local" id="entry_queried_at" name="queried_at" required
                            value="{{ old('queried_at', $defaultQueriedAt) }}"
                            class="alz-input w-full text-sm">
                        <p id="windowHint" class="text-xs text-gray-400 mt-1">统计窗口：最近 {{ $windowDays }} 天</p>
                    </div>

                    <div>
                        <label for="entry_model_name" class="block text-sm font-medium text-gray-700 mb-1">指定模型</label>
                        <input type="text" id="entry_model_name" name="model_name" required maxlength="255"
                            list="candidate-models"
                            value="{{ old('model_name', $filters['model_name'] ?? '') }}"
                            placeholder="选择或输入模型名称"
                            class="alz-input w-full text-sm">
                        <datalist id="candidate-models">
                            @foreach ($candidateModels as $model)
                                <option value="{{ $model }}"></option>
                            @endforeach
                        </datalist>
                    </div>

                    <div>
                        <label for="entry_upstream_cost" class="block text-sm font-medium text-gray-700 mb-1">上游原始消费 ($)</label>
                        <input type="number" id="entry_upstream_cost" name="upstream_cost" required
                            min="0" max="10000000" step="0.0001"
                            value="{{ old('upstream_cost') }}"
                            placeholder="例如 28.5000"
                            class="alz-input w-full text-sm">
                        <p id="manualEffectiveHint" class="text-xs text-gray-400 mt-1">折算后上游花费：-</p>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label for="entry_upstream_multiplier" class="block text-sm font-medium text-gray-700">上游渠道倍率</label>
                            <button type="button" id="saveManualMultiplierBtn" class="text-xs alz-link hover:underline">仅保存倍率</button>
                        </div>
                        <input type="number" id="entry_upstream_multiplier" name="upstream_multiplier"
                            min="0" max="1000" step="0.0001"
                            value="{{ old('upstream_multiplier', $filters['channel_id'] ? rtrim(rtrim(number_format((float) ($channelMultiplierMap[$filters['channel_id']] ?? 1.0), 4, '.', ''), '0'), '.') : '1') }}"
                            placeholder="例如 0.5 或 1"
                            class="alz-input w-full text-sm">
                        <p id="manualMultiplierHint" class="text-xs text-gray-400 mt-1">自动读取/保存该渠道倍率</p>
                    </div>
                </div>

                {{-- 选定渠道在当前 7 天窗口内的活跃模型快捷点选 --}}
                <div id="channelModelsWrap" class="hidden">
                    <div class="text-xs text-gray-500 mb-1.5">该渠道在此 {{ $windowDays }} 天窗口内有消费的模型（点击快速填入）：</div>
                    <div id="channelModelsList" class="flex flex-wrap gap-1.5"></div>
                </div>

                {{-- 实时比对预览条 --}}
                <div id="previewPanel" class="hidden rounded-lg border border-blue-100 bg-blue-50 px-4 py-3 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                        <span class="font-medium text-gray-800">实时比对预览</span>
                        <span id="previewStatus" class="text-xs text-gray-500"></span>
                    </div>
                    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3 text-xs">
                        <div>
                            <div class="text-gray-500">我方近 {{ $windowDays }} 天消耗 (×{{ $localMultLabel }})</div>
                            <div id="pvLocalCost" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                        <div>
                            <div class="text-gray-500">请求数 / 总 Tokens</div>
                            <div id="pvTokens" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                        <div>
                            <div class="text-gray-500">缓存命中率</div>
                            <div id="pvCacheRate" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                        <div>
                            <div class="text-gray-500">我方 / 上游单位成本</div>
                            <div id="pvUnitCosts" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                        <div>
                            <div class="text-gray-500">预估毛利</div>
                            <div id="pvProfit" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                        <div>
                            <div class="text-gray-500">利润比例 / 成本占比</div>
                            <div id="pvProfitRate" class="text-sm font-semibold text-gray-800 mt-0.5">-</div>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-end gap-4">
                    <div class="flex-1 min-w-0" style="min-width: 240px;">
                        <label for="entry_note" class="block text-sm font-medium text-gray-700 mb-1">备注（可选）</label>
                        <input type="text" id="entry_note" name="note" maxlength="500"
                            value="{{ old('note') }}"
                            placeholder="如：上游后台账单、充值折扣或折算汇率说明"
                            class="alz-input w-full text-sm">
                    </div>
                    <div>
                        <button type="submit" class="alz-btn font-medium">保存并计算比对</button>
                    </div>
                </div>
            </form>
            </div>

            {{-- CSV 文件上传批量导入面板 --}}
            <div id="csvImportPanel" class="hidden space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                    <div>
                        <label for="csv_channel_id" class="block text-sm font-medium text-gray-700 mb-1">上游渠道</label>
                        <select id="csv_channel_id" class="alz-input w-full text-sm">
                            <option value="">请选择渠道</option>
                            @foreach ($channels as $channel)
                                @php
                                    $csvOptMult = rtrim(rtrim(number_format((float) $channel['upstream_multiplier'], 4, '.', ''), '0'), '.');
                                @endphp
                                <option value="{{ $channel['id'] }}"
                                    data-multiplier="{{ $csvOptMult }}"
                                    {{ (string) old('channel_id', $filters['channel_id'] ?? '') === (string) $channel['id'] ? 'selected' : '' }}>
                                    {{ $channel['name'] }}（#{{ $channel['id'] }}{{ (float) $channel['upstream_multiplier'] !== 1.0 ? ' · ×' . $csvOptMult : '' }}{{ $channel['deleted'] ? ' · 已删除' : '' }}）
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="md:col-span-2">
                        <label for="csv_file_input" class="block text-sm font-medium text-gray-700 mb-1">
                            上游消费明细 / 汇总 CSV 文件
                            <span class="text-xs font-normal text-gray-400 ml-1">支持逐条明细（Time / Model / Billed Cost）或按日汇总（date_utc / model / requests / cost_usd）（上限 20 MB）</span>
                        </label>
                        <div class="flex flex-wrap items-center gap-3">
                            <input type="file" id="csv_file_input" accept=".csv,.txt,text/csv"
                                class="alz-input flex-1 text-sm py-1.5">
                            <button type="button" id="csvParseBtn" class="alz-btn font-medium whitespace-nowrap">
                                解析并预览
                            </button>
                        </div>
                    </div>
                </div>

                <div id="csvErrorBox" class="hidden rounded-lg bg-red-50 text-red-700 px-4 py-3 text-sm" role="alert"></div>

                {{-- 解析预览与批量确认区 --}}
                <form id="csvImportForm" method="POST" action="{{ route('admin.channel-costs.import') }}" class="hidden space-y-4">
                    @csrf
                    @if ($filters['channel_id'])
                        <input type="hidden" name="filter_channel_id" value="{{ $filters['channel_id'] }}">
                    @endif
                    @if ($filters['model_name'])
                        <input type="hidden" name="filter_model_name" value="{{ $filters['model_name'] }}">
                    @endif
                    <input type="hidden" name="channel_id" id="csv_submit_channel_id" value="">
                    <div id="csvSubmitItemsContainer"></div>

                    {{-- 文件解析摘要 --}}
                    <div class="rounded-lg border border-blue-100 bg-blue-50 px-4 py-3 text-xs text-gray-700 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <span class="font-semibold text-gray-900" id="csvSummaryFileName">-</span>
                                <span class="ml-2 text-gray-600" id="csvSummaryCounts">-</span>
                            </div>
                            <span class="text-gray-500" id="csvSummaryTimeRange">-</span>
                        </div>
                        <div id="csvApiKeyFilterWrap" class="hidden pt-2 border-t border-blue-100">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-gray-600 font-medium">按上游 API Key 筛选：</span>
                                <div id="csvApiKeyList" class="flex flex-wrap items-center gap-2"></div>
                            </div>
                        </div>
                    </div>

                    {{-- 窗口、计费口径、折算系数与重复策略 --}}
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3 text-sm">
                        <div>
                            <label for="csv_window_start" class="block text-xs font-medium text-gray-700 mb-1">统计开始时间（含）</label>
                            <input type="datetime-local" id="csv_window_start" name="window_start_at" required
                                class="alz-input w-full text-xs">
                        </div>
                        <div>
                            <label for="csv_window_end" class="block text-xs font-medium text-gray-700 mb-1">统计结束时间（不含）</label>
                            <input type="datetime-local" id="csv_window_end" name="window_end_at" required
                                class="alz-input w-full text-xs">
                        </div>
                        <div>
                            <label for="csv_cost_column" class="block text-xs font-medium text-gray-700 mb-1">上游费用列</label>
                            <select id="csv_cost_column" class="alz-input w-full text-xs">
                                <option value="billed_cost">Billed Cost / Cost USD（实付费用）</option>
                                <option value="original_cost">Original Cost（原价）</option>
                            </select>
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label for="csv_cost_multiplier" class="block text-xs font-medium text-gray-700">上游渠道倍率</label>
                                <button type="button" id="saveCsvMultiplierBtn" class="text-xs alz-link hover:underline">仅保存</button>
                            </div>
                            <input type="number" id="csv_cost_multiplier" name="upstream_multiplier"
                                value="{{ $filters['channel_id'] ? rtrim(rtrim(number_format((float) ($channelMultiplierMap[$filters['channel_id']] ?? 1.0), 4, '.', ''), '0'), '.') : '1' }}"
                                min="0" max="1000" step="0.0001"
                                class="alz-input w-full text-xs">
                            <p id="csvMultiplierHint" class="text-xs text-gray-400 mt-0.5">导入时自动保存到该渠道</p>
                        </div>
                        <div>
                            <label for="csv_duplicate_mode" class="block text-xs font-medium text-gray-700 mb-1">重复窗口处理</label>
                            <select id="csv_duplicate_mode" name="duplicate_mode" class="alz-input w-full text-xs">
                                <option value="update">覆盖同窗口已有记录</option>
                                <option value="skip">跳过已有记录</option>
                                <option value="create">保留历史并新增</option>
                            </select>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
                        <span id="csvBatchSyncStatus">已按 CSV 时间自动匹配我方同期日志</span>
                        <button type="button" id="csvRefreshLocalBtn" class="alz-link hover:underline">重新核对我方日志</button>
                    </div>

                    {{-- 可选的我方渠道模型下拉提示 --}}
                    <datalist id="csv-channel-models">
                        @foreach ($candidateModels as $model)
                            <option value="{{ $model }}"></option>
                        @endforeach
                    </datalist>

                    {{-- 模型明细比对表 --}}
                    <div class="overflow-x-auto border rounded-lg">
                        <table class="min-w-full text-sm">
                            <thead class="alz-thead text-xs">
                                <tr>
                                    <th class="px-3 py-2.5 text-center w-10">
                                        <input type="checkbox" id="csvSelectAll" checked aria-label="全选模型">
                                    </th>
                                    <th class="px-3 py-2.5 text-left font-medium">CSV 模型 / 上游调用</th>
                                    <th class="px-3 py-2.5 text-left font-medium">映射到我方模型</th>
                                    <th class="px-3 py-2.5 text-right font-medium">上游费用 ($)</th>
                                    <th class="px-3 py-2.5 text-right font-medium">我方同期消费</th>
                                    <th class="px-3 py-2.5 text-right font-medium">预估毛利 / 利润率</th>
                                    <th class="px-3 py-2.5 text-right font-medium">单位成本 (我方 / 上游)</th>
                                </tr>
                            </thead>
                            <tbody id="csvPreviewTbody" class="divide-y alz-divider bg-white"></tbody>
                        </table>
                    </div>

                    {{-- 备注与批量提交 --}}
                    <div class="flex flex-wrap items-end justify-between gap-4 pt-1">
                        <div class="flex-1 min-w-0" style="min-width: 240px;">
                            <label for="csv_note" class="block text-xs font-medium text-gray-700 mb-1">批量备注（可选，应用于本次导入的所有模型）</label>
                            <input type="text" id="csv_note" name="note" maxlength="500"
                                placeholder="例如：CSV 导入 usage_2026-12-01_to_2026-12-07.csv"
                                class="alz-input w-full text-sm">
                        </div>
                        <div class="flex flex-wrap items-center gap-4">
                            <div id="csvSelectedTotals" class="text-xs text-gray-600 text-right"></div>
                            <button type="submit" id="csvImportSubmitBtn" class="alz-btn font-medium whitespace-nowrap">
                                确认批量导入
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </section>

        @include('admin.channel-costs.supplier-reports')

        {{-- 筛选栏 --}}
        <section class="bg-white rounded-lg shadow px-5 py-4" aria-label="筛选条件">
            <form method="GET" action="{{ route('admin.channel-costs') }}" class="flex flex-wrap items-center gap-3 text-sm">
                <div class="flex items-center gap-2">
                    <label for="filter_model_name" class="text-gray-600">模型</label>
                    <select id="filter_model_name" name="model_name" class="alz-input text-sm">
                        <option value="">全部模型</option>
                        @foreach ($recordedModels as $model)
                            <option value="{{ $model }}" {{ $filters['model_name'] === $model ? 'selected' : '' }}>{{ $model }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-center gap-2">
                    <label for="filter_channel_id" class="text-gray-600">渠道</label>
                    <select id="filter_channel_id" name="channel_id" class="alz-input text-sm">
                        <option value="">全部渠道</option>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel['id'] }}" {{ $filters['channel_id'] === $channel['id'] ? 'selected' : '' }}>
                                {{ $channel['name'] }}（#{{ $channel['id'] }}）
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="alz-btn py-1.5 px-4">筛选</button>
                @if ($filters['channel_id'] || $filters['model_name'])
                    <a href="{{ route('admin.channel-costs') }}" class="text-xs text-gray-500 hover:text-gray-700 underline">重置筛选</a>
                @endif
            </form>
        </section>

        {{-- 同模型跨渠道最新成本对比表 --}}
        <section class="bg-white rounded-lg shadow overflow-hidden" aria-labelledby="compare-heading">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="compare-heading" class="text-lg font-semibold text-gray-800">同模型跨渠道最新成本对比</h2>
                    <p class="text-xs text-gray-500 mt-0.5">
                        每个渠道和模型取最新窗口。同模型按上游单位成本升序排列。仅计入供应商的费用另列于供应商汇总。
                    </p>
                </div>
            </div>
            @if (empty($comparisonRows))
                <div class="px-5 py-8 text-center text-sm text-gray-500">
                    暂无成本比对记录。在上方录入第一条上游 7 天消费后，这里将展示各渠道同一模型的实际成本与利润对比。
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="alz-thead">
                            <tr>
                                <th class="text-left px-4 py-3 font-medium">模型</th>
                                <th class="text-left px-4 py-3 font-medium">上游渠道</th>
                                <th class="text-left px-4 py-3 font-medium">最近查询时间</th>
                                <th class="text-right px-4 py-3 font-medium">我方消耗 (×{{ $localMultLabel }})</th>
                                <th class="text-right px-4 py-3 font-medium">上游实际</th>
                                <th class="text-right px-4 py-3 font-medium">毛利</th>
                                <th class="text-right px-4 py-3 font-medium">利润比例</th>
                                <th class="text-right px-4 py-3 font-medium">成本占比</th>
                                <th class="text-right px-4 py-3 font-medium">我方 $/1M</th>
                                <th class="text-right px-4 py-3 font-medium">上游 $/1M</th>
                                <th class="text-right px-4 py-3 font-medium">缓存命中 / 总 Tokens</th>
                                <th class="text-right px-4 py-3 font-medium">操作</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y alz-divider">
                            @foreach ($comparisonRows as $row)
                                @php
                                    $m = $row['metrics'];
                                    $rowLocalMult = (float) ($row['local_multiplier'] ?? 1.0);
                                    $rowUpMult = (float) ($row['upstream_multiplier'] ?? 1.0);
                                    $rowUpMultStr = rtrim(rtrim(number_format($rowUpMult, 4, '.', ''), '0'), '.');
                                @endphp
                                <tr class="alz-tr">
                                    <td class="px-4 py-3 font-medium">
                                        <a href="{{ route('admin.channel-costs', ['model_name' => $row['model_name']]) }}"
                                           class="alz-link hover:underline" title="仅看该模型的跨渠道对比">
                                            {{ $row['model_name'] }}
                                        </a>
                                    </td>
                                    <td class="px-4 py-3 text-gray-700">
                                        {{ $row['channel_name'] }}
                                        <span class="text-xs text-gray-400">#{{ $row['channel_id'] }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-600 whitespace-nowrap"
                                        title="统计窗口：{{ $row['window_start_at']->format('Y-m-d H:i') }} ~ {{ $row['window_end_at']->format('Y-m-d H:i') }}">
                                        <div>{{ $row['queried_at']->format('Y-m-d H:i') }}</div>
                                        <div class="text-gray-400">{{ $row['window_start_at']->format('m-d') }} ~ {{ $row['window_end_at']->format('m-d') }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div>${{ number_format($row['local_cost'], 4) }}</div>
                                        @if ($rowLocalMult !== (float) $localCostMultiplier)
                                            <div class="text-xs text-yellow-600">旧口径 ×{{ rtrim(rtrim(number_format($rowLocalMult, 4, '.', ''), '0'), '.') }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div class="font-semibold">${{ number_format($row['upstream_cost'], 4) }}</div>
                                        @if ($row['upstream_raw_cost'] !== null && $rowUpMult !== 1.0)
                                            <div class="text-xs text-gray-400">原 ${{ number_format($row['upstream_raw_cost'], 4) }} ×{{ $rowUpMultStr }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap {{ $m['profit'] < 0 ? 'text-red-600 font-semibold' : 'text-green-700' }}">
                                        {{ $m['profit'] < 0 ? '-$' . number_format(abs($m['profit']), 4) : '$' . number_format($m['profit'], 4) }}
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        @if ($m['profit_rate'] === null)
                                            <span class="text-gray-400">-</span>
                                        @else
                                            <span class="font-semibold {{ $m['profit_rate'] < 0 ? 'text-red-600' : 'text-green-700' }}">
                                                {{ number_format($m['profit_rate'], 2) }}%
                                            </span>
                                            @if ($row['is_highest_profit_rate'])
                                                <span class="ml-1 inline-block px-1.5 py-0.5 text-xs rounded bg-green-100 text-green-800">最高</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-600 whitespace-nowrap">
                                        {{ $m['cost_ratio'] === null ? '-' : number_format($m['cost_ratio'], 2) . '%' }}
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-600 whitespace-nowrap">
                                        {{ $m['local_unit_cost'] === null ? '-' : '$' . number_format($m['local_unit_cost'], 4) }}
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        @if ($m['upstream_unit_cost'] === null)
                                            <span class="text-gray-400">-</span>
                                        @else
                                            <span class="font-semibold text-gray-900">${{ number_format($m['upstream_unit_cost'], 4) }}</span>
                                            @if ($row['is_lowest_unit_cost'])
                                                <span class="ml-1 inline-block px-1.5 py-0.5 text-xs rounded bg-blue-100 text-blue-800">最低</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs text-gray-600 whitespace-nowrap">
                                        <div>{{ $m['cache_hit_rate'] === null ? '-' : $m['cache_hit_rate'] . '%' }}</div>
                                        <div class="text-gray-400">{{ number_format($row['total_tokens']) }} / {{ number_format($row['request_count']) }}次</div>
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap text-xs">
                                        <button type="button"
                                            class="quick-fill-btn alz-link hover:underline"
                                            data-channel-id="{{ $row['channel_id'] }}"
                                            data-model-name="{{ $row['model_name'] }}"
                                            title="填入上方表单并录入新一期 7 天数据">再录</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        {{-- 利润比例与实际成本追踪趋势图 --}}
        <section class="bg-white rounded-lg shadow p-5" aria-labelledby="trend-heading">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
                <div>
                    <h2 id="trend-heading" class="text-lg font-semibold text-gray-800">利润比例与实际成本趋势</h2>
                    <p class="text-xs text-gray-400 mt-0.5">
                        按历史录入的查询时间点追踪变化；筛选单个模型时，不同颜色分别对应各上游渠道。
                    </p>
                </div>
                <div class="flex rounded-md shadow-sm" role="group" aria-label="趋势指标切换">
                    <button type="button" data-metric="profit_rates"
                        class="trend-metric-btn px-3 py-1.5 text-xs border rounded-l-md alz-btn-active">
                        利润比例 (%)
                    </button>
                    <button type="button" data-metric="upstream_unit_costs"
                        class="trend-metric-btn px-3 py-1.5 text-xs border border-l-0 rounded-r-md bg-white text-gray-700 border-gray-300 alz-btn-day">
                        上游单位成本 ($/1M)
                    </button>
                </div>
            </div>
            @if (empty($trend['labels']))
                <div class="py-8 text-center text-sm text-gray-500">暂无趋势数据，录入记录后自动绘制。</div>
            @else
                <div class="overflow-x-auto">
                    <div class="relative" style="height: 300px; min-width: 640px;">
                        <canvas id="costTrendChart"></canvas>
                    </div>
                </div>
            @endif
        </section>

        {{-- 历史录入台账 --}}
        <section class="bg-white rounded-lg shadow overflow-hidden" aria-labelledby="history-heading">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="history-heading" class="text-lg font-semibold text-gray-800">历史录入台账</h2>
                    <p class="text-xs text-gray-500 mt-0.5">共 {{ number_format($records->total()) }} 条记录，按查询时间点倒序排列。</p>
                </div>
            </div>
            @if ($records->isEmpty())
                <div class="px-5 py-8 text-center text-sm text-gray-500">暂无历史录入记录。</div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="alz-thead">
                            <tr>
                                <th class="text-left px-4 py-3 font-medium">查询时间点 / 窗口</th>
                                <th class="text-left px-4 py-3 font-medium">上游渠道</th>
                                <th class="text-left px-4 py-3 font-medium">模型</th>
                                <th class="text-right px-4 py-3 font-medium">我方消耗 (×{{ $localMultLabel }})</th>
                                <th class="text-right px-4 py-3 font-medium">上游实际</th>
                                <th class="text-right px-4 py-3 font-medium">毛利 / 利润率</th>
                                <th class="text-right px-4 py-3 font-medium">单位成本 (我方 / 上游)</th>
                                <th class="text-left px-4 py-3 font-medium">备注</th>
                                <th class="text-right px-4 py-3 font-medium">操作</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y alz-divider">
                            @foreach ($records as $record)
                                @php
                                    $m = $record->metrics();
                                    $recLocalMult = (float) ($record->local_multiplier ?: 1.0);
                                    $recUpMult = (float) ($record->upstream_multiplier ?? 1.0);
                                    $recUpMultStr = rtrim(rtrim(number_format($recUpMult, 4, '.', ''), '0'), '.');
                                @endphp
                                <tr class="alz-tr">
                                    <td class="px-4 py-3 text-xs whitespace-nowrap">
                                        <div class="font-medium text-gray-800 flex items-center gap-1.5">
                                            <span>{{ $record->queried_at->format('Y-m-d H:i') }}</span>
                                            @if ($record->source === 'csv')
                                                <span class="px-1.5 py-0.5 text-xs rounded bg-blue-100 text-blue-700 font-normal">CSV</span>
                                            @endif
                                        </div>
                                        <div class="text-gray-400">
                                            {{ $record->window_start_at->format('m-d H:i') }} ~ {{ $record->window_end_at->format('m-d H:i') }}
                                            ({{ $record->window_days }}天)
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 whitespace-nowrap">
                                        {{ $channelNameMap[$record->channel_id] ?? $record->channel_name }}
                                        <span class="text-xs text-gray-400">#{{ $record->channel_id }}</span>
                                    </td>
                                    <td class="px-4 py-3 font-medium text-gray-800">{{ $record->model_name }}</td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div>${{ number_format($record->local_cost, 4) }}</div>
                                        <div class="text-xs text-gray-400">
                                            {{ number_format($record->request_count) }}次
                                            @if ($recLocalMult !== (float) $localCostMultiplier)
                                                <span class="text-yellow-600">· 旧×{{ rtrim(rtrim(number_format($recLocalMult, 4, '.', ''), '0'), '.') }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div class="font-semibold">${{ number_format($record->upstream_cost, 4) }}</div>
                                        <div class="text-xs text-gray-400">
                                            @if ($record->upstream_raw_cost !== null && $recUpMult !== 1.0)
                                                原 ${{ number_format($record->upstream_raw_cost, 4) }} ×{{ $recUpMultStr }}
                                            @endif
                                            @if ($record->upstream_request_count !== null)
                                                {{ ($record->upstream_raw_cost !== null && $recUpMult !== 1.0) ? ' · ' : '' }}{{ number_format($record->upstream_request_count) }}次
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div class="{{ $m['profit'] < 0 ? 'text-red-600 font-semibold' : 'text-green-700' }}">
                                            {{ $m['profit'] < 0 ? '-$' . number_format(abs($m['profit']), 4) : '$' . number_format($m['profit'], 4) }}
                                        </div>
                                        <div class="text-xs {{ $m['profit_rate'] !== null && $m['profit_rate'] < 0 ? 'text-red-600' : 'text-gray-500' }}">
                                            {{ $m['profit_rate'] === null ? '-' : number_format($m['profit_rate'], 2) . '%' }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs whitespace-nowrap">
                                        <div class="text-gray-600">
                                            {{ $m['local_unit_cost'] === null ? '-' : '$' . number_format($m['local_unit_cost'], 4) }}
                                            /
                                            <span class="font-semibold text-gray-900">{{ $m['upstream_unit_cost'] === null ? '-' : '$' . number_format($m['upstream_unit_cost'], 4) }}</span>
                                        </div>
                                        <div class="text-gray-400">
                                            {{ number_format($record->total_tokens) }} Tokens
                                            @if ($m['cache_hit_rate'] !== null)
                                                · 命中 {{ $m['cache_hit_rate'] }}%
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-600 max-w-xs break-words">
                                        {{ $record->note ?: '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap text-xs">
                                        <div class="inline-flex items-center gap-2">
                                            <form method="POST" action="{{ route('admin.channel-costs.recalculate', $record) }}" class="inline">
                                                @csrf
                                                @if ($filters['channel_id'])
                                                    <input type="hidden" name="filter_channel_id" value="{{ $filters['channel_id'] }}">
                                                @endif
                                                @if ($filters['model_name'])
                                                    <input type="hidden" name="filter_model_name" value="{{ $filters['model_name'] }}">
                                                @endif
                                                <button type="submit" class="alz-link hover:underline" title="按原统计窗口重新聚合我方日志">重算</button>
                                            </form>
                                            @if ($record->supplier_bill_id)
                                                <a class="alz-link hover:underline" href="{{ route('admin.channel-costs', ['bill_id' => $record->supplier_bill_id]) }}#supplier-reports">查看整单</a>
                                            @else
                                                <form method="POST" action="{{ route('admin.channel-costs.destroy', $record) }}" class="inline"
                                                      onsubmit="return confirm('确认删除这条成本记录？');">
                                                    @csrf
                                                    @method('DELETE')
                                                    @if ($filters['channel_id'])
                                                        <input type="hidden" name="filter_channel_id" value="{{ $filters['channel_id'] }}">
                                                    @endif
                                                    @if ($filters['model_name'])
                                                        <input type="hidden" name="filter_model_name" value="{{ $filters['model_name'] }}">
                                                    @endif
                                                    <button type="submit" class="text-red-600 hover:underline">删除</button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($records->hasPages())
                    <div class="px-5 py-3 border-t">
                        {{ $records->links() }}
                    </div>
                @endif
            @endif
        </section>
    </main>

    <script>
        (function () {
            const previewUrl = @json(route('admin.channel-costs.preview'));
            const csvPreviewUrl = @json(route('admin.channel-costs.csv-preview'));
            const batchPreviewUrl = @json(route('admin.channel-costs.batch-preview'));
            const saveMultiplierUrl = @json(route('admin.channel-costs.multiplier'));
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const baseCandidateModels = @json($candidateModels);
            const windowDays = @json($windowDays);
            const channelMultiplierMap = Object.assign({}, @json($channelMultiplierMap));

            function formatMultiplier(v) {
                const n = Number(v);
                if (!Number.isFinite(n) || n < 0) {
                    return '1';
                }
                return String(Number(n.toFixed(4)));
            }

            function getSavedChannelMultiplier(channelId) {
                if (!channelId) {
                    return 1;
                }
                const key = String(channelId);
                if (Object.prototype.hasOwnProperty.call(channelMultiplierMap, key)) {
                    const n = Number(channelMultiplierMap[key]);
                    return Number.isFinite(n) && n >= 0 ? n : 1;
                }
                return 1;
            }

            function syncChannelMultiplierUI(channelId, multiplier, skipEl) {
                const key = String(channelId);
                const normalized = Number(Number(multiplier).toFixed(4));
                channelMultiplierMap[key] = normalized;
                const formatted = formatMultiplier(normalized);

                const cfgInput = document.querySelector(`[data-channel-multiplier-input="${key}"]`);
                if (cfgInput && cfgInput !== skipEl) {
                    cfgInput.value = formatted;
                }
                if (channelEl && channelEl.value === key && manualMultiplierEl && manualMultiplierEl !== skipEl) {
                    manualMultiplierEl.value = formatted;
                }
                if (typeof csvChannelEl !== 'undefined' && csvChannelEl && csvChannelEl.value === key && typeof csvMultiplierEl !== 'undefined' && csvMultiplierEl && csvMultiplierEl !== skipEl) {
                    csvMultiplierEl.value = formatted;
                }
                [channelEl, typeof csvChannelEl !== 'undefined' ? csvChannelEl : null].forEach(sel => {
                    if (!sel) {
                        return;
                    }
                    const opt = sel.querySelector(`option[value="${key}"]`);
                    if (opt) {
                        opt.dataset.multiplier = formatted;
                    }
                });
            }

            async function persistChannelMultiplier(channelId, multiplier, hintEl, btnEl) {
                if (!channelId) {
                    if (hintEl) {
                        hintEl.textContent = '请先选择上游渠道';
                        hintEl.className = 'text-xs text-red-600 mt-1';
                    }
                    return;
                }
                const num = Number(multiplier);
                if (!Number.isFinite(num) || num < 0 || num > 1000) {
                    if (hintEl) {
                        hintEl.textContent = '倍率须在 0 ~ 1000 之间';
                        hintEl.className = 'text-xs text-red-600 mt-1';
                    }
                    return;
                }
                const oldText = btnEl ? btnEl.textContent : '';
                if (btnEl) {
                    btnEl.disabled = true;
                    btnEl.textContent = '保存中...';
                }
                try {
                    const resp = await fetch(saveMultiplierUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            channel_id: Number(channelId),
                            upstream_multiplier: num,
                        }),
                    });
                    const payload = await resp.json();
                    if (!resp.ok) {
                        const firstErr = payload.errors ? Object.values(payload.errors).flat()[0] : null;
                        if (hintEl) {
                            hintEl.textContent = firstErr || payload.message || '保存失败';
                            hintEl.className = 'text-xs text-red-600 mt-1';
                        }
                        return;
                    }
                    syncChannelMultiplierUI(channelId, payload.upstream_multiplier);
                    if (hintEl) {
                        hintEl.textContent = `已保存到数据库（×${formatMultiplier(payload.upstream_multiplier)}）`;
                        hintEl.className = 'text-xs text-green-700 mt-1';
                    }
                } catch (err) {
                    if (hintEl) {
                        hintEl.textContent = '保存请求失败，请重试';
                        hintEl.className = 'text-xs text-red-600 mt-1';
                    }
                } finally {
                    if (btnEl) {
                        btnEl.disabled = false;
                        btnEl.textContent = oldText;
                    }
                }
            }

            const entryTabs = [
                ['supplier', 'tabSupplierBtn', 'supplierPanel'],
                ['manual', 'tabManualBtn', 'manualEntryPanel'],
                ['csv', 'tabCsvBtn', 'csvImportPanel'],
            ];
            function switchEntryTab(mode) {
                entryTabs.forEach(([name, buttonId, panelId]) => {
                    const active = name === mode;
                    const button = document.getElementById(buttonId);
                    document.getElementById(panelId).classList.toggle('hidden', !active);
                    button.setAttribute('aria-selected', String(active));
                    button.classList.toggle('alz-btn-active', active);
                    ['bg-white', 'text-gray-700', 'border-gray-300', 'alz-btn-day'].forEach(c => button.classList.toggle(c, !active));
                });
            }
            entryTabs.forEach(([name, buttonId]) => {
                document.getElementById(buttonId).addEventListener('click', () => switchEntryTab(name));
            });
            @if ($errors->any() && old('queried_at'))
                switchEntryTab('manual');
            @elseif ($errors->any() && old('items'))
                switchEntryTab('csv');
            @endif

            const channelEl = document.getElementById('entry_channel_id');
            const queriedAtEl = document.getElementById('entry_queried_at');
            const modelEl = document.getElementById('entry_model_name');
            const upstreamEl = document.getElementById('entry_upstream_cost');
            const manualMultiplierEl = document.getElementById('entry_upstream_multiplier');
            const manualEffectiveHintEl = document.getElementById('manualEffectiveHint');
            const manualMultiplierHintEl = document.getElementById('manualMultiplierHint');
            const saveManualMultiplierBtn = document.getElementById('saveManualMultiplierBtn');
            const windowHintEl = document.getElementById('windowHint');
            const channelModelsWrap = document.getElementById('channelModelsWrap');
            const channelModelsList = document.getElementById('channelModelsList');
            const previewPanel = document.getElementById('previewPanel');
            const previewStatus = document.getElementById('previewStatus');
            const pvLocalCost = document.getElementById('pvLocalCost');
            const pvTokens = document.getElementById('pvTokens');
            const pvCacheRate = document.getElementById('pvCacheRate');
            const pvUnitCosts = document.getElementById('pvUnitCosts');
            const pvProfit = document.getElementById('pvProfit');
            const pvProfitRate = document.getElementById('pvProfitRate');

            let latestUsage = null;
            let requestVersion = 0;
            let activeController = null;
            let debounceTimer = null;

            function pad2(n) {
                return String(n).padStart(2, '0');
            }

            function formatLocalInput(d) {
                return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
            }

            function formatAmount(v) {
                return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 4, maximumFractionDigits: 4 });
            }

            function formatSignedDollar(v) {
                return v < 0 ? `-$${formatAmount(Math.abs(v))}` : `$${formatAmount(v)}`;
            }

            function getManualMultiplier() {
                const rawStr = manualMultiplierEl ? manualMultiplierEl.value.trim() : '';
                if (rawStr === '') {
                    return getSavedChannelMultiplier(channelEl.value);
                }
                const raw = Number(rawStr);
                if (!Number.isFinite(raw) || raw < 0) {
                    return 1;
                }
                return raw;
            }

            function updateManualEffectiveHint() {
                const rawStr = upstreamEl.value.trim();
                const mult = getManualMultiplier();
                if (rawStr === '' || Number.isNaN(Number(rawStr)) || Number(rawStr) < 0) {
                    manualEffectiveHintEl.textContent = `折算后上游花费：-（当前倍率 ×${formatMultiplier(mult)}）`;
                    return;
                }
                const effective = Number(rawStr) * mult;
                manualEffectiveHintEl.textContent = `折算后上游花费：$${formatAmount(effective)}（×${formatMultiplier(mult)}）`;
            }

            function renderDerivedMetrics() {
                updateManualEffectiveHint();
                if (!latestUsage) {
                    return;
                }
                const localCost = Number(latestUsage.local_cost || 0);
                const totalTokens = Number(latestUsage.total_tokens || 0);
                const localUnit = latestUsage.local_unit_cost;
                const rawUpstream = upstreamEl.value.trim();

                if (rawUpstream === '' || Number.isNaN(Number(rawUpstream)) || Number(rawUpstream) < 0) {
                    pvUnitCosts.textContent = `${localUnit === null ? '-' : '$' + formatAmount(localUnit)} / -`;
                    pvProfit.textContent = '填入上游金额后试算';
                    pvProfit.className = 'text-sm font-semibold text-gray-500 mt-0.5';
                    pvProfitRate.textContent = '-';
                    pvProfitRate.className = 'text-sm font-semibold text-gray-500 mt-0.5';
                    return;
                }

                const upstreamCost = Number(rawUpstream) * getManualMultiplier();
                const profit = localCost - upstreamCost;
                const profitRate = localCost > 0 ? (profit / localCost) * 100 : null;
                const costRatio = localCost > 0 ? (upstreamCost / localCost) * 100 : null;
                const upstreamUnit = totalTokens > 0 ? (upstreamCost / totalTokens) * 1000000 : null;

                pvUnitCosts.textContent = `${localUnit === null ? '-' : '$' + formatAmount(localUnit)} / ${upstreamUnit === null ? '-' : '$' + formatAmount(upstreamUnit)}`;
                pvProfit.textContent = formatSignedDollar(profit);
                pvProfit.className = `text-sm font-semibold mt-0.5 ${profit < 0 ? 'text-red-600' : 'text-green-700'}`;

                if (profitRate === null) {
                    pvProfitRate.textContent = '我方无消耗';
                    pvProfitRate.className = 'text-sm font-semibold text-gray-500 mt-0.5';
                } else {
                    pvProfitRate.textContent = `${profitRate.toFixed(2)}% / ${costRatio.toFixed(2)}%`;
                    pvProfitRate.className = `text-sm font-semibold mt-0.5 ${profitRate < 0 ? 'text-red-600' : 'text-green-700'}`;
                }
            }

            function renderChannelModels(models) {
                channelModelsList.textContent = '';
                if (!models || models.length === 0) {
                    channelModelsWrap.classList.add('hidden');
                    return;
                }
                const currentModel = modelEl.value.trim();
                models.forEach(item => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    const active = currentModel === item.model_name;
                    btn.className = `px-2.5 py-1 text-xs rounded border transition ${active ? 'alz-btn-active' : 'bg-white text-gray-700 border-gray-300 alz-btn-day'}`;
                    btn.textContent = `${item.model_name} ($${formatAmount(item.local_cost)})`;
                    btn.addEventListener('click', () => {
                        modelEl.value = item.model_name;
                        fetchPreview();
                    });
                    channelModelsList.appendChild(btn);
                });
                channelModelsWrap.classList.remove('hidden');
            }

            async function fetchPreview() {
                const channelId = channelEl.value.trim();
                const queriedAt = queriedAtEl.value.trim();
                const modelName = modelEl.value.trim();

                if (!channelId || !queriedAt) {
                    latestUsage = null;
                    channelModelsWrap.classList.add('hidden');
                    previewPanel.classList.add('hidden');
                    return;
                }

                const version = ++requestVersion;
                if (activeController) {
                    activeController.abort();
                }
                activeController = new AbortController();

                if (modelName) {
                    previewPanel.classList.remove('hidden');
                    previewStatus.textContent = '正在核算我方日志...';
                }

                const params = new URLSearchParams({ channel_id: channelId, queried_at: queriedAt });
                if (modelName) {
                    params.set('model_name', modelName);
                }

                try {
                    const response = await fetch(`${previewUrl}?${params.toString()}`, {
                        headers: { 'Accept': 'application/json' },
                        signal: activeController.signal,
                    });
                    if (version !== requestVersion) {
                        return;
                    }
                    const payload = await response.json();
                    if (!response.ok) {
                        previewStatus.textContent = payload.message || '预览失败';
                        return;
                    }

                    if (payload.window && payload.window.label) {
                        windowHintEl.textContent = `统计窗口（最近 ${payload.window.days} 天）：${payload.window.label}`;
                    }
                    renderChannelModels(payload.channel_models || []);

                    if (payload.usage) {
                        latestUsage = payload.usage;
                        previewPanel.classList.remove('hidden');
                        previewStatus.textContent = `窗口：${payload.window.label}`;
                        pvLocalCost.textContent = `$${formatAmount(payload.usage.local_cost)}`;
                        pvTokens.textContent = `${Number(payload.usage.request_count).toLocaleString()} 次 / ${Number(payload.usage.total_tokens).toLocaleString()}`;
                        pvCacheRate.textContent = payload.usage.cache_hit_rate === null ? '-' : `${payload.usage.cache_hit_rate}%`;
                        renderDerivedMetrics();
                    } else {
                        latestUsage = null;
                        previewPanel.classList.add('hidden');
                    }
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    if (version === requestVersion) {
                        previewStatus.textContent = '预览请求失败，请稍后重试';
                    }
                }
            }

            function formatLocalDisplay(d) {
                return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
            }

            function updateLocalWindowHint() {
                const raw = queriedAtEl.value.trim();
                if (!raw) {
                    windowHintEl.textContent = `统计窗口：最近 ${windowDays} 天`;
                    return;
                }
                const end = new Date(raw);
                if (Number.isNaN(end.getTime())) {
                    return;
                }
                const start = new Date(end.getTime() - windowDays * 86400 * 1000);
                windowHintEl.textContent = `统计窗口（最近 ${windowDays} 天）：${formatLocalDisplay(start)} ~ ${formatLocalDisplay(end)}`;
            }

            function schedulePreview() {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(fetchPreview, 200);
            }

            document.getElementById('setNowBtn').addEventListener('click', () => {
                queriedAtEl.value = formatLocalInput(new Date());
                updateLocalWindowHint();
                fetchPreview();
            });
            document.getElementById('setTodayStartBtn').addEventListener('click', () => {
                const now = new Date();
                now.setHours(0, 0, 0, 0);
                queriedAtEl.value = formatLocalInput(now);
                updateLocalWindowHint();
                fetchPreview();
            });

            function applyManualChannelMultiplier(channelId) {
                const saved = getSavedChannelMultiplier(channelId);
                manualMultiplierEl.value = formatMultiplier(saved);
                manualMultiplierHintEl.textContent = channelId
                    ? `当前渠道已保存倍率：×${formatMultiplier(saved)}`
                    : '自动读取/保存该渠道倍率';
                manualMultiplierHintEl.className = 'text-xs text-gray-400 mt-1';
                renderDerivedMetrics();
            }

            document.querySelectorAll('.quick-fill-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    switchEntryTab('manual');
                    channelEl.value = btn.dataset.channelId || '';
                    modelEl.value = btn.dataset.modelName || '';
                    upstreamEl.value = '';
                    applyManualChannelMultiplier(channelEl.value);
                    updateLocalWindowHint();
                    fetchPreview();
                    document.getElementById('entry-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
                    upstreamEl.focus();
                });
            });

            channelEl.addEventListener('change', () => {
                applyManualChannelMultiplier(channelEl.value);
                fetchPreview();
            });
            queriedAtEl.addEventListener('change', () => {
                updateLocalWindowHint();
                fetchPreview();
            });
            modelEl.addEventListener('input', schedulePreview);
            modelEl.addEventListener('change', fetchPreview);
            upstreamEl.addEventListener('input', renderDerivedMetrics);
            manualMultiplierEl.addEventListener('input', () => {
                manualMultiplierHintEl.textContent = '提交录入或点「仅保存倍率」将持久化该倍率';
                manualMultiplierHintEl.className = 'text-xs text-gray-500 mt-1';
                renderDerivedMetrics();
            });
            saveManualMultiplierBtn.addEventListener('click', () => {
                persistChannelMultiplier(
                    channelEl.value,
                    manualMultiplierEl.value,
                    manualMultiplierHintEl,
                    saveManualMultiplierBtn
                );
            });

            updateLocalWindowHint();
            updateManualEffectiveHint();
            if (channelEl.value && queriedAtEl.value) {
                fetchPreview();
            }

            // ================= CSV 上传解析与批量导入 =================
            const csvChannelEl = document.getElementById('csv_channel_id');
            const csvFileEl = document.getElementById('csv_file_input');
            const csvParseBtn = document.getElementById('csvParseBtn');
            const csvErrorBox = document.getElementById('csvErrorBox');
            const csvImportForm = document.getElementById('csvImportForm');
            const csvSubmitChannelEl = document.getElementById('csv_submit_channel_id');
            const csvSubmitItemsContainer = document.getElementById('csvSubmitItemsContainer');
            const csvSummaryFileName = document.getElementById('csvSummaryFileName');
            const csvSummaryCounts = document.getElementById('csvSummaryCounts');
            const csvSummaryTimeRange = document.getElementById('csvSummaryTimeRange');
            const csvApiKeyFilterWrap = document.getElementById('csvApiKeyFilterWrap');
            const csvApiKeyList = document.getElementById('csvApiKeyList');
            const csvWindowStartEl = document.getElementById('csv_window_start');
            const csvWindowEndEl = document.getElementById('csv_window_end');
            const csvCostColEl = document.getElementById('csv_cost_column');
            const csvMultiplierEl = document.getElementById('csv_cost_multiplier');
            const csvMultiplierHintEl = document.getElementById('csvMultiplierHint');
            const saveCsvMultiplierBtn = document.getElementById('saveCsvMultiplierBtn');
            const csvBatchSyncStatus = document.getElementById('csvBatchSyncStatus');
            const csvRefreshLocalBtn = document.getElementById('csvRefreshLocalBtn');
            const csvChannelModelsDatalist = document.getElementById('csv-channel-models');
            const csvSelectAllEl = document.getElementById('csvSelectAll');
            const csvPreviewTbody = document.getElementById('csvPreviewTbody');
            const csvNoteEl = document.getElementById('csv_note');
            const csvSelectedTotals = document.getElementById('csvSelectedTotals');
            const csvImportSubmitBtn = document.getElementById('csvImportSubmitBtn');

            let csvState = null;
            let batchReqVersion = 0;
            let batchAbortController = null;
            let batchRefreshTimer = null;

            function showCsvError(msg) {
                csvErrorBox.textContent = msg;
                csvErrorBox.classList.remove('hidden');
            }

            function clearCsvError() {
                csvErrorBox.textContent = '';
                csvErrorBox.classList.add('hidden');
            }

            function getCsvMultiplier() {
                const raw = Number(csvMultiplierEl.value);
                if (!Number.isFinite(raw) || raw < 0) {
                    return 1;
                }
                return raw;
            }

            function updateCsvDatalist(channelModels) {
                csvChannelModelsDatalist.textContent = '';
                const seen = new Set();
                (channelModels || []).forEach(item => {
                    if (item && item.model_name && !seen.has(item.model_name)) {
                        seen.add(item.model_name);
                        const opt = document.createElement('option');
                        opt.value = item.model_name;
                        csvChannelModelsDatalist.appendChild(opt);
                    }
                });
                (baseCandidateModels || []).forEach(name => {
                    if (name && !seen.has(name)) {
                        seen.add(name);
                        const opt = document.createElement('option');
                        opt.value = name;
                        csvChannelModelsDatalist.appendChild(opt);
                    }
                });
            }

            function buildAggregatedCsvRows() {
                if (!csvState || !csvState.parsed) {
                    return [];
                }
                const hasKeys = (csvState.parsed.api_keys || []).length > 0;
                const costCol = csvCostColEl.value === 'original_cost' ? 'original_cost' : 'billed_cost';
                const mult = getCsvMultiplier();
                const byModel = new Map();

                (csvState.parsed.groups || []).forEach(g => {
                    if (hasKeys && g.api_key && !csvState.selectedKeys.has(g.api_key)) {
                        return;
                    }
                    const key = g.csv_model;
                    if (!byModel.has(key)) {
                        byModel.set(key, {
                            csv_model: key,
                            row_count: 0,
                            request_count: 0,
                            billed_cost: 0,
                            original_cost: 0,
                            upstream_tokens: 0,
                        });
                    }
                    const agg = byModel.get(key);
                    agg.row_count += Number(g.row_count || 0);
                    agg.request_count += Number(g.request_count ?? g.row_count ?? 0);
                    agg.billed_cost += Number(g.billed_cost || 0);
                    agg.original_cost += Number(g.original_cost || 0);
                    agg.upstream_tokens += Number(g.upstream_tokens || 0);
                });

                const rows = Array.from(byModel.values()).map(r => {
                    const rawCost = Number(r[costCol] || 0);
                    return {
                        ...r,
                        raw_cost: rawCost,
                        effective_cost: rawCost * mult,
                        multiplier: mult,
                        target_model: (csvState.modelMapping[r.csv_model] ?? r.csv_model).trim(),
                        checked: csvState.checkedModels[r.csv_model] !== false,
                    };
                });

                rows.sort((a, b) => {
                    if (b.effective_cost !== a.effective_cost) {
                        return b.effective_cost - a.effective_cost;
                    }
                    return a.csv_model.localeCompare(b.csv_model);
                });

                return rows;
            }

            function renderCsvApiKeys() {
                csvApiKeyList.textContent = '';
                const keys = (csvState && csvState.parsed && csvState.parsed.api_keys) ? csvState.parsed.api_keys : [];
                if (keys.length === 0) {
                    csvApiKeyFilterWrap.classList.add('hidden');
                    return;
                }
                csvApiKeyFilterWrap.classList.remove('hidden');

                keys.forEach(k => {
                    const label = document.createElement('label');
                    label.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white border border-blue-200 cursor-pointer hover:bg-blue-50';

                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.checked = csvState.selectedKeys.has(k.name);
                    cb.addEventListener('change', () => {
                        if (cb.checked) {
                            csvState.selectedKeys.add(k.name);
                        } else {
                            csvState.selectedKeys.delete(k.name);
                        }
                        renderCsvTable();
                    });

                    const span = document.createElement('span');
                    span.textContent = `${k.name}（${Number(k.request_count ?? k.row_count).toLocaleString()}次 · $${formatAmount(k.billed_cost)}）`;

                    label.appendChild(cb);
                    label.appendChild(span);
                    csvApiKeyList.appendChild(label);
                });
            }

            function renderCsvTable() {
                csvPreviewTbody.textContent = '';
                const rows = buildAggregatedCsvRows();

                if (rows.length === 0) {
                    const tr = document.createElement('tr');
                    const td = document.createElement('td');
                    td.colSpan = 7;
                    td.className = 'px-4 py-6 text-center text-xs text-gray-400';
                    td.textContent = '当前筛选下没有可导入的模型记录，请至少勾选一个上游 API Key。';
                    tr.appendChild(td);
                    csvPreviewTbody.appendChild(tr);
                    csvSelectAllEl.checked = false;
                    csvSelectedTotals.textContent = '已选 0 个模型';
                    csvImportSubmitBtn.disabled = true;
                    return;
                }

                // 统计被多个勾选行映射到同一我方模型的情况
                const targetCounts = new Map();
                rows.forEach(r => {
                    if (r.checked && r.target_model) {
                        targetCounts.set(r.target_model, (targetCounts.get(r.target_model) || 0) + 1);
                    }
                });

                let checkedCount = 0;
                let totalUpstream = 0;
                const countedLocalModels = new Set();
                let totalLocal = 0;

                rows.forEach(row => {
                    const tr = document.createElement('tr');
                    tr.className = row.checked ? 'alz-tr' : 'bg-gray-50 text-gray-400';

                    // 1. 勾选
                    const tdCheck = document.createElement('td');
                    tdCheck.className = 'px-3 py-2.5 text-center';
                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.checked = row.checked;
                    cb.addEventListener('change', () => {
                        csvState.checkedModels[row.csv_model] = cb.checked;
                        renderCsvTable();
                    });
                    tdCheck.appendChild(cb);
                    tr.appendChild(tdCheck);

                    // 2. CSV 模型 / 上游调用
                    const tdModel = document.createElement('td');
                    tdModel.className = 'px-3 py-2.5';
                    const nameLine = document.createElement('div');
                    nameLine.className = 'font-medium text-gray-800 flex flex-wrap items-center gap-1.5';
                    const nameText = document.createElement('span');
                    nameText.textContent = row.csv_model;
                    nameLine.appendChild(nameText);

                    if (row.target_model && csvState.existingModels && csvState.existingModels[row.target_model]) {
                        const dupBadge = document.createElement('span');
                        dupBadge.className = 'px-1.5 py-0.5 text-xs rounded bg-yellow-100 text-yellow-800 font-normal';
                        dupBadge.textContent = '同窗口已有记录';
                        nameLine.appendChild(dupBadge);
                    }
                    if (row.checked && row.target_model && (targetCounts.get(row.target_model) || 0) > 1) {
                        const mergeBadge = document.createElement('span');
                        mergeBadge.className = 'px-1.5 py-0.5 text-xs rounded bg-blue-100 text-blue-700 font-normal';
                        mergeBadge.textContent = '合并入账';
                        nameLine.appendChild(mergeBadge);
                    }

                    const subLine = document.createElement('div');
                    subLine.className = 'text-xs text-gray-400 mt-0.5';
                    const callCount = Number(row.request_count ?? row.row_count ?? 0);
                    subLine.textContent = `${callCount.toLocaleString()}次 · ${row.upstream_tokens.toLocaleString()} Tokens`;

                    tdModel.appendChild(nameLine);
                    tdModel.appendChild(subLine);
                    tr.appendChild(tdModel);

                    // 3. 映射到我方模型
                    const tdTarget = document.createElement('td');
                    tdTarget.className = 'px-3 py-2.5';
                    const input = document.createElement('input');
                    input.type = 'text';
                    input.value = csvState.modelMapping[row.csv_model] ?? row.csv_model;
                    input.setAttribute('list', 'csv-channel-models');
                    input.className = 'alz-input text-xs w-48';
                    input.placeholder = '我方 logs.model_name';
                    input.addEventListener('change', () => {
                        csvState.modelMapping[row.csv_model] = input.value.trim();
                        scheduleBatchRefresh();
                    });
                    tdTarget.appendChild(input);
                    tr.appendChild(tdTarget);

                    // 4. 上游费用
                    const tdUp = document.createElement('td');
                    tdUp.className = 'px-3 py-2.5 text-right whitespace-nowrap';
                    const upMain = document.createElement('div');
                    upMain.className = 'font-semibold';
                    upMain.textContent = `$${formatAmount(row.effective_cost)}`;
                    tdUp.appendChild(upMain);
                    if (row.multiplier !== 1) {
                        const upSub = document.createElement('div');
                        upSub.className = 'text-xs text-gray-400';
                        upSub.textContent = `原 $${formatAmount(row.raw_cost)} ×${formatMultiplier(row.multiplier)}`;
                        tdUp.appendChild(upSub);
                    }
                    tr.appendChild(tdUp);

                    // 5. 我方同期消费
                    const usage = row.target_model && csvState.localUsageByModel
                        ? csvState.localUsageByModel[row.target_model]
                        : null;
                    const localCost = usage ? Number(usage.local_cost || 0) : 0;
                    const localReq = usage ? Number(usage.request_count || 0) : 0;
                    const localTokens = usage ? Number(usage.total_tokens || 0) : 0;

                    const tdLocal = document.createElement('td');
                    tdLocal.className = 'px-3 py-2.5 text-right whitespace-nowrap';
                    const localMain = document.createElement('div');
                    localMain.className = localCost > 0 ? 'text-gray-800' : 'text-gray-400';
                    localMain.textContent = `$${formatAmount(localCost)}`;
                    const localSub = document.createElement('div');
                    localSub.className = 'text-xs text-gray-400';
                    localSub.textContent = localReq > 0
                        ? `${localReq.toLocaleString()}次 · ${localTokens.toLocaleString()} T`
                        : '同期无匹配日志';
                    tdLocal.appendChild(localMain);
                    tdLocal.appendChild(localSub);
                    tr.appendChild(tdLocal);

                    // 6. 预估毛利 / 利润率
                    const profit = localCost - row.effective_cost;
                    const profitRate = localCost > 0 ? (profit / localCost) * 100 : null;
                    const tdProfit = document.createElement('td');
                    tdProfit.className = 'px-3 py-2.5 text-right whitespace-nowrap';
                    const profitMain = document.createElement('div');
                    profitMain.className = profit < 0 ? 'text-red-600 font-semibold' : 'text-green-700';
                    profitMain.textContent = formatSignedDollar(profit);
                    const profitSub = document.createElement('div');
                    profitSub.className = `text-xs ${profitRate !== null && profitRate < 0 ? 'text-red-600' : 'text-gray-500'}`;
                    profitSub.textContent = profitRate === null ? '-' : `${profitRate.toFixed(2)}%`;
                    tdProfit.appendChild(profitMain);
                    tdProfit.appendChild(profitSub);
                    tr.appendChild(tdProfit);

                    // 7. 单位成本 (我方 / 上游)
                    const localUnit = localTokens > 0 ? (localCost / localTokens) * 1000000 : null;
                    const upUnit = localTokens > 0 ? (row.effective_cost / localTokens) * 1000000 : null;
                    const tdUnit = document.createElement('td');
                    tdUnit.className = 'px-3 py-2.5 text-right text-xs whitespace-nowrap text-gray-600';
                    tdUnit.textContent = `${localUnit === null ? '-' : '$' + formatAmount(localUnit)} / ${upUnit === null ? '-' : '$' + formatAmount(upUnit)}`;
                    tr.appendChild(tdUnit);

                    csvPreviewTbody.appendChild(tr);

                    if (row.checked && row.target_model) {
                        checkedCount++;
                        totalUpstream += row.effective_cost;
                        if (!countedLocalModels.has(row.target_model)) {
                            countedLocalModels.add(row.target_model);
                            totalLocal += localCost;
                        }
                    }
                });

                csvSelectAllEl.checked = rows.length > 0 && rows.every(r => r.checked);
                const totalProfit = totalLocal - totalUpstream;
                const totalRate = totalLocal > 0 ? (totalProfit / totalLocal) * 100 : null;
                csvSelectedTotals.textContent = `已选 ${checkedCount} / ${rows.length} 个模型 · 上游 $${formatAmount(totalUpstream)} · 我方 $${formatAmount(totalLocal)} · 毛利 ${formatSignedDollar(totalProfit)}${totalRate === null ? '' : '（' + totalRate.toFixed(2) + '%）'}`;
                csvImportSubmitBtn.disabled = checkedCount === 0;
            }

            async function refreshBatchLocal() {
                if (!csvState || !csvChannelEl.value || !csvWindowStartEl.value || !csvWindowEndEl.value) {
                    return;
                }
                const rows = buildAggregatedCsvRows();
                const modelNames = Array.from(new Set(rows.map(r => r.target_model).filter(Boolean)));

                const version = ++batchReqVersion;
                if (batchAbortController) {
                    batchAbortController.abort();
                }
                batchAbortController = new AbortController();
                csvBatchSyncStatus.textContent = '正在核对我方同期日志...';

                try {
                    const resp = await fetch(batchPreviewUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            channel_id: Number(csvChannelEl.value),
                            window_start_at: csvWindowStartEl.value,
                            window_end_at: csvWindowEndEl.value,
                            model_names: modelNames,
                        }),
                        signal: batchAbortController.signal,
                    });
                    const payload = await resp.json();
                    if (version !== batchReqVersion) {
                        return;
                    }
                    if (!resp.ok) {
                        csvBatchSyncStatus.textContent = payload.message || '核对失败，请检查渠道与时间窗口。';
                        return;
                    }
                    csvState.localUsageByModel = payload.local_usage_by_model || {};
                    csvState.existingModels = payload.existing_models || {};
                    updateCsvDatalist(payload.channel_models || []);
                    csvBatchSyncStatus.textContent = `已核对窗口 ${payload.window.label}（约 ${payload.window.days} 天）`;
                    renderCsvTable();
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    if (version === batchReqVersion) {
                        csvBatchSyncStatus.textContent = '核对请求失败，请点击右侧重试。';
                    }
                }
            }

            function scheduleBatchRefresh() {
                clearTimeout(batchRefreshTimer);
                batchRefreshTimer = setTimeout(refreshBatchLocal, 250);
            }

            csvParseBtn.addEventListener('click', async () => {
                clearCsvError();
                if (!csvChannelEl.value) {
                    showCsvError('请先选择上游渠道。');
                    csvChannelEl.focus();
                    return;
                }
                const file = csvFileEl.files && csvFileEl.files[0];
                if (!file) {
                    showCsvError('请先选择要上传的 CSV 文件。');
                    csvFileEl.focus();
                    return;
                }

                const formData = new FormData();
                formData.append('channel_id', csvChannelEl.value);
                formData.append('csv_file', file);

                csvParseBtn.disabled = true;
                const oldLabel = csvParseBtn.textContent;
                csvParseBtn.textContent = '解析中...';

                try {
                    const resp = await fetch(csvPreviewUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: formData,
                    });
                    const payload = await resp.json();
                    if (!resp.ok) {
                        const firstErr = payload.errors
                            ? Object.values(payload.errors).flat()[0]
                            : null;
                        showCsvError(firstErr || payload.message || 'CSV 解析失败。');
                        return;
                    }

                    const parsed = payload.parsed;
                    const selectedKeys = new Set((parsed.api_keys || []).map(k => k.name));
                    const modelMapping = {};
                    const checkedModels = {};
                    (parsed.groups || []).forEach(g => {
                        modelMapping[g.csv_model] = g.csv_model;
                        checkedModels[g.csv_model] = true;
                    });

                    csvState = {
                        parsed,
                        selectedKeys,
                        localUsageByModel: payload.local_usage_by_model || {},
                        existingModels: payload.existing_models || {},
                        modelMapping,
                        checkedModels,
                    };

                    csvSummaryFileName.textContent = parsed.file_name;
                    const skippedText = parsed.skipped_rows > 0 ? `（跳过 ${parsed.skipped_rows} 条）` : '';
                    const origText = parsed.has_original_cost ? ` · 原价 $${formatAmount(parsed.total_original_cost)}` : '';
                    csvSummaryCounts.textContent = parsed.has_request_count
                        ? `共 ${Number(parsed.row_count).toLocaleString()} 行汇总（${Number(parsed.request_count).toLocaleString()} 次上游调用）${skippedText} · 费用 $${formatAmount(parsed.total_billed_cost)}${origText}`
                        : `共 ${Number(parsed.row_count).toLocaleString()} 条有效记录${skippedText} · Billed $${formatAmount(parsed.total_billed_cost)}${origText}`;
                    csvSummaryTimeRange.textContent = parsed.date_range
                        ? `CSV 日期（${parsed.date_range.timezone}）：${parsed.date_range.min} ~ ${parsed.date_range.max}`
                        : (parsed.min_time && parsed.max_time
                            ? `CSV 明细时间：${parsed.min_time} ~ ${parsed.max_time}`
                            : `推荐窗口：${parsed.suggested_window.label}`);

                    csvWindowStartEl.value = parsed.suggested_window.start_input;
                    csvWindowEndEl.value = parsed.suggested_window.end_input;

                    const origOpt = csvCostColEl.querySelector('option[value="original_cost"]');
                    if (origOpt) {
                        origOpt.disabled = !parsed.has_original_cost;
                    }
                    if (!parsed.has_original_cost) {
                        csvCostColEl.value = 'billed_cost';
                    }

                    csvNoteEl.value = `CSV 导入：${parsed.file_name}`;
                    if (payload.channel_multiplier !== undefined && payload.channel_multiplier !== null) {
                        syncChannelMultiplierUI(csvChannelEl.value, payload.channel_multiplier);
                        csvMultiplierEl.value = formatMultiplier(payload.channel_multiplier);
                        csvMultiplierHintEl.textContent = `已加载该渠道倍率 ×${formatMultiplier(payload.channel_multiplier)}（导入时自动保存）`;
                        csvMultiplierHintEl.className = 'text-xs text-gray-400 mt-0.5';
                    }
                    csvBatchSyncStatus.textContent = `已按推荐窗口 ${parsed.suggested_window.label}（约 ${parsed.suggested_window.days} 天）核对我方日志`;

                    updateCsvDatalist(payload.channel_models || []);
                    renderCsvApiKeys();
                    renderCsvTable();
                    csvImportForm.classList.remove('hidden');
                } catch (err) {
                    showCsvError('上传或解析 CSV 失败，请检查网络连接后重试。');
                } finally {
                    csvParseBtn.disabled = false;
                    csvParseBtn.textContent = oldLabel;
                }
            });

            csvChannelEl.addEventListener('change', () => {
                const saved = getSavedChannelMultiplier(csvChannelEl.value);
                csvMultiplierEl.value = formatMultiplier(saved);
                csvMultiplierHintEl.textContent = csvChannelEl.value
                    ? `已加载该渠道倍率 ×${formatMultiplier(saved)}（导入时自动保存）`
                    : '导入时自动保存到该渠道';
                csvMultiplierHintEl.className = 'text-xs text-gray-400 mt-0.5';
                if (csvState) {
                    renderCsvTable();
                    refreshBatchLocal();
                }
            });
            csvWindowStartEl.addEventListener('change', refreshBatchLocal);
            csvWindowEndEl.addEventListener('change', refreshBatchLocal);
            csvRefreshLocalBtn.addEventListener('click', refreshBatchLocal);
            csvCostColEl.addEventListener('change', () => {
                if (csvState) {
                    renderCsvTable();
                }
            });
            csvMultiplierEl.addEventListener('input', () => {
                csvMultiplierHintEl.textContent = '导入或点「仅保存」将持久化该渠道倍率';
                csvMultiplierHintEl.className = 'text-xs text-gray-500 mt-0.5';
                if (csvState) {
                    renderCsvTable();
                }
            });
            saveCsvMultiplierBtn.addEventListener('click', () => {
                persistChannelMultiplier(
                    csvChannelEl.value,
                    csvMultiplierEl.value,
                    csvMultiplierHintEl,
                    saveCsvMultiplierBtn
                );
            });

            csvSelectAllEl.addEventListener('change', () => {
                if (!csvState) {
                    return;
                }
                const rows = buildAggregatedCsvRows();
                rows.forEach(r => {
                    csvState.checkedModels[r.csv_model] = csvSelectAllEl.checked;
                });
                renderCsvTable();
            });

            csvImportForm.addEventListener('submit', (e) => {
                clearCsvError();
                if (!csvState || !csvChannelEl.value) {
                    e.preventDefault();
                    showCsvError('请先选择渠道并解析 CSV 文件。');
                    return;
                }
                const rows = buildAggregatedCsvRows().filter(r => r.checked && r.target_model !== '');
                if (rows.length === 0) {
                    e.preventDefault();
                    showCsvError('请至少勾选一个有效的模型进行导入。');
                    return;
                }

                csvSubmitChannelEl.value = csvChannelEl.value;
                csvSubmitItemsContainer.textContent = '';

                rows.forEach((row, idx) => {
                    const fields = {
                        model_name: row.target_model,
                        upstream_raw_cost: row.raw_cost.toFixed(6),
                        upstream_request_count: String(row.request_count ?? row.row_count ?? 0),
                        upstream_tokens: String(row.upstream_tokens),
                    };
                    Object.entries(fields).forEach(([k, v]) => {
                        const hidden = document.createElement('input');
                        hidden.type = 'hidden';
                        hidden.name = `items[${idx}][${k}]`;
                        hidden.value = v;
                        csvSubmitItemsContainer.appendChild(hidden);
                    });
                });

                csvImportSubmitBtn.disabled = true;
                csvImportSubmitBtn.textContent = '导入中...';
            });

            @include('admin.channel-costs.supplier-script')

            // 趋势图初始化
            const trendData = @json($trend);
            const trendCanvas = document.getElementById('costTrendChart');
            if (trendCanvas && trendData.labels && trendData.labels.length > 0) {
                const palette = [
                    '#1D93AB', '#D97706', '#059669', '#DC2626',
                    '#4F46E5', '#9333EA', '#0284C7', '#B45309'
                ];
                let currentMetric = 'profit_rates';

                function buildDatasets(metricKey) {
                    return trendData.series.map((s, idx) => ({
                        label: s.label,
                        data: s[metricKey],
                        borderColor: palette[idx % palette.length],
                        backgroundColor: palette[idx % palette.length],
                        tension: 0.25,
                        spanGaps: true,
                        pointRadius: 4,
                        pointHoverRadius: 6,
                        fill: false,
                        metaSeries: s,
                    }));
                }

                const chart = new Chart(trendCanvas, {
                    type: 'line',
                    data: {
                        labels: trendData.labels,
                        datasets: buildDatasets(currentMetric),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { position: 'top' },
                            tooltip: {
                                callbacks: {
                                    label: ctx => {
                                        const i = ctx.dataIndex;
                                        const s = ctx.dataset.metaSeries;
                                        const rate = s.profit_rates[i];
                                        const upUnit = s.upstream_unit_costs[i];
                                        const upCost = s.upstream_costs[i];
                                        const locCost = s.local_costs[i];
                                        if (currentMetric === 'profit_rates') {
                                            const rateText = rate === null ? '-' : `${Number(rate).toFixed(2)}%`;
                                            return `${ctx.dataset.label}: 利润率 ${rateText}（我方 $${formatAmount(locCost)} / 上游 $${formatAmount(upCost)}）`;
                                        }
                                        const unitText = upUnit === null ? '-' : `$${formatAmount(upUnit)}/1M`;
                                        return `${ctx.dataset.label}: 上游 ${unitText}（利润率 ${rate === null ? '-' : Number(rate).toFixed(2) + '%'}）`;
                                    }
                                }
                            }
                        },
                        scales: {
                            y: {
                                title: { display: true, text: '利润比例 (%)' },
                                ticks: {
                                    callback: v => currentMetric === 'profit_rates' ? `${v}%` : `$${formatAmount(v)}`
                                }
                            }
                        }
                    }
                });

                const metricBtns = document.querySelectorAll('.trend-metric-btn');
                metricBtns.forEach(btn => {
                    btn.addEventListener('click', () => {
                        const next = btn.dataset.metric;
                        if (next === currentMetric) {
                            return;
                        }
                        currentMetric = next;
                        metricBtns.forEach(b => {
                            const active = b.dataset.metric === currentMetric;
                            b.classList.toggle('alz-btn-active', active);
                            b.classList.toggle('bg-white', !active);
                            b.classList.toggle('text-gray-700', !active);
                            b.classList.toggle('border-gray-300', !active);
                            b.classList.toggle('alz-btn-day', !active);
                        });
                        chart.data.datasets = buildDatasets(currentMetric);
                        chart.options.scales.y.title.text = currentMetric === 'profit_rates'
                            ? '利润比例 (%)'
                            : '上游单位成本 ($/百万 Tokens)';
                        chart.update();
                    });
                });
            }
        })();
    </script>
</body>
</html>
