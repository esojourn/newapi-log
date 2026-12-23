(() => {
    const el = name => document.getElementById('supplier' + name);
    const suppliers = new Map(@json($suppliers).map(s => [String(s.id), s]));
    const allChannels = @json($channels).filter(c => !c.deleted);
    const url = @json(route('admin.channel-costs.suppliers.save'));
    const select = el('Select');
    let preview = null;
    let dirty = false;
    let busy = false;

    function node(tag, className, text) {
        const element = document.createElement(tag);
        element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    async function post(path, body) {
        const headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken };
        if (!(body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
        }
        const response = await fetch(url + path, { method: 'POST', headers, body });
        if (response.redirected) throw new Error('登录已过期，请重新登录。');
        const result = await response.json();
        if (!response.ok) {
            throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || '操作失败，请重试。');
        }
        return result;
    }

    function message(text, error = false) {
        el('Message').className = error ? 'text-red-700' : 'text-green-700';
        el('Message').textContent = text;
    }

    function lock(value) {
        busy = value;
        ['Select', 'File', 'Form', 'Review', 'Parse', 'Refresh'].forEach(name => el(name).inert = value);
        el('Parse').disabled = value || dirty || !suppliers.has(select.value);
        el('Import').disabled = value || !preview || preview.windowChanged;
    }

    function resetPreview() {
        preview = null;
        el('Review').hidden = true;
        el('ImportError').textContent = '';
        el('Note').value = '';
        message('');
        lock(false);
    }

    function checkedIds() {
        return Array.from(el('Channels').querySelectorAll('input:checked'), input => Number(input.value));
    }

    function updateCount() {
        const count = checkedIds().length;
        el('Caption').textContent = (suppliers.has(select.value) ? '编辑渠道范围' : '新建供应商') + ' · 已选 ' + count + ' 个渠道';
        el('Count').textContent = dirty ? '配置有更改，请先保存' : '';
    }

    function renderChannels(saved) {
        const prefix = el('Prefix').value.trim().toLowerCase();
        el('Channels').replaceChildren();
        for (const ch of allChannels) {
            const label = node('label', 'flex gap-2 items-center py-1');
            const input = node('input', 'flex-shrink-0');
            input.type = 'checkbox';
            input.value = ch.id;
            const matched = prefix && ch.name.toLowerCase().startsWith(prefix);
            input.checked = (matched || saved?.included_ids.includes(ch.id)) && !saved?.excluded_ids.includes(ch.id);
            label.append(input, node('span', 'break-all', ch.name + ' #' + ch.id));
            el('Channels').append(label);
        }
        updateCount();
    }

    function loadSupplier() {
        const saved = suppliers.get(select.value);
        dirty = false;
        el('Config').hidden = !select.value;
        el('Config').open = select.value === 'new';
        el('Name').value = saved?.name || '';
        el('Prefix').value = saved?.prefix || '';
        renderChannels(saved);
        resetPreview();
    }

    select.addEventListener('change', loadSupplier);
    el('Reset').addEventListener('click', loadSupplier);
    el('File').addEventListener('change', resetPreview);
    el('Form').addEventListener('input', event => {
        dirty = true;
        resetPreview();
        if (event.target === el('Prefix')) renderChannels();
        updateCount();
    });
    el('Form').addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        lock(true);
        try {
            const { supplier } = await post('', {
                id: suppliers.get(select.value)?.id, name: el('Name').value, prefix: el('Prefix').value, channel_ids: checkedIds(),
            });
            const id = String(supplier.id);
            if (!suppliers.has(id)) select.add(new Option('', id));
            suppliers.set(id, supplier);
            select.value = id;
            select.selectedOptions[0].text = supplier.name + ' · ' + supplier.prefix;
            loadSupplier();
            const heading = document.querySelector('#supplier-report-' + id + ' .font-semibold');
            if (heading) heading.textContent = supplier.name;
            message('供应商配置已保存。');
        } catch (error) {
            message(error.message, true);
        } finally {
            lock(false);
        }
    });

    function channelSelect(label, id, emptyText) {
        const field = node('select', 'alz-input w-full text-xs');
        field.setAttribute('aria-label', label);
        field.add(new Option(emptyText, ''));
        for (const ch of preview.channels) {
            field.add(new Option(ch.name + ' #' + ch.id, ch.id));
        }
        field.value = id || '';
        return field;
    }

    function renderGroups() {
        const byKey = new Map();
        for (const row of preview.parsed.groups) {
            if (!byKey.has(row.api_key)) byKey.set(row.api_key, []);
            byKey.get(row.api_key).push(row);
        }
        el('Groups').replaceChildren();
        el('Models').replaceChildren();
        new Set(preview.usage.map(item => item.model).concat(baseCandidateModels))
            .forEach(model => el('Models').append(new Option(model, model)));

        for (const [key, rows] of byKey) {
            const box = node('div', 'border rounded-md alz-divider overflow-hidden');
            const heading = node('div', 'alz-thead px-3 py-2 flex items-center justify-between flex-wrap gap-2');
            heading.append(node('span', 'font-semibold break-all', (key || '无 Key 名称') + ' · ' + rows.length + ' 个模型'));
            if (key) {
                const defaults = channelSelect(key + ' 默认渠道', rows[0].key_channel_id, '按模型分配');
                defaults.style.width = 'auto';
                defaults.style.maxWidth = '100%';
                defaults.addEventListener('change', () => {
                    for (const row of rows) {
                        row.key_channel_id = Number(defaults.value) || null;
                        if (row.key_channel_id) {
                            row.channel_id = row.key_channel_id;
                            row.match = '按 Key 分配';
                        }
                    }
                    renderGroups();
                    renderTotals();
                });
                const bulk = node('label', 'flex gap-2 items-center text-xs min-w-0');
                bulk.append(node('span', 'whitespace-nowrap', '整个 Key'), defaults);
                heading.append(bulk);
            }
            box.append(heading);
            for (const row of rows) {
                const line = node('div', 'grid gap-2 sm:grid-cols-2 lg:grid-cols-4 border-t alz-divider px-3 py-2 items-center text-xs');
                const source = node('div', 'break-all font-medium', row.csv_model);
                source.append(node('div', 'text-gray-500 mt-1', row.request_count + ' 次 · $' + formatAmount(row.billed_cost)));
                const channel = channelSelect(row.csv_model + ' 渠道', row.channel_id, '仅计入供应商');
                const status = node('div', 'text-xs');
                function showMatch() {
                    status.replaceChildren();
                    status.className = row.channel_id ? 'text-green-700' : 'text-yellow-700';
                    status.textContent = row.match;
                    if (!row.channel_id && row.suggested_id) {
                        const suggested = preview.channelMap.get(row.suggested_id);
                        const button = node('button', 'alz-link ml-2 hover:underline break-all', '采纳 ' + suggested.name + ' #' + suggested.id);
                        button.type = 'button';
                        button.addEventListener('click', () => {
                            channel.value = row.suggested_id;
                            channel.dispatchEvent(new Event('change'));
                        });
                        status.append(button);
                    }
                }
                showMatch();
                channel.addEventListener('change', () => {
                    row.channel_id = Number(channel.value) || null;
                    row.match = row.channel_id ? '手动分配' : '未分配';
                    showMatch();
                    renderTotals();
                });
                const target = node('input', 'alz-input w-full text-xs');
                target.setAttribute('aria-label', row.csv_model + ' 本站模型');
                target.setAttribute('list', 'supplierModels');
                target.value = row.target_model;
                target.maxLength = 255;
                target.required = true;
                target.placeholder = '本站模型';
                target.addEventListener('input', () => {
                    row.target_model = target.value.trim();
                    renderTotals();
                });
                line.append(source, channel, target, status);
                box.append(line);
            }
            el('Groups').append(box);
        }
    }

    const pair = (id, model) => JSON.stringify([id, model]);
    const roundBill = value => Math.round((value + Number.EPSILON) * 1e8) / 1e8;
    function renderTotals() {
        const merged = new Map();
        let pending = 0, pendingCount = 0, cost = 0, local = 0;
        for (const row of preview.parsed.groups) {
            if (!row.channel_id) {
                pending += row.billed_cost;
                pendingCount++;
                continue;
            }
            const id = pair(row.channel_id, row.target_model);
            if (!merged.has(id)) {
                merged.set(id, { channel: preview.channelMap.get(row.channel_id), model: row.target_model, raw: 0, requests: 0 });
            }
            const item = merged.get(id);
            item.raw += row.billed_cost;
            item.requests += row.request_count;
        }
        el('Preview').replaceChildren();
        for (const [id, item] of merged) {
            const used = preview.local.get(id);
            const amount = roundBill(roundBill(item.raw) * item.channel.upstream_multiplier);
            const income = used?.local_cost || 0;
            const tr = node('tr', 'alz-tr');
            const values = [
                item.channel.name + ' #' + item.channel.id + ' / ' + item.model, item.requests, used?.requests || 0,
                '$' + formatAmount(item.raw) + ' × ' + formatMultiplier(item.channel.upstream_multiplier),
                '$' + formatAmount(amount), '$' + formatAmount(income), formatSignedDollar(income - amount),
                income ? ((income - amount) / income * 100).toFixed(2) + '%' : '—',
            ];
            values.forEach((value, i) => tr.append(node('td', 'p-3 ' + (i === 0 ? 'text-left' : ''), value)));
            if (!used) tr.classList.add('bg-yellow-50');
            el('Preview').append(tr);
            cost += amount;
            local += income;
        }
        el('Totals').textContent = merged.size + ' 组渠道记录 · 本站收入 $' + formatAmount(local)
            + ' · 上游合计 $' + formatAmount(cost + pending)
            + (pendingCount ? '（含未分配 ' + pendingCount + ' 组 $' + formatAmount(pending) + '，整单毛利待核对）'
                : ' · 毛利 ' + formatSignedDollar(local - cost));
    }

    function upload(withWindow) {
        const body = new FormData();
        body.set('csv_file', el('File').files[0]);
        if (withWindow) {
            body.set('window_start_at', el('Start').value);
            body.set('window_end_at', el('End').value);
        }
        return body;
    }

    async function parse(refresh) {
        if (busy || dirty || !suppliers.has(select.value)) return;
        if (!el('File').files.length) return message('请选择 CSV 文件。', true);
        if (refresh && (!el('Start').reportValidity() || !el('End').reportValidity())) return;
        lock(true);
        message('正在核对账单和本站日志…');
        try {
            const data = await post('/' + select.value + '/preview', upload(refresh));
            const parsed = data.parsed;
            if (refresh) {
                parsed.groups.forEach((row, i) => {
                    const old = preview.parsed.groups[i];
                    if (old && old.api_key === row.api_key && old.csv_model === row.csv_model
                        && (!old.channel_id || data.channels.some(ch => ch.id === old.channel_id))) {
                        row.channel_id = old.channel_id;
                        row.key_channel_id = old.key_channel_id;
                        row.target_model = old.target_model;
                        if (old.channel_id) row.match = old.match;
                    }
                });
            } else {
                el('Start').value = parsed.suggested_window.start_input;
                el('End').value = parsed.suggested_window.end_input;
            }
            preview = data;
            preview.channelMap = new Map(data.channels.map(ch => [ch.id, ch]));
            preview.local = new Map(data.usage.map(item => [pair(item.channel_id, item.model), item]));
            el('Summary').textContent = parsed.file_name + ' · ' + parsed.request_count + ' 次请求 · '
                + parsed.groups.length + ' 组 · 账单 $' + formatAmount(parsed.total_billed_cost);
            el('ReplaceBox').hidden = !data.existing_bill_id;
            el('Replace').checked = false;
            el('Replace').required = !!data.existing_bill_id;
            el('ImportError').textContent = '';
            renderGroups();
            renderTotals();
            el('Review').hidden = false;
            message(parsed.skipped_rows ? '未计入 ' + parsed.skipped_rows + ' 行无效记录，请核对文件。' : '', parsed.skipped_rows > 0);
        } catch (error) {
            message(error.message, true);
        } finally {
            lock(false);
        }
    }

    el('Parse').addEventListener('click', () => parse(false));
    el('Refresh').addEventListener('click', () => parse(true));
    for (const field of [el('Start'), el('End')]) {
        field.addEventListener('input', () => {
            preview.windowChanged = true;
            el('Import').disabled = true;
            message('时间已变更，请重新核对本站日志。', true);
        });
    }
    el('Review').addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !preview || preview.windowChanged) return;
        const body = upload(true);
        body.set('choices', JSON.stringify(preview.parsed.groups.map(row => ({
            key: row.api_key, model: row.csv_model, channel_id: row.channel_id,
            key_channel_id: row.key_channel_id, target_model: row.target_model,
            multiplier: preview.channelMap.get(row.channel_id)?.upstream_multiplier,
        }))));
        body.set('remember', el('Remember').checked ? '1' : '0');
        body.set('note', el('Note').value);
        if (preview.existing_bill_id && el('Replace').checked) body.set('replace_bill_id', preview.existing_bill_id);
        lock(true);
        el('ImportError').textContent = '';
        el('Import').textContent = '正在导入…';
        try {
            const result = await post('/' + select.value + '/import', body);
            location.href = @json(route('admin.channel-costs')) + '?bill_id=' + result.bill_id + '#supplier-report-' + select.value;
        } catch (error) {
            el('ImportError').textContent = error.message;
            el('Import').textContent = '确认导入账单';
            lock(false);
        }
    });
    if (suppliers.size === 1) select.value = suppliers.keys().next().value;
    loadSupplier();
})();
