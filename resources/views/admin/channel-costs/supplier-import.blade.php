<div id="supplierPanel" class="space-y-4 text-sm">
    <div class="flex flex-wrap gap-3 items-end">
        <label class="flex-1" style="min-width: 13rem">
            <span class="block mb-1 font-medium">上游供应商</span>
            <select id="supplierSelect" class="alz-input w-full">
                @if (count($suppliers) > 1)
                    <option value="" disabled selected>请选择供应商</option>
                @endif
                <option value="new">＋ 新建供应商</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}">{{ $supplier->name }} · {{ $supplier->prefix }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex-1 min-w-0" style="flex-basis: 18rem">
            <span class="block mb-1 font-medium">上游消费明细 / 汇总 CSV</span>
            <input id="supplierFile" type="file" accept=".csv,.txt,text/csv" class="alz-input text-xs w-full">
        </label>
        <button id="supplierParse" type="button" class="alz-btn disabled:opacity-50">解析并核对</button>
    </div>

    <details id="supplierConfig" class="border alz-divider rounded-md px-4 py-3 bg-gray-50">
        <summary class="cursor-pointer alz-link font-medium" id="supplierCaption">配置供应商渠道</summary>
        <form id="supplierForm" class="space-y-3 mt-4">
            <div class="grid gap-3 sm:grid-cols-2">
                <label>供应商名称
                    <input type="text" required maxlength="80" id="supplierName" class="alz-input w-full mt-1" placeholder="如 PIK">
                </label>
                <label>渠道名称前缀
                    <input type="text" required maxlength="80" id="supplierPrefix" class="alz-input w-full mt-1" placeholder="如 pik-">
                </label>
            </div>
            <div class="text-xs text-gray-500">按前缀自动勾选，忽略大小写。可手动增减渠道，之后新建的同前缀渠道也会自动加入。</div>
            <div id="supplierChannels" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 text-xs max-h-48 overflow-auto"></div>
            <div class="flex items-center flex-wrap gap-3">
                <button class="alz-btn" id="supplierSave">保存供应商</button>
                <button type="button" class="alz-link" id="supplierReset">取消更改</button>
                <span class="text-xs text-gray-500" id="supplierCount"></span>
            </div>
        </form>
    </details>
    <div class="text-xs text-gray-500">使用 API Key Name 区分渠道。账单金额采用 Billed Cost，已含上游倍率，仅再乘本站配置的渠道采购倍率。请勿上传密钥原文。</div>
    <div id="supplierMessage" class="text-sm" role="status" aria-live="polite"></div>

    <form id="supplierReview" hidden class="space-y-4">
        <div class="rounded-md bg-blue-50 text-blue-900 p-3 space-y-3">
            <p id="supplierSummary" class="font-medium break-words"></p>
            <div class="flex items-end flex-wrap gap-3 text-xs">
                <label>开始（含）
                    <input type="datetime-local" id="supplierStart" class="alz-input block mt-1" required>
                </label>
                <label>结束（不含）
                    <input type="datetime-local" id="supplierEnd" class="alz-input block mt-1" required>
                </label>
                <button type="button" class="alz-link py-2 font-medium" id="supplierRefresh">重新核对本站日志</button>
            </div>
            <p class="text-xs">调整时间只影响本站日志查询。上游金额按整份文件计算。</p>
        </div>

        <div class="space-y-2">
            <h3 class="font-semibold">分配渠道</h3>
            <p class="text-xs text-gray-500">先按 Key 批量指定渠道，再按模型调整。点击采纳可使用同期唯一的候选渠道。未分配的费用仅计入供应商。</p>
            <div class="hidden lg:grid grid-cols-4 text-xs text-gray-500 px-3 gap-2">
                <span>上游模型 / 请求 / 金额</span><span>本站渠道</span><span>本站模型（可修改）</span><span>匹配依据</span>
            </div>
            <div id="supplierGroups" class="space-y-3"></div>
            <datalist id="supplierModels"></datalist>
        </div>
        <div>
            <h3 class="font-semibold">渠道核算预览</h3>
            <p class="text-xs text-gray-500 mt-1">相同渠道和本站模型合并核算。黄色行表示本站同期未找到请求，请核对映射和时间。</p>
        </div>
        <div class="overflow-x-auto border rounded-md alz-divider">
            <table class="text-xs w-full whitespace-nowrap text-right">
                <thead class="alz-thead"><tr>
                    @foreach (['渠道 / 本站模型', '上游请求', '本站请求', '账单 × 采购倍率', '上游实际', '本站收入', '毛利', '毛利率'] as $label)
                        <th class="p-3 font-medium {{ $loop->first ? 'text-left' : '' }}">{{ $label }}</th>
                    @endforeach
                </tr></thead>
                <tbody class="divide-y alz-divider" id="supplierPreview"></tbody>
            </table>
        </div>
        <div class="text-right font-medium text-sm" id="supplierTotals"></div>
        <label class="block">
            <input id="supplierNote" class="alz-input w-full" type="text" maxlength="500" placeholder="批量备注（可选）">
        </label>
        <label id="supplierReplaceBox" hidden class="bg-yellow-50 text-yellow-900 p-3 rounded-md">
            <input type="checkbox" id="supplierReplace"> 已有相同时间窗口的账单，确认整单替换其渠道记录及未分配费用
        </label>
        <div class="flex items-center justify-between flex-wrap gap-3">
            <label><input id="supplierRemember" type="checkbox" checked> 记住 Key 和模型分配（包括仅计入供应商）</label>
            <button type="submit" id="supplierImport" class="alz-btn disabled:opacity-50">确认导入账单</button>
        </div>
        <div id="supplierImportError" role="alert" class="text-red-700 text-sm"></div>
    </form>
</div>
