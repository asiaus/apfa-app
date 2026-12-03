(() => {
    const rail = document.getElementById('workspace-navigation');
    const toggle = document.getElementById('toggle-navigation');
    const dialog = document.getElementById('studio-navigation-dialog');
    if (!rail || !toggle || !dialog) { return; }

    const desktop = matchMedia('(min-width: 1024px)');
    const anchor = document.createComment('desktop navigation');
    rail.before(anchor);
    let expanded = true;
    try { expanded = sessionStorage.getItem('apfa.navigationCollapsed') !== 'true'; } catch {}

    function update() {
        const open = desktop.matches ? expanded : dialog.open;
        rail.hidden = desktop.matches && !expanded;
        document.body.classList.toggle('studio-nav-collapsed', !desktop.matches || !expanded);
        toggle.setAttribute('aria-expanded', String(open));
        toggle.setAttribute('aria-controls', desktop.matches ? rail.id : dialog.id);
        toggle.querySelector('span').textContent = desktop.matches ? (open ? 'Hide navigation' : 'Show navigation') : 'Navigation';
    }

    function placeRail() {
        const hadFocus = rail.contains(document.activeElement);
        if (desktop.matches) {
            if (dialog.open) { dialog.close(); }
            anchor.after(rail);
            toggle.removeAttribute('aria-haspopup');
        } else {
            dialog.append(rail);
            toggle.setAttribute('aria-haspopup', 'dialog');
        }
        update();
        if (hadFocus) { toggle.focus(); }
    }

    toggle.addEventListener('click', () => {
        if (desktop.matches) {
            expanded = !expanded;
            try { sessionStorage.setItem('apfa.navigationCollapsed', String(!expanded)); } catch {}
        } else {
            dialog.showModal();
        }
        update();
    });
    dialog.addEventListener('close', update);
    desktop.addEventListener('change', placeRail);
    placeRail();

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
            document.documentElement.style.setProperty('--workspace-preview-height', (unpinPreview || desktop.matches ? 0 : previewHeight) + 'px');
        }
        const observer = new ResizeObserver(measurePinnedSurfaces);
        observer.observe(header);
        observer.observe(preview);
        window.addEventListener('resize', measurePinnedSurfaces);
        measurePinnedSurfaces();
    }
})();
