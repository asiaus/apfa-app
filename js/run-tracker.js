(() => {
    const {api, tenant, csrf, workspace} = document.body.dataset;
    const execution = new URLSearchParams(location.search).get('case');
    const get = id => document.getElementById(id);
    const form = get('tracker-complete');
    const notes = get('tracker-notes');
    const diagram = get('tracker-diagram');
    const diagramView = ProcessView.diagram(diagram);
    const statuses = {running: 'Running', waiting_for_human: 'Waiting for a step', completed: 'Completed',
        failed: 'Failed', pending: 'Pending', cancelled: 'Cancelled'};
    let task = null;
    let current = null;
    let versionRendered;
    let writing = false;
    let refreshing = false;
    let revision = 0;
    let listedRuns;
    let listedTasks;
    let variableSignature;
    let resendTask;

    function valuesList(values) {
        const list = document.createElement('dl');
        list.className = 'tracker-values';
        for (const [key, value] of Object.entries(values || {})) {
            const title = document.createElement('dt');
            const detail = document.createElement('dd');
            title.textContent = key;
            detail.textContent = JSON.stringify(value);
            list.append(title, detail);
        }
        return list;
    }

    function csvDownload(record, taskId) {
        const escape = value => {
            let text = typeof value === 'string' ? value : JSON.stringify(value);
            if (typeof value === 'string' && /^[\s\uFEFF]*[=+@\-]|^[\t\r\n]/.test(text)) { text = "'" + text; }
            return '"' + text.replaceAll('"', '""') + '"';
        };
        const contents = '\uFEFF' + [Object.keys(record), Object.values(record)].map(row => row.map(escape).join(',')).join('\r\n') + '\r\n';
        const href = URL.createObjectURL(new Blob([contents], {type: 'text/csv;charset=utf-8'}));
        const link = document.createElement('a');
        link.href = href;
        link.download = 'apfa-record-' + taskId + '.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(href), 1000);
    }

    function showVariables(item) {
        const trace = item.tasks.map(({task_id, node_title, reads, writes, records}) => ({task_id, node_title, reads, writes, records}))
            .filter(step => Object.keys(step.reads || {}).length || Object.keys(step.writes || {}).length || step.records?.length);
        const currentValues = Object.entries(item.variables || {});
        const signature = JSON.stringify([currentValues, trace]);
        if (signature === variableSignature) { return; }
        variableSignature = signature;
        const panel = get('tracker-variables');
        panel.hidden = !currentValues.length && !trace.length;
        const content = get('tracker-variable-content');
        content.replaceChildren();
        function appendValues(heading, values) {
            if (!Object.keys(values || {}).length) { return; }
            const title = document.createElement('h4');
            title.textContent = heading;
            content.append(title, valuesList(values));
        }
        appendValues('Current case values', item.variables);
        for (const step of trace) {
            const title = document.createElement('h3');
            title.textContent = step.node_title + ' · Visit #' + step.task_id;
            content.append(title);
            appendValues('Read', step.reads);
            appendValues('Passed forward', step.writes);
            for (const record of step.records || []) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Download record as CSV';
                button.addEventListener('click', () => csvDownload(record, step.task_id));
                content.append(button);
            }
        }
    }

    async function request(path, options) {
        const response = await fetch(api + path, options);
        const result = await response.json();
        if (!response.ok) {
            throw Object.assign(new Error(result.message || 'The request could not be completed.'), {status: response.status});
        }
        return result.data;
    }

    function highlight() {
        let id = current?.current_node_key;
        if (current?.status === 'completed') { id = '2147483647'; }
        if (id === 'start') { id = '0'; }
        const next = diagramView.mark(id, 'tracker-active', true);
        if (next) { diagramView.reveal(next); }
    }

    async function renderDiagram(item) {
        const version = item.process_id + '/' + item.version;
        if (versionRendered === version) { highlight(); return; }
        try {
            const {first_node, node_list} = await request('/Process/getProcessData/' + encodeURIComponent(tenant) + '/' + version);
            const response = await fetch(api + '/Process/getProcessDiagram', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify([{id: 0, next_activity_id: first_node}, ...node_list]),
            });
            if (!response.ok) { throw new Error(); }
            diagram.innerHTML = await response.text();
            // Classic placement can send one branch through its own diamond when both lead to the same node.
            if (node_list.some(node => Number(node.is_gateway) === 1
                && Number(node.next_activity_id) === Number(node.next_activity_id_on_false)
                && node.flow_direction !== node.flow_direction_on_false)) {
                DiagramConnectors.draw(diagram, node_list);
            }
            diagramView.enableNodeFocus(() => false);
            versionRendered = version;
            get('tracker-diagram-error').textContent = '';
            highlight();
        } catch {
            get('tracker-diagram-error').textContent = 'The diagram could not be loaded.';
        }
    }

    function waitTime(seconds) {
        const minutes = Math.floor(Number(seconds) / 60);
        if (minutes < 1) { return 'less than a minute'; }
        if (minutes < 60) { return minutes + (minutes === 1 ? ' minute' : ' minutes'); }
        const hours = Math.floor(minutes / 60);
        if (hours < 24) { return hours + (hours === 1 ? ' hour' : ' hours'); }
        const days = Math.floor(hours / 24);
        return days + (days === 1 ? ' day' : ' days');
    }

    function showText(id, text) {
        const target = get(id);
        if (target.textContent !== text) { target.textContent = text; }
        target.hidden = !text;
    }

    function showFailure(item, failed) {
        const failure = get('tracker-failure');
        failure.hidden = item.status !== 'failed';
        if (failure.hidden) { return; }
        get('tracker-failure-cause').textContent = (failed?.node_title ? failed.node_title + '. ' : '')
            + (failed?.message || 'The process stopped before the step could finish.');
        get('tracker-recovery').textContent = item.can_edit_definition
            ? 'Check whether any action already happened before starting a new run. Review the published step and correct its settings in a draft if needed.'
            : 'Ask a process maintainer to review this case and check whether any action already happened before starting a new run.';
        const inspect = get('tracker-inspect-step');
        const key = failed?.node_key || item.current_node_key;
        inspect.hidden = !/^[1-9]\d{0,9}$/.test(key ?? '');
        if (!inspect.hidden) { inspect.href = workspace + item.process_id + '?version=' + item.version + '&step=' + key; }
    }

    function showCase(item) {
        if (item.tenant_id !== tenant) { throw new Error('Execution not found'); }
        current = item;
        get('tracker-case').dataset.state = item.status;
        const activeControl = document.activeElement;
        const active = item.tasks.findLast(step => step.node_key === item.current_node_key);
        const external = item.status === 'running' && active?.status === 'pending'
            && (active.external_job || active.external_register);
        const pending = item.status === 'waiting_for_human' && active?.status === 'pending' ? active : null;
        const guest = item.tasks.findLast(step => step.invitation);
        const invitation = guest?.invitation;
        get('tracker-invitation').hidden = !invitation;
        resendTask = invitation?.can_resend ? guest.task_id : null;
        if (invitation) {
            get('tracker-invitation-recipient').textContent = 'Email entered for this case: ' + invitation.recipient;
            const states = {pending: 'Delivery pending or unconfirmed', accepted: 'Accepted by the email provider',
                delivered: 'Delivered to the mailbox', undeliverable: 'Undeliverable', unknown: 'Delivery could not be confirmed'};
            showText('tracker-invitation-delivery', (states[invitation.delivery] || 'Delivery unknown')
                + ' · Attempt ' + invitation.attempt + ' of 5.');
            showText('tracker-invitation-decision', guest.status === 'pending'
                ? (invitation.expired ? 'Link expired. Resend to issue a new link.' : 'Awaiting the reviewer’s decision.')
                : (guest.gateway_outcome ? 'Reviewer approved.' : 'Reviewer declined.'));
        }
        get('tracker-invitation-resend').hidden = !resendTask;
        const previousTask = task?.task_id;
        task = pending?.can_complete ? pending : null;
        if (previousTask !== task?.task_id) {
            notes.value = '';
            studioVariables.formFields(get('tracker-output-fields'), task?.output_fields || []);
        }
        get('tracker-case').hidden = false;
        const title = item.process_name + ' · Case #' + item.execution_id + ' · Published v' + item.version
            + ' · ' + (external ? 'Waiting for an external service' : statuses[item.status] || item.status);
        if (get('tracker-case-title').textContent !== title) { get('tracker-case-title').textContent = title; }
        get('tracker-location').textContent = item.status === 'completed' ? 'End' : (active?.node_title || statuses[item.status] || item.status);
        const waiting = pending ? pending.node_title + ' · '
            + (pending.invitation ? 'Invited reviewer'
                : (pending.assigned_person ? 'Assigned person' : pending.assigned_role || 'Run owner')
                    + (pending.channel === 'in_app' ? '' : ' · ' + pending.channel)) : '';
        showText('tracker-current', (external ? externalStatus(active) : waiting)
            || (item.status === 'completed' ? 'All steps are complete.' :
            (item.status === 'failed' ? (active?.message || 'The process stopped.') : 'No step is waiting for input.')));
        get('tracker-current-card').hidden = item.status === 'failed';
        const quote = item.quote_summary;
        const money = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR', maximumFractionDigits: 2, minimumFractionDigits: 0});
        get('tracker-quote-summary').hidden = !quote;
        if (quote) {
            const comparison = quote.within_limit ? 'Within the limit' : 'Over the limit';
            get('tracker-quote-comparison').textContent = quote.weight + ' kg · Quoted ' + money.format(quote.quote)
                + (quote.limit === undefined ? '.' : ' · Limit ' + money.format(quote.limit) + ' · ' + comparison + '.');
            get('tracker-quote-registration').textContent = quote.registration !== null
                ? (quote.approval === 'approved' ? 'Approved by the invited reviewer. ' : 'Approved by the quote rule. ')
                    + 'Saved to the register as record #' + quote.registration + '.'
                : quote.approval === 'waiting' ? 'Waiting for the invited reviewer. The register has no record for this case yet.'
                    : quote.approval === 'declined' ? 'The invited reviewer declined the quote. The register was skipped.'
                        : quote.within_limit ? 'The register step has yet to save a record.'
                            : 'The quote exceeded the rule limit. The register was skipped.';
        }
        showFailure(item, item.tasks.findLast(step => step.status === 'failed'));
        showText('tracker-waiting-time', pending || external ? 'Waiting for ' + waitTime(active.waiting_seconds) + '.' : '');
        const next = pending ? {
            available: item.sample ? 'Choose Yes to approve the sample or No to send it back.' :
                (pending.node_type === 'gateway' ? 'Choose Yes or No to move this case forward.' : 'Complete this step to move the case forward.'),
            assigned_elsewhere: 'This step is absent from your My Tasks because it is assigned to someone else. You can follow its progress in this case.',
            external: 'This step is handled through its delivery channel, so it does not appear in My Tasks. You can follow its progress here.',
            expired: 'The task expired and no longer appears in My Tasks. Ask a process maintainer to review the case.',
        }[pending.task_access] : '';
        const externalAction = active?.external_register
            ? 'If confirmation is missing, the external service can replay the same callback to verify this record.'
            : active?.external_job?.completion === 'expired'
                ? 'Ask the integration owner to check the job with the external service before starting a new run.'
                : 'The external service completes this step. It does not appear in My Tasks.';
        showText('tracker-next-action', external ? externalAction
            : pending?.invitation ? 'The invited reviewer responds through the email link.' : next || '');
        const sampleDecision = item.sample && item.status === 'completed'
            ? item.tasks.find(step => step.gateway_outcome !== null)?.gateway_outcome : undefined;
        showText('tracker-sample-result', sampleDecision === undefined ? '' :
            (sampleDecision ? 'Sample result: request approved.' : 'Sample result: request sent back for changes.'));
        form.hidden = !task;
        for (const button of form.querySelectorAll('button')) {
            button.hidden = task?.node_type === 'gateway' ? button.value === 'complete' : button.value !== 'complete';
            button.disabled = writing;
        }
        if ((previousTask !== task?.task_id && form.contains(activeControl)) ||
            (activeControl === get('tracker-invitation-resend') && !resendTask)) {
            focusCurrent();
        }
        get('tracker-history').replaceChildren(...item.tasks.map(step => {
            const row = document.createElement('li');
            const outcome = step.gateway_outcome === null ? '' : (step.gateway_outcome ? ' · Yes' : ' · No');
            row.textContent = step.node_title + ' · ' + (statuses[step.status] || step.status) + outcome;
            const timestamp = document.createElement('time');
            timestamp.dateTime = (step.completed_at || step.created_at || '').replace(' ', 'T');
            timestamp.textContent = step.completed_at || step.created_at || '';
            row.append(timestamp);
            const detailText = step.notes || step.message || externalStatus(step);
            if (detailText) {
                const detail = document.createElement('p');
                detail.textContent = detailText;
                row.append(detail);
            }
            return row;
        }));
        showVariables(item);
        return renderDiagram(item);
    }

    function focusCurrent() {
        (get('tracker-current-card').hidden ? get('tracker-case-title') : get('tracker-current-heading')).focus();
    }

    function externalStatus(step) {
        if (step.external_job) {
            const {delivery, completion} = step.external_job;
            const sent = {pending: 'Job dispatch acknowledgment pending.', accepted: 'External service accepted the job.',
                unconfirmed: 'Job acceptance could not be confirmed.'}[delivery];
            const end = {waiting: 'Waiting for its completion callback.', received: 'Completion callback received.',
                expired: 'The completion deadline passed.'}[completion];
            return sent + ' ' + end;
        }
        if (step.external_register) {
            const {state, record_id} = step.external_register;
            return state === 'verified' ? 'Read back and verified external record ' + record_id + '.'
                : state === 'unconfirmed' ? 'The register write could not be confirmed.'
                    : 'Waiting to verify the external register record.';
        }
        return '';
    }

    async function listRuns() {
        const runs = await request('/Creator/myRuns/' + encodeURIComponent(tenant));
        const serialized = JSON.stringify(runs);
        if (serialized === listedRuns) { return; }
        listedRuns = serialized;
        get('tracker-list').replaceChildren(...runs.map(run => {
            const row = document.createElement('li');
            const link = document.createElement('a');
            link.href = '?tenant=' + encodeURIComponent(tenant) + '&case=' + encodeURIComponent(run.execution_id);
            link.textContent = run.process_name + ' · #' + run.execution_id + ' · ' + (statuses[run.status] || run.status);
            if (String(run.execution_id) === execution) { link.setAttribute('aria-current', 'page'); }
            row.append(link);
            if (run.current_step) { row.append(' · ' + run.current_step); }
            return row;
        }));
        if (!runs.length) { get('tracker-list').append(Object.assign(document.createElement('li'), {textContent: 'No runs yet.'})); }
    }

    async function listTasks() {
        const items = await request('/Creator/myTasks/' + encodeURIComponent(tenant));
        const rowsWithTime = items.map(({waiting_seconds, ...item}) => ({...item, waiting: waitTime(waiting_seconds)}));
        const serialized = JSON.stringify(rowsWithTime);
        if (serialized === listedTasks) { return; }
        listedTasks = serialized;
        const rows = rowsWithTime.map(item => {
            const row = document.createElement('li');
            const link = document.createElement('a');
            link.href = '?tenant=' + encodeURIComponent(tenant) + '&case=' + encodeURIComponent(item.execution_id);
            link.textContent = item.node_title + ' · ' + item.process_name + ' · #' + item.execution_id;
            if (String(item.execution_id) === execution) { link.setAttribute('aria-current', 'page'); }
            row.append(link);
            row.append(' · Waiting for ' + item.waiting);
            return row;
        });
        if (!rows.length) {
            rows.push(Object.assign(document.createElement('li'), {textContent: 'No assigned tasks waiting.'}));
        }
        get('tracker-inbox').replaceChildren(...rows);
    }

    async function refresh() {
        if (refreshing || writing) { return; }
        refreshing = true;
        const requestedAt = revision;
        let failure = '';
        try {
            if (execution) {
                try {
                    const item = await request('/Runtime/status/' + encodeURIComponent(execution));
                    if (requestedAt === revision) { await showCase(item); }
                } catch (error) {
                    if (requestedAt === revision && [401, 403, 404].includes(error.status)) {
                        task = null;
                        get('tracker-case').hidden = true;
                    }
                    failure = error.message;
                }
            }
            if (requestedAt === revision) { await Promise.all([listRuns(), listTasks()]); }
        } catch (error) {
            failure ||= error.message;
        } finally {
            if (requestedAt === revision) { showText('tracker-status', failure); }
            refreshing = false;
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!task || writing) { return; }
        writing = true;
        ++revision;
        showText('tracker-action-status', 'Completing step…');
        const submitter = event.submitter;
        const submittedWithFocus = document.activeElement === submitter;
        for (const button of form.querySelectorAll('button')) { button.disabled = true; }
        try {
            const decision = submitter.value;
            const item = await request('/Runtime/completeTask', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
                body: JSON.stringify({task_id: task.task_id, payload: {
                    ...studioVariables.values(get('tracker-output-fields'), task.output_fields || []), notes: notes.value.trim()},
                    gateway_decision: decision === 'complete' ? null : decision === 'yes'}),
            });
            await showCase(item);
            showText('tracker-action-status', '');
            if (submittedWithFocus && document.activeElement === document.body) { focusCurrent(); }
            await Promise.all([listRuns(), listTasks()]);
        } catch (error) {
            showText('tracker-action-status', error.message);
        } finally {
            writing = false;
            for (const button of form.querySelectorAll('button')) { button.disabled = false; }
            if (submittedWithFocus && document.activeElement === document.body && !form.hidden && !submitter.hidden) {
                submitter.focus();
            }
        }
    });

    get('tracker-invitation-resend').addEventListener('click', async event => {
        const button = event.currentTarget;
        if (!resendTask || writing) { return; }
        writing = true;
        ++revision;
        button.disabled = true;
        showText('tracker-action-status', 'Resending invitation…');
        try {
            const result = await request('/Creator/resendApproval/' + resendTask, {
                method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}, body: '{}',
            });
            await showCase(result);
            showText('tracker-action-status', 'Invitation updated.');
        } catch (error) {
            showText('tracker-action-status', error.message);
        } finally {
            writing = false;
            button.disabled = false;
        }
    });

    refresh();
    setInterval(() => {
        if (!document.hidden) { refresh(); }
    }, 3000);
})();
