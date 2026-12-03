(() => {
    const source = document.querySelector('[data-run-link]');
    if (!source) { return; }
    const runUrl = new URL(source.dataset.runLink, location.href);
    const {api} = source.dataset;
    const tenant = runUrl.searchParams.get('tenant');
    const execution = new URLSearchParams(location.search).get('case');
    const groups = [
        ['Running', ['running', 'waiting_for_human']],
        ['Failed', ['failed']],
        ['Completed', ['completed']],
        ['Cancelled', ['cancelled']],
    ];
    const allowedStatuses = new Set(groups.flatMap(([, statuses]) => statuses));
    const network = {runs: 'myRuns', tasks: 'myTasks'};
    const pending = new Map();
    const signatures = new WeakMap();
    const heading = (tag, text) => Object.assign(document.createElement(tag), {textContent: text});

    function waitTime(seconds) {
        const minutes = Math.floor(Number(seconds) / 60);
        if (minutes < 1) { return 'less than a minute'; }
        const hours = Math.floor(minutes / 60);
        const days = Math.floor(hours / 24);
        const [value, unit] = days ? [days, 'day'] : hours ? [hours, 'hour'] : [minutes, 'minute'];
        return value + ' ' + unit + (value === 1 ? '' : 's');
    }

    function row(item, kind) {
        const task = kind === 'tasks';
        const li = document.createElement('li');
        const url = new URL(runUrl);
        url.searchParams.set('case', item.execution_id);
        if (task) { url.searchParams.set('view', 'tasks'); }
        const link = heading('a', task ? item.node_title + ' · ' + item.process_name + ' · #' + item.execution_id
            : item.process_name + ' · #' + item.execution_id);
        link.href = url.href;
        if (String(item.execution_id) === execution) { link.setAttribute('aria-current', 'page'); }
        li.append(link);
        const detail = task ? 'Waiting for ' + item.waiting
            : [item.status === 'waiting_for_human' ? 'Waiting for a step' : '', item.current_step].filter(Boolean).join(' · ');
        if (detail) { li.append(heading('small', detail)); }
        return li;
    }

    function runGroups(items) {
        const sections = [];
        for (const [title, statuses] of [...groups, ['Other', []]]) {
            const rows = items.filter(entry => statuses.length ? statuses.includes(entry.status) : !allowedStatuses.has(entry.status));
            if (!rows.length && ['Cancelled', 'Other'].includes(title)) { continue; }
            const section = document.createElement('section');
            const list = document.createElement('ul');
            list.append(...(rows.length ? rows.map(entry => row(entry, 'runs')) : [heading('li', 'No ' + title.toLowerCase() + ' runs.')]));
            section.append(heading('h3', title), list);
            sections.push(section);
        }
        return sections;
    }

    function render(target, kind, items, message = '') {
        const signature = JSON.stringify([items, message]);
        if (signature === signatures.get(target)) { return; }
        const activeLink = target.contains(document.activeElement) ? document.activeElement.href : null;
        signatures.set(target, signature);
        const rows = message ? [heading(kind === 'tasks' ? 'li' : 'p', message)]
            : kind === 'runs' ? runGroups(items)
                : items.length ? items.map(item => row(item, kind)) : [heading('li', 'No assigned tasks waiting.')];
        target.replaceChildren(...rows);
        if (activeLink) {
            const replacement = [...target.querySelectorAll('a')].find(link => link.href === activeLink);
            (replacement ?? target.closest('section')?.querySelector('h2'))?.focus();
        }
    }

    function refresh(kind) {
        const targets = [...document.querySelectorAll('[data-studio-run-results="' + kind + '"]')];
        if (!targets.some(target => !target.closest('[hidden]')) || pending.has(kind)) { return pending.get(kind); }
        for (const target of targets) {
            if (!signatures.has(target)) { render(target, kind, [], 'Loading…'); }
        }
        const request = fetch(api + '/Creator/' + network[kind] + '/' + encodeURIComponent(tenant))
            .then(async response => {
                if (!response.ok) { throw new Error(); }
                const {data} = await response.json();
                const rows = kind === 'tasks' ? data.map(({waiting_seconds, ...item}) => ({...item, waiting: waitTime(waiting_seconds)})) : data;
                for (const target of targets) { render(target, kind, rows); }
            })
            .catch(() => {
                for (const target of targets) { render(target, kind, [], 'Could not load ' + (kind === 'tasks' ? 'pending tasks.' : 'runs.')); }
            })
            .finally(() => pending.delete(kind));
        pending.set(kind, request);
        return request;
    }

    window.StudioRunLists = {refresh, waitTime};
})();
