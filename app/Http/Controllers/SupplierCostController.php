<?php

namespace App\Http\Controllers;

use App\Models\ChannelCostBill;
use App\Models\ChannelCostSupplier;
use App\Services\ChannelCostCsvParser;
use App\Services\ChannelCostService;
use App\Services\SupplierCostService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SupplierCostController extends Controller
{
    public function __construct(
        private SupplierCostService $suppliers,
        private ChannelCostService $costs,
        private ChannelCostCsvParser $parser
    ) {
        $this->middleware('admin');
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'name' => 'required|string|max:80',
            'prefix' => 'required|string|max:80',
            'channel_ids' => 'required|array|min:1',
            'channel_ids.*' => 'integer|min:1|distinct',
        ], [
            'channel_ids.required' => '请至少选择一个渠道。',
            'channel_ids.min' => '请至少选择一个渠道。',
        ]);

        try {
            $supplier = $this->suppliers->configure($data);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['supplier' => $e->getMessage()]);
        }

        return response()->json(['supplier' => $supplier]);
    }

    public function preview(Request $request, int $supplier)
    {
        $supplier = ChannelCostSupplier::findOrFail($supplier);
        [$parsed, $window] = $this->parse($request);

        return response()->json($this->suppliers->preview($supplier, $parsed, $window))
            ->header('Cache-Control', 'no-store, private');
    }

    public function import(Request $request, int $supplier)
    {
        $supplier = ChannelCostSupplier::findOrFail($supplier);
        $data = $request->validate([
            'choices' => 'required|json',
            'remember' => 'required|boolean',
            'replace_bill_id' => 'nullable|integer|min:1',
            'note' => 'nullable|string|max:500',
            'window_start_at' => 'required|string|max:32',
            'window_end_at' => 'required|string|max:32',
        ]);
        // 用一个 JSON 字段提交全部映射，避免 PHP max_input_vars 截断大账单。
        $choices = Validator::make(['choices' => json_decode($data['choices'], true)], [
            'choices' => 'required|array|min:1|max:500',
            'choices.*.key' => 'present|nullable|string|max:255',
            'choices.*.model' => 'required|string|max:255',
            'choices.*.channel_id' => 'present|nullable|integer|min:1',
            'choices.*.key_channel_id' => 'nullable|integer|min:1',
            'choices.*.multiplier' => 'nullable|numeric|min:0|max:1000',
            'choices.*.target_model' => 'required|string|max:255',
        ])->validate();
        $data['choices'] = $choices['choices'];
        [$parsed, $window] = $this->parse($request);
        if ($window['window_end_at']->gt(Carbon::now()->addDay()->startOfDay())) {
            throw ValidationException::withMessages(['window_end_at' => '统计结束时间不能晚于今日末尾。']);
        }

        try {
            $bill = $this->suppliers->import($supplier, $parsed, $window, $data);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['choices' => $e->getMessage()]);
        }
        $count = $bill->records()->count();
        $pending = count($bill->unassigned);
        $request->session()->flash('status', "{$supplier->name} 账单已导入，共 {$count} 条渠道记录，{$pending} 组仅计入供应商。");

        return response()->json(['bill_id' => $bill->id]);
    }

    private function parse(Request $request): array
    {
        $request->validate([
            'csv_file' => 'required|file|max:20480',
            'window_start_at' => 'nullable|required_with:window_end_at|string|max:32',
            'window_end_at' => 'nullable|required_with:window_start_at|string|max:32',
        ]);
        $file = $request->file('csv_file');
        if (!in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true)) {
            throw ValidationException::withMessages(['csv_file' => '请上传 CSV 或 TXT 账单。']);
        }

        try {
            $parsed = $this->parser->parse($file->getRealPath(), $file->getClientOriginalName(), true);
            $window = $this->costs->resolveCustomWindow(
                $request->input('window_start_at') ?? $parsed['suggested_window']['start_input'],
                $request->input('window_end_at') ?? $parsed['suggested_window']['end_input']
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['csv_file' => $e->getMessage()]);
        }

        return [$parsed, $window];
    }

    public function destroy(int $bill)
    {
        $bill = ChannelCostBill::findOrFail($bill);
        DB::connection('alerts')->transaction(function () use ($bill) {
            $bill->records()->delete();
            $bill->delete();
        });

        return redirect()->route('admin.channel-costs')->with('status', '已删除该窗口的供应商账单及关联渠道记录。');
    }
}
