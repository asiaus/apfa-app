function initNodeInspector({chart, diagramView, getRow, getTitle, isGateway, getKind, selectNode, tableChanged, canOpen, catalogUrl, parcelUrl}) {
    const drawer = document.getElementById('node-inspector');
    const form = document.getElementById('inspector-form');
    const input = document.getElementById('inspector-role');
    const roleLabel = document.getElementById('inspector-role-label');
    const options = document.getElementById('inspector-role-options');
    const status = document.getElementById('inspector-catalog-status');
    const action = document.getElementById('inspector-action');
    const emailAction = document.getElementById('inspector-email-action');
    const sender = document.getElementById('approval-sender');
    const recipientKey = document.getElementById('approval-recipient-key');
    const senderStatus = document.getElementById('approval-sender-status');
    const actionType = document.getElementById('webhook-action');
    const actionStatus = document.getElementById('webhook-action-status');
    const fields = document.getElementById('webhook-fields');
    const url = document.getElementById('webhook-url');
    const method = document.getElementById('webhook-method');
    const inputs = document.getElementById('webhook-inputs');
    const outputs = document.getElementById('webhook-outputs');
    const record = document.getElementById('local-record-key');
    const versionPin = '_apfa_action_version';
    const keyPattern = '[A-Za-z_][A-Za-z0-9_]{0,63}';
    const key = new RegExp('^' + keyPattern + '$');
    const mapping = new RegExp('^(' + keyPattern + '(?:\\.' + keyPattern + '){0,7})\\s*=\\s*(' + keyPattern + ')$');
    const roles = new Map();
    let catalog;
    let row;
    let trigger;
    let hooks;
    let hookIndex;

    function isPinned(hook) {
        return Object.hasOwn(hook?.hook_config ?? {}, versionPin);
    }

    function fieldError(field, message = '') {
        document.getElementById(field.id + '-error').textContent = message;
        if (message) { field.setAttribute('aria-invalid', 'true'); }
        else { field.removeAttribute('aria-invalid'); }
    }

    function openAction() {
        action.hidden = isGateway(row);
        hooks = JSON.parse(row.dataset.hooks || '[]');
        const approval = hooks.find(hook => hook.channel === 'guest_approval');
        emailAction.hidden = !isGateway(row) || hooks.length > 0 && (hooks.length !== 1 || !approval);
        sender.value = approval?.hook_config?.mailbox_id ?? '';
        recipientKey.value = approval?.hook_config?.recipient_key ?? 'approver_email';
        senderStatus.textContent = approval?.hook_config?.mailbox_id
            ? (sender.value ? '' : 'The saved sender is unavailable to your account.')
            : (approval ? 'This step currently uses the deployment’s approval sender.' : '');
        hookIndex = hooks.findIndex(hook => hook.execution_mode === 'automatic' && (
            hook.channel === 'local_record' || hook.channel === 'webhook'
            && Array.isArray(hook.hook_config.input_keys) && hook.hook_config.output_map
            && typeof hook.hook_config.output_map === 'object'));
        const config = hooks[hookIndex]?.hook_config;
        const parcel = row.dataset.browserRun === 'parcel_quote';
        actionStatus.textContent = '';
        actionType.value = hooks[hookIndex]?.channel ?? '';
        showFields();
        url.value = config?.url ?? (parcel ? parcelUrl : '');
        method.value = config?.method?.toUpperCase() || 'POST';
        inputs.value = config?.input_keys.join('\n') ?? (parcel ? 'weight_kg' : '');
        outputs.value = config?.output_map
            ? Object.entries(config.output_map).map(([target, path]) => path + ' = ' + target).join('\n')
            : (parcel ? 'context.quote_inr = quote_inr' : '');
        document.getElementById('webhook-preserved').hidden = hooks.length <= (config ? 1 : 0);
        record.value = config?.record_key ?? 'record_id';
        [url, method, inputs, outputs, record].forEach(field => fieldError(field));
    }

    emailAction.addEventListener('submit', event => {
        event.preventDefault();
        if (input.readOnly || !canOpen()) { return; }
        const previous = hooks.find(hook => hook.channel === 'guest_approval');
        if (isPinned(previous) && (previous.hook_config.mailbox_id != null) !== Boolean(sender.value)) {
            senderStatus.textContent = 'Changing between the deployment sender and a mailbox requires choosing an action version through the definition API.';
            return;
        }
        if (!sender.value || !key.test(recipientKey.value.trim())) {
            senderStatus.textContent = 'Choose a sender and enter a valid recipient email variable.';
            return;
        }
        const hook = previous || {execution_mode: 'manual', channel: 'guest_approval', timeout_hours: 24};
        hook.hook_config = {...hook.hook_config, mailbox_id: sender.value, recipient_key: recipientKey.value.trim()};
        const updated = JSON.stringify([hook]);
        if (updated !== (row.dataset.hooks || '[]')) {
            row.dataset.hooks = updated;
            row.dataset.hooksChanged = 'true';
            tableChanged();
        }
        drawer.close();
    });

    function lines(field) {
        return field.value.split('\n').map(line => line.trim()).filter(Boolean);
    }

    function applyAction(event) {
        event.preventDefault();
        if (input.readOnly || !canOpen()) { return; }
        const previous = hooks[hookIndex];
        actionStatus.textContent = '';
        if (isPinned(previous) && previous.channel !== actionType.value) {
            actionStatus.textContent = 'This action has a pinned version. To change or remove it, update the hook through the definition API.';
            return;
        }
        [url, method, inputs, outputs, record].forEach(field => fieldError(field));
        if (actionType.value) {
            const local = actionType.value === 'local_record';
            const endpoint = url.value.trim();
            const parsed = URL.canParse(endpoint) ? new URL(endpoint) : null;
            if (!local && (!endpoint || (endpoint !== parcelUrl && (parsed?.protocol !== 'https:'
                || !/[.\[]/.test(parsed.hostname)
                || parsed.username || parsed.password || parsed.hash)))) {
                fieldError(url, 'Enter a public HTTPS endpoint or the local parcel demo endpoint.');
            }
            if (!local && endpoint === parcelUrl && method.value !== 'POST') {
                fieldError(method, 'The parcel demo uses POST.');
            }
            const inputKeys = lines(inputs);
            if (inputKeys.length > 32 || inputKeys.some(value => !key.test(value)) || local && !inputKeys.length) {
                fieldError(inputs, 'Enter up to 32 input keys using letters, numbers and underscores.');
            }
            const responseFields = lines(outputs).map(line => mapping.exec(line));
            if (!local && (responseFields.length > 32 || responseFields.some(match => !match)
                || new Set(responseFields.map(match => match?.[2])).size !== responseFields.length)) {
                fieldError(outputs, 'Use a response path and a unique context key, such as context.quote_inr = quote_inr.');
            }
            if (local && (!key.test(record.value.trim()) || inputKeys.includes(record.value.trim()))) {
                fieldError(record, 'Enter a record ID key distinct from the input keys.');
            }
            const invalid = action.querySelector('[aria-invalid="true"]');
            if (invalid) { invalid.focus(); return; }
            const hook = previous?.channel === actionType.value ? previous
                : {execution_mode: 'automatic', channel: actionType.value};
            hook.hook_config = local
                ? {...hook.hook_config, input_keys: inputKeys, record_key: record.value.trim()}
                : {...hook.hook_config, url: endpoint, method: method.value, input_keys: inputKeys,
                    output_map: Object.fromEntries(responseFields.map(([, path, target]) => [target, path]))};
            if (hookIndex === -1) { hooks.push(hook); } else { hooks[hookIndex] = hook; }
        } else if (hookIndex !== -1) {
            hooks.splice(hookIndex, 1);
        }
        const updated = JSON.stringify(hooks);
        if (updated !== (row.dataset.hooks || '[]')) {
            row.dataset.hooks = updated;
            row.dataset.hooksChanged = 'true';
            tableChanged();
        }
        drawer.close();
    }

    function updateLabel() {
        const {roleKey, roleLabel: storedLabel} = row.dataset;
        const label = roles.get(input.value) || (input.value === roleKey ? storedLabel : '');
        roleLabel.textContent = label || '';
        roleLabel.hidden = !label || label === input.value;
    }

    function loadCatalog() {
        if (catalog || input.readOnly) { return; }
        status.textContent = 'Loading roles…';
        catalog = fetch(catalogUrl, {headers: {Accept: 'application/json'}})
            .then(response => {
                if (!response.ok) { throw new Error('Role catalog request failed'); }
                return response.json();
            })
            .then(({data}) => {
                options.replaceChildren(...data.map(({role_key, label}) => {
                    roles.set(role_key, label);
                    const option = document.createElement('option');
                    option.value = role_key;
                    option.label = label;
                    return option;
                }));
                status.textContent = '';
                if (drawer.open) { updateLabel(); }
            })
            .catch(() => {
                status.textContent = 'Role suggestions are unavailable. You can still enter a key.';
                catalog = null;
            });
    }

    function open(id, source, from, serverError = false) {
        const selected = getRow(id);
        if ((!serverError && !canOpen()) || !selected || drawer.open) { return; }
        row = selected;
        trigger = source;
        selectNode(id, from);
        document.getElementById('inspector-title').textContent = getTitle(row);
        document.getElementById('inspector-key').textContent = id;
        document.getElementById('inspector-type').textContent = getKind(row);
        input.value = row.dataset.roleKey || '';
        input.placeholder = 'Unassigned';
        updateLabel();
        openAction();
        drawer.showModal();
        loadCatalog();
    }

    function apply(key) {
        if (input.readOnly || !canOpen()) { return; }
        if (key !== (row.dataset.roleKey || '')) {
            const id = Number(row.id.slice('row_id-'.length));
            const label = roles.get(key) || key;
            row.dataset.roleKey = key;
            row.dataset.roleLabel = label;
            row.dataset.roleChanged = 'true';
            const card = document.querySelector('#work-steps [data-node="' + id + '"]');
            for (const badge of [row, card].flatMap(item => item ? [...item.querySelectorAll('.node-role-badge')] : [])) {
                badge.textContent = label;
                badge.title = key;
                badge.hidden = !key;
            }
            tableChanged();
        }
        drawer.close();
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('.inspect-node');
        if (!button) { return; }
        const item = button.closest('tr, [data-node]');
        open(Number(item.dataset.node ?? item.id.slice('row_id-'.length)), button, 'table');
    });
    chart.addEventListener('dblclick', event => {
        const box = event.target.closest('.process-box');
        if (box) { open(Number(box.id.slice(4)), box, 'diagram'); }
    });
    chart.addEventListener('click', event => {
        const box = event.target.closest('.process-box[aria-haspopup="dialog"]');
        if (box && event.detail === 0) { open(Number(box.id.slice(4)), box); }
    });
    chart.addEventListener('keydown', event => {
        const box = event.target.closest('.process-box[aria-haspopup="dialog"]');
        if (!box || !['Enter', ' '].includes(event.key) || !canOpen()) { return; }
        event.preventDefault();
        box.click();
    });
    document.getElementById('inspector-close').addEventListener('click', () => drawer.close());
    document.getElementById('inspector-clear')?.addEventListener('click', () => apply(''));
    drawer.addEventListener('close', () => {
        if (trigger?.matches('.process-box')) {
            diagramView.restoreFocus(trigger.id.slice(4));
        } else {
            (trigger?.isConnected ? trigger : chart).focus({preventScroll: true});
        }
    });
    input.addEventListener('input', updateLabel);
    form.addEventListener('submit', event => {
        event.preventDefault();
        apply(input.value);
    });
    function showFields() {
        fields.hidden = !actionType.value;
        document.getElementById('webhook-endpoint').hidden = actionType.value !== 'webhook';
        document.getElementById('webhook-response').hidden = actionType.value !== 'webhook';
        document.getElementById('local-record-output').hidden = actionType.value !== 'local_record';
    }
    actionType.addEventListener('change', showFields);
    action.addEventListener('submit', applyAction);
    return {
        openAt(id) {
            open(id, document.querySelector('#work-steps [data-node="' + id + '"] .inspect-node'), 'table');
        },
        showActionErrors(id, errors) {
            open(id, document.querySelector('#work-steps [data-node="' + id + '"] .inspect-node'), 'table', true);
            for (const error of errors) {
                fieldError(document.getElementById(error.field), error.message);
            }
            action.querySelector('[aria-invalid="true"]')?.focus();
        }
    };
}
