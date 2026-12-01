(() => {
    const dialog = document.getElementById('parcel-runs');
    const trigger = document.getElementById('open-run');
    const form = document.getElementById('parcel-run-form');
    const weight = document.getElementById('parcel-weight');
    const weightError = document.getElementById('parcel-weight-error');
    const runStatus = document.getElementById('parcel-run-status');
    const receipt = document.getElementById('parcel-receipt');
    const title = document.getElementById('parcel-receipt-title');
    const quote = document.getElementById('parcel-receipt-quote');
    const steps = document.getElementById('parcel-receipt-steps');
    const history = document.getElementById('parcel-history');
    const historyStatus = document.getElementById('parcel-history-status');
    const money = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR', maximumFractionDigits: 2, minimumFractionDigits: 0});
    let receiptRequest = 0;

    async function request(action, options = {}, executionId = '') {
        const response = await fetch(APFA_API_BASE_URL + '/Creator/' + action + '/' + dialog.dataset.scope + executionId, options);
        const result = await response.json();
        if (!response.ok) { throw Object.assign(new Error(result.message), {field: result.field}); }
        return result.data;
    }

    function runLabel(item) {
        return 'Execution #' + item.execution_id + ' · v' + item.version + ' · ' + item.status.replaceAll('_', ' ');
    }

    function showReceipt(item) {
        title.textContent = runLabel(item);
        quote.hidden = item.quote_inr === null;
        quote.textContent = quote.hidden ? '' : 'Quoted price ' + money.format(item.quote_inr);
        steps.replaceChildren(...item.tasks.map(task => {
            const row = document.createElement('li');
            row.textContent = (task.node_title || 'Step ' + task.node_key) + ' · ' + task.status
                + (task.message ? '. ' + task.message : '');
            return row;
        }));
        const failed = item.tasks.findLast(task => task.status === 'failed');
        const recovery = document.getElementById('parcel-recovery');
        const inspect = document.getElementById('parcel-inspect-step');
        recovery.hidden = !failed;
        inspect.hidden = !/^[1-9]\d{0,9}$/.test(failed?.node_key ?? '');
        if (!inspect.hidden) {
            const exact = new URL(location.href);
            exact.search = new URLSearchParams({version: item.version, step: failed.node_key});
            inspect.href = exact;
        }
        const tracker = document.getElementById('parcel-open-case');
        tracker.hidden = !item.can_open_case;
        if (!tracker.hidden) {
            const href = new URL(dialog.dataset.tracker, location.href);
            href.searchParams.set('case', item.execution_id);
            tracker.href = href;
        }
        receipt.hidden = false;
    }

    async function loadHistory() {
        historyStatus.textContent = 'Loading execution history…';
        try {
            const items = await request('listRuns');
            history.replaceChildren(...items.map(item => {
                const row = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = runLabel(item);
                button.addEventListener('click', async () => {
                    const current = ++receiptRequest;
                    runStatus.textContent = 'Loading execution…';
                    try {
                        const saved = await request('getRun', {}, '/' + encodeURIComponent(item.execution_id));
                        if (current !== receiptRequest) { return; }
                        showReceipt(saved);
                        runStatus.textContent = '';
                    } catch (error) {
                        if (current === receiptRequest) { runStatus.textContent = error.message; }
                    }
                });
                row.append(button);
                return row;
            }));
            historyStatus.textContent = items.length ? '' : 'No executions yet.';
        } catch (error) {
            historyStatus.textContent = error.message;
        }
    }

    trigger.addEventListener('click', () => {
        dialog.showModal();
        weight?.focus();
        loadHistory();
    });
    weight?.addEventListener('input', () => {
        weightError.textContent = '';
        weight.removeAttribute('aria-invalid');
    });
    form?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const current = ++receiptRequest;
        button.disabled = true;
        weightError.textContent = '';
        runStatus.textContent = 'Running the published process…';
        try {
            const item = await request('startRun', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN},
                body: JSON.stringify({version: Number(dialog.dataset.version), weight_kg: weight.valueAsNumber}),
            });
            if (current === receiptRequest) {
                showReceipt(item);
                runStatus.textContent = '';
            }
            await loadHistory();
        } catch (error) {
            if (current !== receiptRequest) { return; }
            runStatus.textContent = error.field === 'weight_kg' ? '' : error.message;
            if (error.field === 'weight_kg') {
                weightError.textContent = error.message;
                weight.setAttribute('aria-invalid', 'true');
                weight.focus();
            }
        } finally {
            button.disabled = false;
        }
    });
})();
