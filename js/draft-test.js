function initDraftTest({endpoint, tenant, process, csrf, snapshot}) {
    const get = id => document.getElementById(id);
    const launch = get('test-draft');
    const dialog = get('draft-test-dialog');
    const form = get('draft-test-form');
    const step = get('draft-test-step');
    const instructions = get('draft-test-instructions');
    const fields = get('draft-test-fields');
    const reads = get('draft-test-reads');
    const status = get('draft-test-status');
    const error = get('draft-test-error');
    const advance = get('advance-draft-test');
    const reset = get('reset-draft-test');
    const stop = get('stop-draft-test');
    const trace = get('draft-test-trace');
    const path = get('draft-test-path');
    const result = get('draft-test-result');
    const values = get('draft-test-values');
    let definition;
    let inputs;
    let answers;
    let pending;
    let request;

    function clear() {
        request?.abort();
        request = null;
        inputs = null;
        answers = [];
        pending = null;
        fields.replaceChildren();
        reads.replaceChildren();
        reads.hidden = true;
        instructions.hidden = true;
        instructions.textContent = '';
        path.replaceChildren();
        trace.hidden = true;
        result.hidden = true;
        result.open = false;
        values.replaceChildren();
        error.replaceChildren();
        status.textContent = '';
    }

    function startForm() {
        clear();
        step.textContent = 'Test inputs';
        const inputFields = definition.variables.inputs;
        studioVariables.formFields(fields, inputFields);
        if (!inputFields.length) { showInstructions('This draft starts without input variables.'); }
        advance.textContent = 'Start simulation';
        advance.hidden = false;
        advance.disabled = false;
        reset.hidden = true;
        stop.textContent = 'Close';
        step.focus();
    }

    launch.addEventListener('click', () => {
        definition = snapshot();
        dialog.showModal();
        startForm();
    });
    reset.addEventListener('click', startForm);
    stop.addEventListener('click', () => dialog.close());
    function discard() {
        clear();
        definition = null;
    }
    dialog.addEventListener('close', () => {
        if (!dialog.open) { discard(); }
    });
    window.addEventListener('pagehide', () => {
        if (dialog.open) { dialog.close(); }
        discard();
    });

    function showInstructions(text) {
        instructions.textContent = text;
        instructions.hidden = false;
    }

    function showValues(list, data) {
        list.replaceChildren();
        for (const [key, value] of Object.entries(data)) {
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = key;
            description.textContent = JSON.stringify(value);
            list.append(term, description);
        }
    }

    function control(labelText, element, options = {}) {
        const label = document.createElement('label');
        const field = Object.assign(document.createElement(element), options);
        field.id = 'draft-test-' + options.name;
        label.htmlFor = field.id;
        label.textContent = labelText;
        label.append(field);
        fields.append(label);
        return field;
    }

    function choices(label, name, yes, no) {
        const field = control(label, 'select', {name, required: true});
        field.append(new Option('Choose', ''), new Option(yes, 'true'), new Option(no, 'false'));
        return field;
    }

    function display(data) {
        fields.replaceChildren();
        reads.replaceChildren();
        reads.hidden = true;
        instructions.hidden = true;
        pending = data.pending || null;
        trace.hidden = false;
        path.replaceChildren(...data.path.map(event => {
            const item = document.createElement('li');
            item.textContent = event.title + ' · ' + event.message + (event.next ? ' → ' + stepName(event.next) : '');
            return item;
        }));
        reset.hidden = false;
        advance.hidden = !pending;
        stop.textContent = pending ? 'Stop test' : 'Close';
        if (!pending) {
            const completed = data.status === 'completed';
            step.textContent = completed ? 'Simulation completed' : 'Simulation stopped';
            status.textContent = completed ? 'The simulated path reached End.' : data.message;
            result.hidden = !completed || !Object.keys(data.context).length;
            if (completed) { showValues(values, data.context); }
        } else {
            step.textContent = pending.title;
            showValues(reads, pending.reads || {});
            reads.hidden = reads.childElementCount === 0;
            if (pending.kind === 'action') {
                showInstructions('Choose the simulated result of ' + pending.channel + '. APFA will use it to evaluate the remaining path.');
                const register = pending.channel === 'external_register';
                const outcome = choices('Action result', 'action-result', register ? 'Confirmed' : 'Success',
                    register ? 'No confirmation' : 'Failure');
                if (pending.response_fields.length || pending.legacy_webhook) {
                    const label = pending.legacy_webhook ? 'Response JSON (optional context object)'
                        : 'Response JSON with fields ' + pending.response_fields.join(', ');
                    const response = control(label, 'textarea', {name: 'response', rows: 4, maxLength: 65536, spellcheck: false});
                    response.placeholder = pending.legacy_webhook ? '{"context": {}}' : '{}';
                    const update = () => {
                        response.parentElement.hidden = outcome.value !== 'true';
                        response.required = outcome.value === 'true' && !pending.legacy_webhook;
                    };
                    outcome.addEventListener('change', update);
                    update();
                }
                advance.textContent = 'Apply simulated result';
            } else {
                if (pending.kind === 'manual') {
                    studioVariables.formFields(fields, pending.fields);
                    showInstructions('Answer as the task assignee.');
                    advance.textContent = 'Complete simulated task';
                } else {
                    const guest = pending.kind === 'guest';
                    choices(guest ? 'Guest answer' : 'Decision', 'decision', guest ? 'Approve' : 'True', guest ? 'Decline' : 'False');
                    showInstructions(guest ? 'Answer as the guest reviewer. No invitation is sent.'
                        : 'Choose which branch this decision takes.');
                    advance.textContent = 'Apply simulated decision';
                }
                control(pending.kind === 'guest' ? 'Reason (optional)' : 'Notes (optional)', 'textarea', {name: 'notes', rows: 2, maxLength: 2000});
                if (pending.kind !== 'guest' && pending.channels.length) {
                    instructions.textContent += ' Simulated notification channels: ' + pending.channels.join(', ') + '.';
                }
            }
        }
        step.focus();
    }

    function stepName(key) {
        if (key === 'end') { return 'End'; }
        if (key === 'start') { return 'Start'; }
        const index = definition.nodes.findIndex(node => String(node.id) === key);
        return index < 0 ? 'Step ' + key : 'Step ' + (index + 1) + ' (' + definition.nodes[index].title + ')';
    }

    function buildAnswer() {
        const answer = {kind: pending.kind, node_key: pending.node_key};
        if (pending.kind === 'action') {
            answer.success = get('draft-test-action-result').value === 'true';
            const response = get('draft-test-response');
            if (answer.success && response?.value.trim()) {
                try {
                    const parsed = JSON.parse(response.value);
                    if (!parsed || Array.isArray(parsed) || typeof parsed !== 'object') { throw new Error(); }
                    answer.response = response.value;
                } catch {
                    response.focus();
                    throw new Error('Enter a valid JSON object for the simulated response.');
                }
            }
        } else {
            answer.notes = get('draft-test-notes').value.trim();
            if (pending.kind === 'manual') { answer.values = studioVariables.values(fields, pending.fields); }
            else { answer.decision = get('draft-test-decision').value === 'true'; }
        }
        return answer;
    }

    function showError(message, errors = []) {
        error.textContent = message;
        if (errors.length) {
            const list = document.createElement('ul');
            for (const issue of errors) {
                if (!issue.node_key && issue.message === message) { continue; }
                const item = document.createElement('li');
                item.textContent = (issue.node_key ? stepName(String(issue.node_key)) + ' · ' : '') + issue.message;
                list.append(item);
            }
            if (list.childElementCount) { error.append(list); }
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!definition || request || advance.hidden) { return; }
        let nextInputs;
        let nextAnswers;
        try {
            nextInputs = pending ? inputs : studioVariables.values(fields, definition.variables.inputs);
            nextAnswers = pending ? [...answers, buildAnswer()] : [];
        } catch (problem) {
            showError(problem.message);
            return;
        }
        const url = new URL(endpoint, location.href);
        if (url.origin !== location.origin) {
            showError('Draft testing requires a same-origin API.');
            return;
        }
        const activeRequest = new AbortController();
        request = activeRequest;
        advance.disabled = true;
        reset.hidden = false;
        stop.textContent = 'Stop test';
        error.replaceChildren();
        status.textContent = 'Evaluating simulation…';
        try {
            const response = await fetch(url, {method: 'POST', mode: 'same-origin', redirect: 'error', cache: 'no-store',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}, signal: activeRequest.signal,
                body: JSON.stringify({tenant_id: tenant, process_id: process, snapshot: definition, inputs: nextInputs, answers: nextAnswers})});
            const body = await response.json();
            if (request !== activeRequest || !dialog.open) { return; }
            status.textContent = '';
            if (!response.ok) {
                showError(response.status === 401 ? 'Your Designer session expired. Sign in again to restart the test.'
                    : body.message || 'The simulation could not continue.', body.errors);
                return;
            }
            inputs = nextInputs;
            answers = nextAnswers;
            display(body.data);
        } catch {
            if (request === activeRequest && dialog.open) {
                status.textContent = '';
                showError('The simulation could not reach the API. Try again or reset the test.');
            }
        } finally {
            if (request === activeRequest) {
                request = null;
                advance.disabled = false;
            }
        }
    });
}
