/* Drive Placement - case templates.
 *
 * Prefills columns and empty slots to match the front of a case (templates.json): one column per front column,
 * one slot per row (top row first). Each slot carries the bay label printed on the case; it is shown in the empty
 * slot and kept in layout.json (columns[].labels). Drives are not moved, and nothing is saved until Save Layout.
 */
document.addEventListener("DOMContentLoaded", () => {
    const api = window.dpApi;
    if (!api) return;   // main script failed; it shows its own error
    const templates = (typeof dpTemplates !== 'undefined' && dpTemplates && Array.isArray(dpTemplates.templates)) ? dpTemplates.templates : [];
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g,
        c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const shortName = t => String(t.name || '').replace(/^(Synology|QNAP|Asustor)\s+/, '');

    // Status line under the toolbar (announced to screen readers).
    const status = document.createElement('div');
    status.id = 'dp-tpl-status';
    status.className = 'dp-tpl-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    const header = document.querySelector('.dp-header');
    if (header) header.insertAdjacentElement('afterend', status);
    function say(text, kind) {
        status.textContent = text;
        status.className = 'dp-tpl-status' + (kind ? ' dp-tpl-' + kind : '');
    }

    // ---- toolbar button (unlocked mode only, like Add Column) ----
    if (templates.length) {
        const b = document.createElement('button');
        b.id = 'dp-case-template';
        b.className = 'dp-btn dp-btn-secondary';
        b.type = 'button';
        b.textContent = 'Case template';
        b.title = 'Prefill columns and empty slots to match your case front panel';
        api.controlsDiv.insertBefore(b, api.toggleBtn);
        b.addEventListener('click', openTemplateDialog);
    }

    // ---- build columns from a template ----
    function addTemplateColumns(t) {
        const front = Array.isArray(t.front) ? t.front : [];
        const ncols = front.reduce((n, row) => Math.max(n, row.length), 0);
        const cols = [];
        for (let c = 0; c < ncols; c++) {
            const title = ncols === 1 ? shortName(t) : `${shortName(t)} · ${c + 1}`;
            const col = api.createColumnDOM(title);
            const slotsBox = col.querySelector('.dp-column-slots');
            front.forEach(row => {
                if (c >= row.length) return;
                const slot = api.createEmptySlot();
                slot.dataset.bay = String(row[c]);
                slotsBox.appendChild(slot);
            });
            col.draggable = !api.isLocked();
            api.layoutGrid.appendChild(col);
            cols.push(col);
        }
        return cols;
    }
    function clearLayout() {
        api.layoutGrid.querySelectorAll('.dp-card').forEach(card => api.unplacedPool.appendChild(card));
        api.layoutGrid.querySelectorAll('.dp-column').forEach(col => col.remove());
        api.checkUnplacedPool();
    }

    // ---- template picker: native <dialog> (focus trap, Esc, backdrop from the browser) ----
    function frontPreview(t) {
        const trays = t.trays === 'horizontal' ? 'h' : 'v';
        const rows = (t.front || []).map(row =>
            `<div class="dp-tpl-row">${row.map(l => `<span class="dp-tpl-bay dp-tpl-${trays}">${esc(l)}</span>`).join('')}</div>`).join('');
        return `<div class="dp-tpl-front" aria-label="${esc(t.name)} front panel, ${t.bays} bays">${rows}</div>`;
    }
    function sourceHtml(src) {
        // Make the URL in the source text a link; the rest stays text.
        return esc(src).replace(/(https?:\/\/[^\s,;)]+)/g, u => `<a href="${u}" target="_blank" rel="noopener noreferrer">${u}</a>`);
    }
    function openTemplateDialog() {
        let dlg = document.getElementById('dp-tpl-dialog');
        if (dlg) dlg.remove();
        dlg = document.createElement('dialog');
        dlg.id = 'dp-tpl-dialog';
        dlg.className = 'dp-modal dp-tpl-dialog';
        dlg.setAttribute('aria-labelledby', 'dp-tpl-h');
        const vendors = [...new Set(templates.map(t => t.vendor || 'Generic'))];
        const options = vendors.map(v => `<optgroup label="${esc(v)}">` +
            templates.filter(t => (t.vendor || 'Generic') === v).map(t => `<option value="${esc(t.id)}">${esc(t.name)} (${t.bays} bays)</option>`).join('') +
            `</optgroup>`).join('');
        const hasCols = !!api.layoutGrid.querySelector('.dp-column');
        dlg.innerHTML = `
            <form method="dialog">
                <div class="dp-modal-head">
                    <h3 id="dp-tpl-h">Case template</h3>
                    <button type="submit" value="cancel" class="dp-modal-x" title="Close" aria-label="Close">&times;</button>
                </div>
                <p class="dp-modal-note">Adds one column per column of bays on the front of the case, with an empty slot per bay named as on the case. Your drives are not moved: drag them in, then <b>Save Layout</b>.</p>
                <label class="dp-tpl-label" for="dp-tpl-select">Case</label>
                <select id="dp-tpl-select">${options}</select>
                <div id="dp-tpl-preview"></div>
                <p class="dp-tpl-source" id="dp-tpl-source"></p>
                <div class="dp-modal-foot">
                    <button type="submit" value="cancel" class="dp-btn dp-btn-secondary">Cancel</button>
                    ${hasCols ? '<button type="submit" value="replace" class="dp-btn dp-btn-secondary" title="Remove all columns first; their drives go back to the Unplaced pool">Replace layout</button>' : ''}
                    <button type="submit" value="add" class="dp-btn dp-btn-primary">${hasCols ? 'Add columns' : 'Use template'}</button>
                </div>
            </form>`;
        document.body.appendChild(dlg);
        const sel = dlg.querySelector('#dp-tpl-select');
        const show = () => {
            const t = templates.find(x => x.id === sel.value);
            if (!t) return;
            dlg.querySelector('#dp-tpl-preview').innerHTML = frontPreview(t);
            dlg.querySelector('#dp-tpl-source').innerHTML = '<b>Layout source:</b> ' + sourceHtml(t.source || 'none given');
        };
        sel.addEventListener('change', show);
        show();
        dlg.addEventListener('close', () => {
            const t = templates.find(x => x.id === sel.value);
            const act = dlg.returnValue;
            dlg.remove();
            if (!t || (act !== 'add' && act !== 'replace')) return;
            if (act === 'replace') {
                if (!confirm('Remove all columns? Their drives go back to the Unplaced pool. Nothing is saved until you press Save Layout.')) return;
                clearLayout();
            }
            const cols = addTemplateColumns(t);
            api.sizeColumns();
            say(`Added ${cols.length} column${cols.length === 1 ? '' : 's'} for ${t.name} (${t.bays} bays). Drag drives into their bays, then Save Layout.`, 'ok');
        });
        dlg.showModal();
        sel.focus();
    }
});
