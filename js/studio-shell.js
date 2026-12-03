(() => {
    const rail = document.getElementById('workspace-navigation');
    const navigation = document.getElementById('studio-navigation');
    const launcher = document.getElementById('studio-launcher');
    const toggle = document.getElementById('toggle-navigation');
    const dialog = document.getElementById('studio-navigation-dialog');
    const pin = document.getElementById('studio-panel-pin');
    if (!rail || !navigation || !launcher || !toggle || !dialog || !pin) { return; }

    const desktop = matchMedia('(min-width: 1024px)');
    const anchor = document.createComment('desktop navigation');
    navigation.before(anchor);
    const panels = new Map([...rail.querySelectorAll('[data-studio-panel-content]')]
        .map(element => [element.dataset.studioPanelContent, element]));
    const recentPopup = rail.querySelector('#studio-recent-popover');
    const panelButtons = [...launcher.querySelectorAll('[data-studio-panel]')];
    const disclosures = [...launcher.querySelectorAll('details')];
    const catalog = panels.get('catalog');
    const catalogSearch = catalog?.querySelector('#template-search');
    const catalogLinks = [...launcher.querySelectorAll('[data-open-catalog]')];
    let expanded = true;
    const initialPanel = rail.dataset.initialPanel;
    const panelKey = 'apfa.studioPanel.' + JSON.stringify([rail.dataset.account, rail.dataset.workspace]);
    let lastPanel;
    try { lastPanel = sessionStorage.getItem(panelKey); } catch {}
    let panel = [history.state?.studioPanel, initialPanel, lastPanel, 'home'].find(name => panels.has(name));
    let popup = false;
    let hoverPanel;
    let visibleRuntimePanel;
    let dismissTimer;
    let popupTrigger = [...launcher.querySelectorAll('[data-studio-panel], [data-hover-panel]')]
        .find(control => (control.dataset.studioPanel ?? control.dataset.hoverPanel) === panel);
    try { expanded = sessionStorage.getItem('apfa.navigationCollapsed') !== 'true'; } catch {}

    function update() {
        const panelOpen = !desktop.matches || expanded || popup;
        const displayedPanel = hoverPanel ?? panel;
        rail.hidden = !panelOpen;
        for (const [name, element] of panels) { element.hidden = name !== displayedPanel; }
        const runtimePanel = panelOpen && (desktop.matches || dialog.open) && ['runs', 'tasks'].includes(displayedPanel)
            ? displayedPanel : null;
        if (runtimePanel && runtimePanel !== visibleRuntimePanel) { window.StudioRunLists?.refresh(runtimePanel); }
        visibleRuntimePanel = runtimePanel;
        if (!panelOpen || displayedPanel !== 'processes') { recentPopup?.hidePopover(); }
        rail.classList.toggle('studio-process-panel-active', displayedPanel === 'processes');
        for (const button of panelButtons) {
            button.setAttribute('aria-expanded', String(panelOpen && (desktop.matches || dialog.open) && button.dataset.studioPanel === displayedPanel));
        }
        if (panel !== 'catalog') {
            for (const link of launcher.querySelectorAll('[data-open-catalog][aria-current]')) {
                link.removeAttribute('aria-current');
            }
        }
        document.body.classList.toggle('studio-nav-collapsed', !desktop.matches || !expanded);
        navigation.classList.toggle('studio-panel-popup', desktop.matches && !expanded && popup);
        toggle.setAttribute('aria-expanded', String(dialog.open));
        pin.setAttribute('aria-pressed', String(expanded));
        pin.title = expanded ? 'Unpin workspace panel' : 'Pin workspace panel';
    }

    function placeRail() {
        const hadFocus = dialog.contains(document.activeElement) || navigation.contains(document.activeElement)
            || document.activeElement === toggle;
        if (desktop.matches) {
            if (dialog.open) { dialog.close(); }
            anchor.after(navigation);
        } else {
            dialog.append(navigation);
        }
        update();
        if (hadFocus) { (desktop.matches ? popupTrigger : toggle)?.focus(); }
    }

    pin.addEventListener('click', () => {
        if (hoverPanel && !expanded) { rememberPanel(hoverPanel); }
        hoverPanel = undefined;
        expanded = !expanded;
        popup = false;
        try { sessionStorage.setItem('apfa.navigationCollapsed', String(!expanded)); } catch {}
        update();
        if (!expanded) { popupTrigger?.focus(); }
    });
    toggle.addEventListener('click', () => {
        dialog.showModal();
        update();
    });
    function closeDisclosures(except) {
        for (const disclosure of disclosures) {
            if (disclosure !== except) { disclosure.open = false; }
        }
    }
    function dismissPopup() {
        clearTimeout(dismissTimer);
        if (!desktop.matches || (expanded && !hoverPanel)) { return; }
        popup = false;
        hoverPanel = undefined;
        closeDisclosures();
        for (const menu of rail.querySelectorAll(':popover-open')) { menu.hidePopover(); }
        update();
    }
    navigation.addEventListener('pointerover', () => clearTimeout(dismissTimer));
    launcher.addEventListener('pointerover', event => {
        if (event.pointerType !== 'mouse' || !desktop.matches || rail.querySelector(':focus-visible')) { return; }
        const trigger = event.target.closest('.studio-launch-item');
        if (!trigger || trigger.contains(event.relatedTarget) || trigger.closest('.studio-launch-extra')) { return; }
        if (expanded && !['runs', 'tasks', 'connect'].includes(trigger.dataset.hoverPanel)) {
            if (hoverPanel) { dismissPopup(); }
            return;
        }
        if (trigger.matches('summary')) {
            dismissPopup();
            trigger.parentElement.open = true;
            return;
        }
        const requested = trigger.dataset.studioPanel ?? trigger.dataset.hoverPanel ?? (trigger.dataset.openCatalog ? 'catalog' : null);
        if (!panels.has(requested)) { return; }
        closeDisclosures();
        popup = true;
        hoverPanel = requested;
        popupTrigger = trigger;
        if (requested === 'catalog') {
            showCatalogSection(trigger.dataset.openCatalog);
        }
        if (requested === 'history') { panels.get(requested).open = true; }
        update();
    });
    navigation.addEventListener('pointerout', event => {
        if (event.pointerType !== 'mouse' || navigation.contains(event.relatedTarget)) { return; }
        dismissTimer = setTimeout(() => {
            if (!rail.querySelector(':focus-visible, :popover-open')) { dismissPopup(); }
        }, 150);
    });
    function rememberPanel(name) {
        panel = name;
        history.replaceState({...history.state, studioPanel: name}, '');
        try { sessionStorage.setItem(panelKey, name); } catch {}
    }
    function selectPanel(requested, trigger, focusTarget) {
        if (!panels.has(requested)) { return; }
        hoverPanel = undefined;
        rememberPanel(requested);
        popup = true;
        popupTrigger = trigger;
        closeDisclosures();
        if (!desktop.matches && !dialog.open && focusTarget) { dialog.showModal(); }
        const section = panels.get(requested);
        if (section instanceof HTMLDetailsElement) { section.open = true; }
        update();
        focusTarget?.focus();
    }
    function showCatalogSection(sectionId) {
        catalog.querySelector('[data-standard-catalog]').hidden = sectionId !== 'template-library';
        for (const details of catalog.querySelectorAll(':scope > details')) {
            details.hidden = sectionId !== 'template-library' && details.id !== sectionId;
        }
        const section = document.getElementById(sectionId);
        if (section instanceof HTMLDetailsElement) {
            section.open = true;
            return section.querySelector('summary');
        }
        return catalogSearch;
    }
    function markCatalogSection(sectionId) {
        for (const link of catalogLinks) {
            if (link.dataset.openCatalog === sectionId) { link.setAttribute('aria-current', 'location'); }
            else { link.removeAttribute('aria-current'); }
        }
    }
    function openCatalog(sectionId, trigger) {
        history.replaceState({...history.state, catalogSection: sectionId}, '');
        selectPanel('catalog', trigger, showCatalogSection(sectionId));
        markCatalogSection(sectionId);
    }
    if (catalog) {
        ProcessView.filterTemplates({input: catalogSearch, list: catalog, items: '[data-catalog-template]',
            folders: '[data-template-folder]', status: document.getElementById('template-search-status')});
        const requestedSection = history.state?.catalogSection || location.hash.slice(1);
        const initialSection = catalogLinks.some(link => link.dataset.openCatalog === requestedSection)
            ? requestedSection : catalog.dataset.section;
        showCatalogSection(initialSection);
        if (panel === 'catalog') { markCatalogSection(initialSection); }
        navigation.addEventListener('studio:open-catalog', () => {
            const examples = document.getElementById('test-workflows-library');
            if (examples) { examples.open = true; }
            openCatalog('template-library', catalogLinks.find(link => link.dataset.openCatalog === 'template-library'));
        });
        catalog.querySelector('#close-template-library').addEventListener('click', () => {
            if (desktop.matches && !expanded) {
                dismissPopup();
                popupTrigger?.focus();
            } else if (['runs', 'tasks', 'connect'].includes(initialPanel)) {
                selectPanel(initialPanel, null, panels.get(initialPanel).querySelector('h2'));
            } else {
                const name = rail.dataset.workspace && rail.dataset.workspace !== '__library__' ? 'processes' : 'space';
                panelButtons.find(button => button.dataset.studioPanel === name)?.click();
            }
        });
        catalog.addEventListener('click', event => {
            const link = event.target.closest('a.standard-template');
            if (link) { history.replaceState({...history.state, catalogSelection: link.href}, ''); }
        });
        function restoreCatalogSelection() {
            const selected = history.state?.catalogSelection;
            if (!selected || panel !== 'catalog' || rail.hidden) { return; }
            const link = [...catalog.querySelectorAll('a.standard-template')].find(item => item.href === selected);
            for (let parent = link?.parentElement; parent && parent !== catalog; parent = parent.parentElement) {
                if (parent instanceof HTMLDetailsElement && !parent.hidden) { parent.open = true; }
            }
            if (link?.getClientRects().length) {
                link.focus({preventScroll: true});
                link.scrollIntoView({block: 'nearest', inline: 'nearest'});
            }
        }
        window.addEventListener('pageshow', event => {
            if (event.persisted || performance.getEntriesByType('navigation')[0]?.type === 'back_forward') {
                restoreCatalogSelection();
            }
        });
    }
    rail.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (dialog.open && link?.hash && link.pathname === location.pathname && link.search === location.search) {
            dialog.close();
        }
        if (!desktop.matches || expanded || !popup || event.target.closest('#studio-panel-pin')) { return; }
        queueMicrotask(() => {
            if (link || document.querySelector('dialog[open]')) {
                if (hoverPanel) { rememberPanel(hoverPanel); }
                dismissPopup();
            }
        });
    });
    for (const [selector, name] of [['[data-studio-open-processes]', 'processes'], ['[data-studio-open-space]', 'space']]) {
        document.querySelector(selector)?.addEventListener('click', () => {
            selectPanel(name, panelButtons.find(button => button.dataset.studioPanel === name), panels.get(name).querySelector('h2'));
        });
    }
    launcher.addEventListener('click', event => {
        const catalogLink = event.target.closest('[data-open-catalog]');
        if (catalog && catalogLink) {
            event.preventDefault();
            openCatalog(catalogLink.dataset.openCatalog, catalogLink);
            return;
        }
        const button = event.target.closest('[data-studio-panel], [data-hover-panel="history"]');
        if (button) {
            const requested = button.dataset.studioPanel ?? button.dataset.hoverPanel;
            event.preventDefault();
            const section = panels.get(requested);
            selectPanel(requested, button, section?.querySelector(':is(h2, summary, .studio-brand)'));
        }
        const link = event.target.closest('a');
        if (link && !event.defaultPrevented) {
            closeDisclosures();
            dismissPopup();
        }
    });
    for (const disclosure of disclosures) {
        disclosure.addEventListener('toggle', () => {
            if (disclosure.open) { closeDisclosures(disclosure); }
        });
    }
    document.addEventListener('click', event => {
        if (!launcher.contains(event.target)) { closeDisclosures(); }
    });
    document.addEventListener('pointerdown', event => {
        if (!navigation.contains(event.target) && (popup || disclosures.some(item => item.open))) { dismissPopup(); }
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || rail.querySelector(':popover-open')) { return; }
        const disclosure = disclosures.find(item => item.open && item.contains(document.activeElement));
        if (disclosure) {
            event.preventDefault();
            disclosure.open = false;
            disclosure.querySelector('summary').focus();
        } else if (desktop.matches && !expanded && popup && navigation.contains(document.activeElement)) {
            event.preventDefault();
            dismissPopup();
            popupTrigger?.focus();
        }
    });
    dialog.addEventListener('close', () => {
        closeDisclosures();
        update();
    });
    desktop.addEventListener('change', placeRail);
    if (panel === 'history') { panels.get(panel).open = true; }
    placeRail();
    const draftLanding = rail.hasAttribute('data-draft-landing');
    if (draftLanding || (rail.hasAttribute('data-focus-process') && panel === 'processes')) {
        if (draftLanding && !desktop.matches) {
            rememberPanel('processes');
            update();
            document.getElementById('studio-draft-title').focus({preventScroll: true});
        } else {
            const current = rail.querySelector('[data-studio-process][aria-current="page"]');
            selectPanel('processes', popupTrigger, current);
        }
        const url = new URL(location.href);
        url.searchParams.delete('navigation');
        history.replaceState(history.state, '', url);
    }

    rail.querySelector('.studio-space-open')?.addEventListener('submit', event => {
        event.preventDefault();
        const form = event.currentTarget;
        const id = form.elements.organization.value.trim();
        if (!/^[A-Za-z0-9_.:-]{1,64}$/.test(id) || id === '__library__') {
            const status = form.querySelector('[role="status"]');
            status.textContent = 'Enter a valid organization ID.';
            status.hidden = false;
            return;
        }
        location.assign(form.action + '/' + encodeURIComponent(id) + '/0?navigation=space');
    });

    const browser = rail.querySelector('.studio-process-browser');
    if (browser) {
        const search = browser.querySelector('input');
        const results = browser.querySelector('#studio-process-results');
        const entries = [...results.querySelectorAll('[data-process-row]')];
        const folders = [...results.querySelectorAll('[data-process-folder]')];
        const links = [...results.querySelectorAll('[data-studio-process]')];
        const processes = new Map(links.map(link => [link.dataset.studioProcess, link]));
        const status = browser.querySelector('[role="status"]');
        const recent = browser.querySelector('.studio-recent');
        const recentList = recent.querySelector('[data-studio-recent-list]');
        const recentAll = recentPopup.querySelector('[data-studio-recent-all]');
        const storage = 'apfa.recentProcesses.' + JSON.stringify([browser.dataset.account, browser.dataset.workspace]);
        const current = links.find(link => link.matches('[aria-current="page"]'));
        let openBeforeSearch = null;

        function renderProcesses() {
            const words = search.value.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
            if (words.length && !openBeforeSearch) { openBeforeSearch = new Set(folders.filter(folder => folder.open)); }
            let count = 0;
            for (const entry of entries) {
                const text = (entry.querySelector('a').getAttribute('aria-label') + ' ' + entry.dataset.path).toLocaleLowerCase();
                entry.hidden = !words.every(word => text.includes(word));
                if (!entry.hidden) { count++; }
                const resultPath = entry.querySelector('[data-result-path]');
                resultPath.hidden = !words.length;
            }
            for (const folder of folders) {
                folder.hidden = Boolean(words.length && !folder.querySelector('[data-process-row]:not([hidden])'));
                if (words.length) { folder.open = !folder.hidden; }
                else if (openBeforeSearch) { folder.open = openBeforeSearch.has(folder); }
            }
            if (!words.length) { openBeforeSearch = null; }
            status.textContent = words.length ? (count ? `${count} found` : 'No matching processes.') : '';
        }

        let recentIds = [];
        try {
            const stored = JSON.parse(localStorage.getItem(storage) || '[]');
            if (Array.isArray(stored)) { recentIds = stored.filter(id => processes.has(id)); }
        } catch {}
        if (current) { recentIds = [current.dataset.studioProcess, ...recentIds]; }
        recentIds = [...new Set(recentIds)].slice(0, 50);
        try { localStorage.setItem(storage, JSON.stringify(recentIds)); } catch {}
        for (const [index, id] of recentIds.entries()) {
            const link = processes.get(id).cloneNode(true);
            if (index < 4) { recentList.append(link.cloneNode(true)); }
            recentAll.append(link);
        }
        recent.querySelector('[data-studio-recent-empty]').hidden = recentIds.length > 0;
        recent.querySelector('[data-recent-more]').hidden = recentIds.length <= 4;
        search.addEventListener('input', renderProcesses);
        renderProcesses();
    }

    const mailboxForm = document.querySelector('.mailbox-form');
    if (mailboxForm) {
        const button = mailboxForm.querySelector('button[type="submit"]');
        const status = mailboxForm.querySelector('.studio-form-status');
        mailboxForm.addEventListener('submit', event => {
            if (button.disabled) {
                event.preventDefault();
                return;
            }
            button.disabled = true;
            status.textContent = 'Saving sender…';
        });
        window.addEventListener('pageshow', () => {
            button.disabled = false;
            status.textContent = '';
        });
    }

    document.addEventListener('click', event => {
        const opener = event.target.closest('[data-studio-show-dialog]');
        if (!opener) { return; }
        const modal = document.getElementById(opener.dataset.studioShowDialog);
        if (!modal || modal.open) { return; }
        const fromNavigation = rail.contains(opener) && (dialog.open || !expanded || hoverPanel);
        if (dialog.open) { dialog.close(); }
        if (fromNavigation) {
            const restore = desktop.matches ? popupTrigger : toggle;
            dismissPopup();
            restore?.focus();
        }
        modal.showModal();
    });
    const initialDialog = document.querySelector('[data-studio-dialog-on-load]');
    if (initialDialog) {
        const url = new URL(location.href);
        url.searchParams.delete('new');
        history.replaceState(history.state, '', url);
        document.querySelector('main [data-studio-show-dialog="' + initialDialog.id + '"]')?.focus();
        initialDialog.showModal();
    }

    const header = document.querySelector('.studio-workflow');
    const preview = document.querySelector('.preview-panel');
    if (header && preview) {
        function measurePinnedSurfaces() {
            const headerHeight = header.offsetHeight;
            const previewHeight = preview.offsetHeight;
            const unpinPreview = innerHeight - headerHeight - previewHeight < 240;
            const unpinHeader = innerHeight - headerHeight < 240;
            document.body.classList.toggle('studio-unpin-preview', unpinPreview);
            document.body.classList.toggle('studio-unpin-header', unpinHeader);
            document.documentElement.style.setProperty('--workspace-header-height', (unpinHeader ? 0 : headerHeight) + 'px');
            document.documentElement.style.setProperty('--workspace-preview-height', (unpinPreview ? 0 : previewHeight) + 'px');
        }
        const observer = new ResizeObserver(measurePinnedSurfaces);
        observer.observe(header);
        observer.observe(preview);
        window.addEventListener('resize', measurePinnedSurfaces);
        measurePinnedSurfaces();
    }
})();
