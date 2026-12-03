window.ProcessView = (() => {
    function diagram(chart) {
        const node = id => id == null ? null : chart.querySelector('#node' + CSS.escape(String(id)));
        const focusedNode = () => chart.contains(document.activeElement)
            ? document.activeElement.closest('.process-box')?.id.slice(4) : undefined;

        function reveal(box) {
            const frame = chart.getBoundingClientRect();
            const bounds = box.getBoundingClientRect();
            chart.scrollBy(
                bounds.left - frame.left + (bounds.width - chart.clientWidth) / 2,
                bounds.top - frame.top + (bounds.height - chart.clientHeight) / 2
            );
        }

        function restoreFocus(id) {
            // A refresh that removes the focused step still leaves the chart reachable.
            if (id === undefined) { return; }
            const box = node(id);
            (box?.hasAttribute('tabindex') ? box : chart).focus({preventScroll: true});
            if (box) { reveal(box); }
        }

        function mark(id, className, current = false) {
            const previous = chart.querySelector('.' + className);
            const next = node(id);
            if (previous === next) { return null; }
            previous?.classList.remove(className);
            next?.classList.add(className);
            if (current) {
                previous?.removeAttribute('aria-current');
                next?.setAttribute('aria-current', 'step');
            }
            return next;
        }

        function enableNodeFocus(canInspect) {
            for (const box of chart.querySelectorAll('.process-box')) {
                box.tabIndex = 0;
                const label = box.textContent.trim();
                box.title = label;
                if (!canInspect(Number(box.id.slice(4)))) { continue; }
                box.setAttribute('role', 'button');
                box.setAttribute('aria-haspopup', 'dialog');
                box.setAttribute('aria-label', 'Inspect ' + label);
            }
        }

        return {focusedNode, restoreFocus, reveal, mark, enableNodeFocus};
    }

    function filterTemplates({input, list, items, status, folders}) {
        const entries = [...list.querySelectorAll(items)].map(item => ({
            item,
            text: (item.querySelector('a').textContent + ' ' + (item.dataset.folder || '')).toLocaleLowerCase(),
        }));
        const folderEntries = folders ? [...list.querySelectorAll(folders)] : [];
        let openFolders;
        function filter() {
            const term = input.value.trim().toLocaleLowerCase();
            const words = term ? term.split(/\s+/) : [];
            if (term && list instanceof HTMLDetailsElement) { list.open = true; }
            list.classList.toggle('template-search-active', Boolean(term));
            let count = 0;
            for (const {item, text} of entries) {
                item.hidden = !words.every(word => text.includes(word));
                if (!item.hidden) { count++; }
            }
            if (term && !openFolders) { openFolders = new Set(folderEntries.filter(folder => folder.open)); }
            for (const folder of folderEntries) {
                folder.hidden = Boolean(term && !folder.querySelector(items + ':not([hidden])'));
                if (!(folder instanceof HTMLDetailsElement)) { continue; }
                if (term) { folder.open = !folder.hidden; }
                else if (openFolders) { folder.open = openFolders.has(folder); }
            }
            if (!term) { openFolders = null; }
            status.textContent = term ? (count ? count + (count === 1 ? ' template found.' : ' templates found.')
                : 'No matching templates.') : '';
        }
        input.addEventListener('input', filter);
        input.addEventListener('change', () => {
            history.replaceState({...history.state, [input.id]: input.value}, '');
        });
        function restore() {
            input.value = history.state?.[input.id] ?? input.value;
            filter();
        }
        window.addEventListener('pageshow', restore);
        restore();
    }

    return {diagram, filterTemplates};
})();
