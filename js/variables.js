function initStudioVariables({rows, current, readOnly, inspect, changed}) {
    const dialog = document.getElementById('studio-variables');
    const form = document.getElementById('studio-variables-form');
    const input = document.getElementById('studio-input-definitions');
    const steps = document.getElementById('studio-step-definitions');
    const error = document.getElementById('studio-variable-error');
    const keyPattern = /^[A-Za-z_][A-Za-z0-9_]{0,63}$/;
    let entries;

    const lines = text => text.split('\n').map(line => line.trim()).filter(Boolean);
    const encode = fields => fields.map(field => [field.key, field.type, field.label].filter(Boolean).join(' : ')).join('\n');
    function decode(text) {
        const fields = lines(text).map(line => {
            const [key, type, ...labelParts] = line.split(':').map(part => part.trim());
            const field = {key, type};
            const label = labelParts.join(':').trim();
            if (!keyPattern.test(key) || !['text', 'integer', 'number', 'boolean'].includes(type) || label.length > 80) {
                throw new Error('Use key : type : optional label, with one field per line.');
            }
            if (label) { field.label = label; }
            return field;
        });
        if (fields.length > 32 || new Set(fields.map(field => field.key)).size !== fields.length) {
            throw new Error('Use up to 32 fields with unique keys.');
        }
        return fields;
    }
    function area(text, value) {
        const label = document.createElement('label');
        const field = document.createElement('textarea');
        field.rows = 2;
        field.value = value;
        field.readOnly = readOnly;
        label.append(text, field);
        return {label, field};
    }
    function summary(label, keys) {
        const paragraph = document.createElement('p');
        paragraph.textContent = label + ' ' + (keys.join(', ') || '—');
        return paragraph;
    }
    function apply() {
        if (readOnly) { dialog.close(); return true; }
        try {
            const configured = {inputs: decode(input.value), steps: {}};
            for (const {step, reads, outputs} of entries) {
                if (!reads) { continue; }
                const keys = lines(reads.value);
                if (keys.some(key => !keyPattern.test(key)) || keys.length > 32) {
                    throw new Error('Use up to 32 variable keys, one per line, under Reads.');
                }
                const fields = decode(outputs.value);
                if (fields.some(field => field.key === 'notes')) { throw new Error('The key notes is reserved for task notes.'); }
                if (keys.length || fields.length || Object.hasOwn(current().steps, step.id)) {
                    configured.steps[step.id] = {reads: [...new Set(keys)], outputs: fields};
                }
            }
            // Apply the gateway form only after all variable inputs have parsed.
            for (const {step, rule} of entries) {
                if (rule && rule.value !== step.rule.value) {
                    step.rule.value = rule.value;
                    step.rule.dispatchEvent(new Event('change', {bubbles: true}));
                }
            }
            if (JSON.stringify(configured) !== JSON.stringify(current())) { changed(configured); }
            dialog.close();
            return true;
        } catch (problem) {
            error.textContent = problem.message;
            return false;
        }
    }
    function open() {
        error.textContent = '';
        input.value = encode(current().inputs);
        steps.replaceChildren();
        entries = rows().map(step => {
            const group = document.createElement('fieldset');
            const legend = document.createElement('legend');
            legend.textContent = step.title;
            group.append(legend);
            steps.append(group);
            if (step.rule) {
                const invitation = step.hooks.find(hook => hook.channel === 'guest_approval');
                if (invitation) {
                    group.append(summary('Reviewer email comes from', [invitation.hook_config.recipient_key]));
                }
                const {label, field} = area('Decision rule (JSON)', step.rule.value);
                group.append(label, summary('Decision reads', [...new Set([...field.value.matchAll(/"var"\s*:\s*"([^"]+)"/g)].map(match => match[1]))]));
                return {step, rule: field};
            }
            const automatic = step.hooks.filter(hook => hook.execution_mode === 'automatic');
            const actionReads = automatic.flatMap(hook => hook.hook_config.input_keys || []);
            const actionWrites = automatic.flatMap(hook => hook.channel === 'local_record'
                ? [hook.hook_config.record_key].filter(Boolean) : Object.keys(hook.hook_config.output_map || {}));
            if (automatic.length) {
                group.append(summary('Action reads', actionReads), summary('Action writes', actionWrites));
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = readOnly ? 'Inspect action' : 'Map action';
            button.addEventListener('click', () => { if (apply()) { inspect(step.id); } });
            group.append(button);
            if (automatic.length && !step.hooks.some(hook => hook.execution_mode === 'manual')) { return {step}; }
            const definition = current().steps[step.id] || {};
            const reads = area('Manual reads (one key per line)', (definition.reads || []).join('\n'));
            const outputs = area('Manual writes (one field per line)', encode(definition.outputs || []));
            group.append(reads.label, outputs.label);
            return {step, reads: reads.field, outputs: outputs.field};
        });
        dialog.showModal();
    }
    document.getElementById('open-studio-variables')?.addEventListener('click', open);
    form.addEventListener('submit', event => { event.preventDefault(); apply(); });
}
