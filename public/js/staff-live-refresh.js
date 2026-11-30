(function () {
    'use strict';
    const snapshots = new WeakMap();
    const selector = '[data-live-region]';

    function snapshot(root) {
        return new Map(Array.from(root.querySelectorAll(selector), region => [
            region.dataset.liveRegion, region.cloneNode(true)
        ]));
    }

    function remember(root) {
        snapshots.set(root, snapshot(root));
    }

    function blocked(root) {
        return document.hidden || !!document.querySelector('.modal.show')
            || root.matches('[aria-busy="true"]') || !!root.querySelector('[aria-busy="true"]')
            || (root.contains(document.activeElement) && !!document.activeElement.closest(selector));
    }

    function updateRows(region, previous, incoming) {
        const table = region.querySelector('table');
        const nextTable = incoming.querySelector('table');
        if (!table || !nextTable || table.id !== nextTable.id) return false;
        const body = table.tBodies[0];
        const oldRows = new Map(Array.from(previous.querySelectorAll('tbody > [data-live-key]'), row => [row.dataset.liveKey, row.outerHTML]));
        const liveRows = new Map(Array.from(body.children, row => [row.dataset.liveKey, row]));
        let cursor = body.firstElementChild;
        for (const nextRow of nextTable.tBodies[0].children) {
            const key = nextRow.dataset.liveKey;
            let row = liveRows.get(key);
            if (!row || oldRows.get(key) !== nextRow.outerHTML) {
                const replacement = nextRow.cloneNode(true);
                if (row) {
                    if (cursor === row) cursor = replacement;
                    row.replaceWith(replacement);
                }
                row = replacement;
            }
            if (row !== cursor) body.insertBefore(row, cursor);
            cursor = row.nextElementSibling;
            liveRows.delete(key);
        }
        liveRows.forEach(row => row.remove());
        window.VenturaTables?.refresh(table);
        return true;
    }

    async function refresh(root, page, isCurrent) {
        const previous = snapshots.get(root);
        if (!previous || blocked(root)) return false;
        const response = await fetch(window.vdDashboardPartialUrl(page), { cache: 'no-store' });
        if (!response.ok) throw new Error('Unable to refresh staff data.');
        const html = await response.text();
        if (!isCurrent() || snapshots.get(root) !== previous || blocked(root)) return false;
        const incoming = new DOMParser().parseFromString(html, 'text/html');
        const next = snapshot(incoming);
        const regions = Array.from(root.querySelectorAll(selector));
        if (next.size !== previous.size || regions.length !== next.size || !next.size
            || regions.some(region => !next.has(region.dataset.liveRegion) || !previous.has(region.dataset.liveRegion))) return false;
        const scrollY = window.scrollY;
        let changed = false;
        for (const region of root.querySelectorAll(selector)) {
            const key = region.dataset.liveRegion;
            const before = previous.get(key);
            const after = next.get(key);
            if (!before || !after) return false;
            if (before.innerHTML === after.innerHTML) continue;
            if (!updateRows(region, before, after)) {
                const open = region.querySelector('details')?.open;
                const value = region.tagName === 'SELECT' ? region.value : null;
                region.replaceChildren(...Array.from(after.childNodes, node => node.cloneNode(true)));
                if (value !== null) region.value = value;
                if (open && region.querySelector('details')) region.querySelector('details').open = true;
                window.VenturaTables?.enhance(region);
            }
            changed = true;
        }
        snapshots.set(root, next);
        if (changed) root.querySelector('#depositStatusFilter')?.dispatchEvent(new CustomEvent('ventura:live-updated', { bubbles: true }));
        window.scrollTo({ top: scrollY });
        return true;
    }

    window.StaffLiveRefresh = { remember, refresh };
    const root = document.querySelector('.vd-dash-content');
    if (root) remember(root);
})();
