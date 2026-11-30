function initNodeInspector({chart, getRow, getTitle, isGateway, selectNode, tableChanged, canOpen, catalogUrl}) {
    const drawer = document.getElementById('node-inspector');
    const form = document.getElementById('inspector-form');
    const input = document.getElementById('inspector-role');
    const roleLabel = document.getElementById('inspector-role-label');
    const options = document.getElementById('inspector-role-options');
    const status = document.getElementById('inspector-catalog-status');
    const roles = new Map();
    let catalog;
    let row;
    let trigger;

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

    function open(id, source, from) {
        const selected = getRow(id);
        if (!canOpen() || !selected || drawer.open) { return; }
        row = selected;
        trigger = source;
        selectNode(id, from);
        document.getElementById('inspector-title').textContent = getTitle(row);
        document.getElementById('inspector-key').textContent = id;
        document.getElementById('inspector-type').textContent = isGateway(row) ? 'Gateway' : 'Activity';
        input.value = row.dataset.roleKey || '';
        input.placeholder = 'Unassigned';
        updateLabel();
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
        if (box) { open(Number(box.id.slice(4)), chart, 'diagram'); }
    });
    document.getElementById('inspector-close').addEventListener('click', () => drawer.close());
    document.getElementById('inspector-clear')?.addEventListener('click', () => apply(''));
    drawer.addEventListener('close', () => (trigger?.isConnected ? trigger : chart).focus({preventScroll: true}));
    input.addEventListener('input', updateLabel);
    form.addEventListener('submit', event => {
        event.preventDefault();
        apply(input.value);
    });
}
