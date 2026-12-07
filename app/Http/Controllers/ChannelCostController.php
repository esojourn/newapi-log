<?php

namespace App\Http\Controllers;

use App\Models\ChannelCostRecord;
use App\Services\ChannelCostCsvParser;
use App\Services\ChannelCostService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 渠道 × 模型上游实际成本录入与比对控制器。
 * 所有路由均在 admin 中间件保护下，普通 API Key 用户不可访问。
 */
class ChannelCostController extends Controller
{
    private ChannelCostService $service;
    private ChannelCostCsvParser $csvParser;

    public function __construct(ChannelCostService $service, ChannelCostCsvParser $csvParser)
    {
        $this->middleware('admin');
        $this->service = $service;
        $this->csvParser = $csvParser;
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'channel_id' => 'nullable|integer|min:1',
            'model_name' => 'nullable|string|max:255',
        ]);

        $channelId = isset($filters['channel_id']) ? (int) $filters['channel_id'] : null;
        $modelName = isset($filters['model_name']) && trim($filters['model_name']) !== ''
            ? trim($filters['model_name'])
            : null;

        $channels = $this->service->listChannels();
        $candidateModels = $this->service->listCandidateModels();
        $recordedModels = $this->service->listRecordedModels();
        $board = $this->service->buildComparisonBoard($channelId, $modelName);
        $trend = $this->service->buildTrendSeries($channelId, $modelName);

        $records = ChannelCostRecord::query()
            ->when($channelId !== null, fn ($q) => $q->where('channel_id', $channelId))
            ->when($modelName !== null, fn ($q) => $q->where('model_name', $modelName))
            ->orderByDesc('queried_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $channelNameMap = [];
        foreach ($channels as $ch) {
            $channelNameMap[$ch['id']] = $ch['name'];
        }

        return response()->view('admin.channel-costs', [
            'channels' => $channels,
            'channelNameMap' => $channelNameMap,
            'candidateModels' => $candidateModels,
            'recordedModels' => $recordedModels,
            'comparisonRows' => $board['rows'],
            'summary' => $board['summary'],
            'trend' => $trend,
            'records' => $records,
            'filters' => [
                'channel_id' => $channelId,
                'model_name' => $modelName,
            ],
            'defaultQueriedAt' => Carbon::now()->format('Y-m-d\TH:i'),
            'windowDays' => ChannelCostRecord::DEFAULT_WINDOW_DAYS,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * 录入表单的实时预览接口：返回指定渠道在 7 天窗口内的活跃模型，以及选定模型时的我方消耗与试算指标。
     */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'channel_id' => 'required|integer|min:1',
            'queried_at' => 'required|string|max:32',
            'model_name' => 'nullable|string|max:255',
            'upstream_cost' => 'nullable|numeric|min:0|max:10000000',
        ]);

        try {
            $window = $this->service->resolveWindow($data['queried_at'], ChannelCostRecord::DEFAULT_WINDOW_DAYS);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['queried_at' => [$e->getMessage()]],
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        $channelId = (int) $data['channel_id'];
        $modelName = trim((string) ($data['model_name'] ?? ''));

        $channelModels = $this->service->listChannelModels(
            $channelId,
            $window['window_start_at'],
            $window['window_end_at']
        );

        $usage = null;
        $metrics = null;
        if ($modelName !== '') {
            $usage = $this->service->queryLocalUsage(
                $channelId,
                $modelName,
                $window['window_start_at'],
                $window['window_end_at']
            );
            if (isset($data['upstream_cost']) && $data['upstream_cost'] !== '') {
                $metrics = ChannelCostRecord::calculateMetrics(
                    (float) $usage['local_cost'],
                    (float) $data['upstream_cost'],
                    (int) $usage['total_tokens'],
                    (int) $usage['cache_tokens'],
                    (int) $usage['total_input_tokens']
                );
            }
        }

        return response()->json([
            'window' => [
                'days' => $window['window_days'],
                'start' => $window['window_start_at']->format('Y-m-d H:i:s'),
                'end' => $window['window_end_at']->format('Y-m-d H:i:s'),
                'label' => $window['label'],
            ],
            'channel_models' => $channelModels,
            'usage' => $usage,
            'metrics' => $metrics,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * 上传并解析上游明细 CSV，按 (API Key, Model) 聚合并返回同期我方消费与重复提示（不落库）。
     */
    public function csvPreview(Request $request)
    {
        $data = $request->validate([
            'channel_id' => ['bail', 'required', 'integer', 'min:1', function ($attribute, $value, $fail) {
                if (!$this->service->channelExistsInUpstreamOrLogs((int) $value)) {
                    $fail('所选渠道不存在，请重新选择。');
                }
            }],
            'csv_file' => ['bail', 'required', 'file', 'max:20480', function ($attribute, $value, $fail) {
                $ext = strtolower((string) $value->getClientOriginalExtension());
                if (!in_array($ext, ['csv', 'txt'], true)) {
                    $fail('请上传 .csv 格式的消费明细文件。');
                }
            }],
        ], [
            'channel_id.required' => '请先选择上游渠道。',
            'csv_file.required' => '请选择要上传的 CSV 文件。',
            'csv_file.file' => '上传的 CSV 文件无效。',
            'csv_file.max' => 'CSV 文件大小不能超过 20 MB。',
        ]);

        $file = $request->file('csv_file');
        try {
            $parsed = $this->csvParser->parse($file->getRealPath(), $file->getClientOriginalName());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['csv_file' => [$e->getMessage()]],
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        $channelId = (int) $data['channel_id'];
        $tz = config('app.timezone');
        $windowStart = Carbon::createFromFormat('Y-m-d H:i:s', $parsed['suggested_window']['start'], $tz);
        $windowEnd = Carbon::createFromFormat('Y-m-d H:i:s', $parsed['suggested_window']['end'], $tz);

        $modelNames = array_values(array_unique(array_map(
            fn (array $g) => $g['csv_model'],
            $parsed['groups']
        )));

        $localUsageByModel = $this->service->queryLocalUsageByModels($channelId, $modelNames, $windowStart, $windowEnd);
        $channelModels = $this->service->listChannelModels($channelId, $windowStart, $windowEnd);
        $existingModels = $this->service->findExistingWindowRecordMap($channelId, $modelNames, $windowStart, $windowEnd);

        return response()->json([
            'parsed' => $parsed,
            'channel_models' => $channelModels,
            'local_usage_by_model' => $localUsageByModel,
            'existing_models' => $existingModels,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * CSV 预览中修改渠道、统计起止时间或映射的我方模型名时，轻量刷新我方同期消费与重复标记（无需重传 CSV）。
     */
    public function batchPreview(Request $request)
    {
        $data = $request->validate([
            'channel_id' => ['bail', 'required', 'integer', 'min:1', function ($attribute, $value, $fail) {
                if (!$this->service->channelExistsInUpstreamOrLogs((int) $value)) {
                    $fail('所选渠道不存在，请重新选择。');
                }
            }],
            'window_start_at' => 'required|string|max:32',
            'window_end_at' => 'required|string|max:32',
            'model_names' => 'nullable|array|max:200',
            'model_names.*' => 'nullable|string|max:255',
        ]);

        try {
            $window = $this->service->resolveCustomWindow($data['window_start_at'], $data['window_end_at']);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['window_end_at' => [$e->getMessage()]],
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        $channelId = (int) $data['channel_id'];
        $modelNames = array_values(array_unique(array_filter(
            array_map(fn ($m) => trim((string) $m), $data['model_names'] ?? []),
            fn (string $m) => $m !== ''
        )));

        $localUsageByModel = $this->service->queryLocalUsageByModels(
            $channelId,
            $modelNames,
            $window['window_start_at'],
            $window['window_end_at']
        );
        $channelModels = $this->service->listChannelModels(
            $channelId,
            $window['window_start_at'],
            $window['window_end_at']
        );
        $existingModels = $this->service->findExistingWindowRecordMap(
            $channelId,
            $modelNames,
            $window['window_start_at'],
            $window['window_end_at']
        );

        return response()->json([
            'window' => [
                'days' => $window['window_days'],
                'start' => $window['window_start_at']->format('Y-m-d H:i:s'),
                'end' => $window['window_end_at']->format('Y-m-d H:i:s'),
                'start_input' => $window['window_start_at']->format('Y-m-d\TH:i'),
                'end_input' => $window['window_end_at']->format('Y-m-d\TH:i'),
                'label' => $window['label'],
            ],
            'channel_models' => $channelModels,
            'local_usage_by_model' => $localUsageByModel,
            'existing_models' => $existingModels,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * 批量确认导入 CSV 汇总记录；我方消费全部由服务端按原窗口重新聚合。
     */
    public function import(Request $request)
    {
        $data = $request->validate([
            'channel_id' => ['bail', 'required', 'integer', 'min:1', function ($attribute, $value, $fail) {
                if (!$this->service->channelExistsInUpstreamOrLogs((int) $value)) {
                    $fail('所选渠道不存在，请重新选择。');
                }
            }],
            'window_start_at' => 'required|string|max:32',
            'window_end_at' => 'required|string|max:32',
            'duplicate_mode' => 'nullable|in:update,skip,create',
            'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:200',
            'items.*.model_name' => 'required|string|max:255',
            'items.*.upstream_cost' => 'required|numeric|min:0|max:10000000',
            'items.*.upstream_request_count' => 'nullable|integer|min:0|max:100000000',
            'items.*.upstream_tokens' => 'nullable|integer|min:0',
            'items.*.note' => 'nullable|string|max:500',
        ], [
            'channel_id.required' => '请选择上游渠道。',
            'window_start_at.required' => '请填写统计开始时间。',
            'window_end_at.required' => '请填写统计结束时间。',
            'items.required' => '请至少勾选一个模型进行导入。',
            'items.min' => '请至少勾选一个模型进行导入。',
            'items.*.model_name.required' => '所选条目缺少我方模型名称。',
            'items.*.upstream_cost.required' => '所选条目缺少上游消费金额。',
            'items.*.upstream_cost.numeric' => '上游消费金额必须是有效数字。',
            'items.*.upstream_cost.min' => '上游消费金额不能为负数。',
        ]);

        try {
            $window = $this->service->resolveCustomWindow($data['window_start_at'], $data['window_end_at']);
        } catch (InvalidArgumentException $e) {
            return back()
                ->withErrors(['window_end_at' => $e->getMessage()])
                ->withInput();
        }

        if ($window['window_end_at']->gt(Carbon::now()->addDay()->startOfDay())) {
            return back()
                ->withErrors(['window_end_at' => '统计结束时间不能晚于今日末尾。'])
                ->withInput();
        }

        $stats = $this->service->importBatch(
            (int) $data['channel_id'],
            $window['window_start_at'],
            $window['window_end_at'],
            $data['items'],
            (string) ($data['duplicate_mode'] ?? 'update'),
            $data['note'] ?? null
        );

        $parts = [];
        if ($stats['created'] > 0) {
            $parts[] = "新增 {$stats['created']} 条";
        }
        if ($stats['updated'] > 0) {
            $parts[] = "更新 {$stats['updated']} 条";
        }
        if ($stats['skipped'] > 0) {
            $parts[] = "跳过 {$stats['skipped']} 条";
        }

        return redirect()
            ->route('admin.channel-costs', array_filter([
                'channel_id' => $request->input('filter_channel_id'),
                'model_name' => $request->input('filter_model_name'),
            ]))
            ->with('status', sprintf(
                'CSV 导入完成（%s，窗口 %s，约 %d 天）：%s。',
                $stats['channel_name'],
                $window['label'],
                $stats['window_days'],
                implode('、', $parts) ?: '无变更'
            ));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'channel_id' => ['bail', 'required', 'integer', 'min:1', function ($attribute, $value, $fail) {
                if (!$this->service->channelExistsInUpstreamOrLogs((int) $value)) {
                    $fail('所选渠道不存在，请重新选择。');
                }
            }],
            'queried_at' => ['bail', 'required', 'string', 'max:32', function ($attribute, $value, $fail) {
                try {
                    $window = $this->service->resolveWindow((string) $value, ChannelCostRecord::DEFAULT_WINDOW_DAYS);
                } catch (InvalidArgumentException $e) {
                    $fail($e->getMessage());

                    return;
                }
                if ($window['queried_at']->gt(Carbon::now()->endOfDay())) {
                    $fail('查询时间点不能晚于今天。');
                }
            }],
            'model_name' => 'required|string|max:255',
            'upstream_cost' => 'required|numeric|min:0|max:10000000',
            'note' => 'nullable|string|max:500',
        ], [
            'channel_id.required' => '请选择上游渠道。',
            'queried_at.required' => '请输入查询时间点日期。',
            'model_name.required' => '请指定模型名称。',
            'upstream_cost.required' => '请输入上游最近 7 天消费金额。',
            'upstream_cost.numeric' => '上游消费金额必须是有效数字。',
            'upstream_cost.min' => '上游消费金额不能为负数。',
        ]);

        $record = $this->service->createRecord(
            (int) $data['channel_id'],
            trim($data['model_name']),
            (string) $data['queried_at'],
            (float) $data['upstream_cost'],
            $data['note'] ?? null,
            ChannelCostRecord::DEFAULT_WINDOW_DAYS
        );

        $metrics = $record->metrics();
        $profitRateText = $metrics['profit_rate'] === null
            ? '我方同期无消费'
            : '利润率 ' . number_format($metrics['profit_rate'], 2) . '%';

        return redirect()
            ->route('admin.channel-costs', array_filter([
                'channel_id' => $request->input('filter_channel_id'),
                'model_name' => $request->input('filter_model_name'),
            ]))
            ->with('status', sprintf(
                '已保存「%s · %s」最近 %d 天成本比对：我方 $%s，上游 $%s，毛利 $%s（%s）。',
                $record->channel_name,
                $record->model_name,
                $record->window_days,
                number_format($record->local_cost, 4),
                number_format($record->upstream_cost, 4),
                number_format($metrics['profit'], 4),
                $profitRateText
            ));
    }

    public function recalculate(Request $request, int $record)
    {
        $recordModel = ChannelCostRecord::findOrFail($record);
        $this->service->recalculateRecord($recordModel);
        $metrics = $recordModel->metrics();
        $profitRateText = $metrics['profit_rate'] === null
            ? '我方同期无消费'
            : '利润率 ' . number_format($metrics['profit_rate'], 2) . '%';

        return redirect()
            ->route('admin.channel-costs', array_filter([
                'channel_id' => $request->input('filter_channel_id'),
                'model_name' => $request->input('filter_model_name'),
            ]))
            ->with('status', sprintf(
                '已重新核算「%s · %s」：我方 $%s，上游 $%s，毛利 $%s（%s）。',
                $recordModel->channel_name,
                $recordModel->model_name,
                number_format($recordModel->local_cost, 4),
                number_format($recordModel->upstream_cost, 4),
                number_format($metrics['profit'], 4),
                $profitRateText
            ));
    }

    public function destroy(Request $request, int $record)
    {
        $recordModel = ChannelCostRecord::findOrFail($record);
        $label = $recordModel->channel_name . ' · ' . $recordModel->model_name;
        $recordModel->delete();

        return redirect()
            ->route('admin.channel-costs', array_filter([
                'channel_id' => $request->input('filter_channel_id'),
                'model_name' => $request->input('filter_model_name'),
            ]))
            ->with('status', "已删除「{$label}」的成本记录。");
    }
}
