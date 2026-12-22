define('eli-industrial-crm:views/spreadsheet-import', ['view'], View => {
    const root = 'EliSpreadsheetImport';
    const dateFields = new Set(['closeDate', 'dateEndDate']);

    function node(tag, text, className) {
        const item = document.createElement(tag);
        if (text != null) item.textContent = text;
        if (className) item.className = className;
        return item;
    }

    function button(label, click, primary = false) {
        const item = node('button', label, 'btn btn-lg ' + (primary ? 'btn-primary' : 'btn-default'));
        item.type = 'button';
        item.addEventListener('click', click);
        return item;
    }

    function resultText(counts) {
        return `Imported ${counts.created}, updated ${counts.updated}, skipped ${counts.skipped}, ${counts.errors} ${counts.errors === 1 ? 'error' : 'errors'}. ${counts.empty} blank rows ignored.`;
    }

    return class extends View {
        template = 'eli-industrial-crm:spreadsheet-import';

        async afterRender() {
            const css = new URL('client/custom/modules/eli-industrial-crm/res/spreadsheet-import.css', document.baseURI).href;
            if (![...document.styleSheets].some(sheet => sheet.href === css)) {
                const link = node('link');
                link.rel = 'stylesheet';
                link.href = css;
                document.head.append(link);
            }
            const get = selector => this.el.querySelector('.import-' + selector);
            this.status = get('status');
            this.review = get('review');
            this.result = get('result');
            this.history = get('history');
            const file = get('file');
            const kind = get('kind');
            if ([...kind.options].some(option => option.value === this.options.kind)) kind.value = this.options.kind;
            const sheet = get('sheet');
            const preview = get('preview');
            const invalidate = () => {
                get('sheet-label').hidden = !file.files[0]?.name.toLowerCase().endsWith('.xlsx');
                this.review.replaceChildren();
                this.result.replaceChildren();
            };
            for (const input of [file, kind, sheet]) input.addEventListener('change', invalidate);
            preview.addEventListener('click', () => this.run(preview, async () => {
                if (!file.files[0]) throw new Error('Choose a spreadsheet first.');
                const selected = file.files[0];
                if (selected.size > 1048576) throw new Error('Choose a file up to 1 MB.');
                this.review.replaceChildren();
                this.result.replaceChildren();
                let contents;
                if (/\.xlsx$/i.test(selected.name)) {
                    const bytes = new Uint8Array(await selected.arrayBuffer());
                    let binary = '';
                    for (let i = 0; i < bytes.length; i += 8192) binary += String.fromCharCode(...bytes.subarray(i, i + 8192));
                    contents = btoa(binary);
                } else {
                    try {
                        contents = new TextDecoder('utf-8', {fatal: true}).decode(await selected.arrayBuffer());
                    } catch {
                        throw new Error('Save the file as UTF-8 CSV and try again.');
                    }
                }
                await this.preview({kind: kind.value, file: selected.name, sheet: sheet.value.trim(), contents});
            }));
            await this.run(null, async () => {
                await this.showHistory();
                get('upload').hidden = false;
            });
        }

        async run(control, action) {
            if (this.busy) return;
            this.busy = true;
            if (control) control.disabled = true;
            this.status.textContent = 'Working…';
            try {
                await action();
                this.status.textContent = '';
            } catch (error) {
                const reason = error?.getResponseHeader?.('X-Status-Reason');
                this.status.textContent = error instanceof Error ? error.message :
                    error?.status < 500 && reason ? reason : 'The CRM could not finish the request. Check Recent imports before trying again.';
                this.status.scrollIntoView({block: 'nearest'});
            } finally {
                this.busy = false;
                if (control) control.disabled = false;
            }
        }

        async preview(payload, focus = 'map') {
            const data = await Espo.Ajax.postRequest(root + '/preview', payload);
            const title = node('h2', 'Here’s what I found');
            const rowsInfo = node('p', `${data.rows.length} data rows, ${data.headers.length} columns and ${data.empty} blank rows${data.sheet ? ' in ' + data.sheet : ''}.`);
            const columns = node('p', 'Columns: ' + data.headers.join(', '));
            const mapped = node('div', null, 'import-fields');
            const selectors = new Map();
            for (const [field, title] of Object.entries(data.fields)) {
                const label = node('label', title);
                const select = node('select', null, 'form-control');
                select.add(new Option('Do not import', ''));
                for (const header of data.headers) select.add(new Option(header, header));
                select.value = data.mapping[field] || '';
                if (dateFields.has(field)) label.title = 'Use YYYY-MM-DD for dates';
                label.append(select);
                mapped.append(label);
                selectors.set(field, select);
            }
            const map = button('Review mapped rows', () => this.run(map, async () => {
                const mapping = Object.fromEntries([...selectors].filter(([, select]) => select.value)
                    .map(([field, select]) => [field, select.value]));
                await this.preview({...payload, mapping, decisions: {}}, 'rows');
            }), true);
            const review = node('div');
            const visibleRows = node('div', null, 'import-rows');
            const choices = new Map();
            const stats = node('p', `${data.rows.filter(row => !row.errors.length && row.action === 'new').length} to import, ${data.rows.filter(row => !row.errors.length && row.action === 'update').length} to update, ${data.rows.filter(row => !row.errors.length && row.action === 'skip').length} to skip, ${data.rows.filter(row => row.errors.length).length} with errors.`);
            for (const row of data.rows) {
                const item = node('article', null, 'panel panel-default import-row');
                const name = [row.values.name || row.values.firstName, row.values.lastName].filter(Boolean).join(' ');
                item.append(node('h4', `Row ${row.line}${name ? ' — ' + name : ''}`));
                for (const message of [...row.errors, ...row.warnings, row.duplicate].filter(Boolean)) item.append(node('p', message));
                if (row.visibleTarget) {
                    const link = node('a', row.targetName || 'Open existing record');
                    link.href = '#' + encodeURIComponent(data.scope) + '/view/' + encodeURIComponent(row.visibleTarget);
                    item.append(link);
                }
                const values = node('details');
                const fieldList = node('ul');
                for (const [field, value] of Object.entries(row.values)) {
                    if (data.fields[field]) fieldList.append(node('li', `${data.fields[field]}: ${value}`));
                }
                if (fieldList.childElementCount) {
                    values.append(node('summary', 'See mapped values'), fieldList);
                    item.append(values);
                }
                if (Object.keys(row.linkedNames).length) item.append(node('p', 'Links to ' + Object.values(row.linkedNames).join(', ')));
                if (!row.errors.length) {
                    const label = node('label', 'What to do');
                    const select = node('select', null, 'form-control');
                    select.add(new Option('Skip', 'skip'));
                    select.add(new Option(row.duplicate ? 'Create anyway' : 'Import as new', 'new'));
                    if (row.changes.length) {
                        select.add(new Option('Update existing record', 'update'));
                        const changes = node('ul');
                        for (const change of row.changes) {
                            changes.append(node('li', `${data.fields[change.field]}: ${change.before ?? 'Blank'} → ${change.after ?? 'Blank'}`));
                        }
                        item.append(node('p', 'Changes to ' + (row.targetName || 'the matching record')), changes,
                            node('p', 'Updates keep existing email, phone and linked records.'));
                        if (row.changes.some(change => change.field.startsWith('address'))) {
                            item.append(node('p', 'An address update clears existing map coordinates for review.'));
                        }
                    }
                    select.value = row.action;
                    label.append(select);
                    item.append(label);
                    choices.set(row.line, select);
                }
                visibleRows.append(item);
            }
            const reviewChoices = button('Review row choices', () => this.run(reviewChoices, async () => {
                const decisions = Object.fromEntries([...choices].map(([line, select]) => [line, select.value]));
                await this.preview({...payload, mapping: data.mapping, decisions}, 'rows');
            }), true);
            const confirm = button('Confirm import', () => this.run(confirm, async () => {
                const result = await Espo.Ajax.postRequest(root + '/apply', {...payload, mapping: data.mapping,
                    token: data.token, reviewId: data.reviewId, expires: data.expires, confirmed: true});
                this.review.replaceChildren();
                try {
                    await this.showHistory();
                } finally {
                    this.result.replaceChildren(node('h2', 'Import result'), this.showBatch(result));
                    this.result.scrollIntoView({block: 'start'});
                }
            }), true);
            for (const select of selectors.values()) {
                select.addEventListener('change', () => { confirm.disabled = reviewChoices.disabled = true; });
            }
            for (const select of choices.values()) select.addEventListener('change', () => { confirm.disabled = true; });
            const rowTitle = node('h3', 'Review duplicates and errors');
            const actions = node('div', null, 'import-row-actions');
            actions.append(reviewChoices, confirm);
            review.append(rowTitle, stats, node('p', 'Rows with errors stay out of the CRM. Correct them in the file and preview again.'), visibleRows, actions);
            this.review.replaceChildren(title, rowsInfo, columns, node('h3', 'Match columns to CRM fields'), mapped, map, review);
            if (focus === 'rows') rowTitle.scrollIntoView({block: 'start'});
            else title.scrollIntoView({block: 'start'});
        }

        showBatch(batch) {
            const item = node('article', null, 'panel panel-default import-row');
            item.append(node('h3', batch.file), node('p', `${batch.by || 'CRM user'} · ${batch.importedAt} UTC`),
                node('p', resultText(batch.counts)));
            if (batch.issues.length) {
                const list = node('ul');
                for (const issue of batch.issues) list.append(node('li', `Row ${issue.row} — ${issue.result}. ${issue.reasons.join(' ')}`));
                const details = node('details');
                details.append(node('summary', 'See skipped rows and errors'), list);
                item.append(details);
            }
            if (batch.undoneAt) {
                item.append(node('p', 'Undone on ' + batch.undoneAt + ' UTC.'));
            } else if (batch.counts.created + batch.counts.updated > 0) {
                const undo = button('Undo this import', () => this.run(undo, async () => {
                    if (!window.confirm('Undo the records created or updated by this import?')) return;
                    const undone = await Espo.Ajax.postRequest(root + '/undo', {id: batch.id});
                    try {
                        await this.showHistory();
                    } finally {
                        this.result.replaceChildren(node('h2', 'Import undone'), this.showBatch(undone));
                        this.result.scrollIntoView({block: 'start'});
                    }
                }));
                item.append(undo);
            }
            return item;
        }

        async showHistory(offset = 0) {
            const {batches, hasMore} = await Espo.Ajax.getRequest(root, {offset});
            this.history.replaceChildren(node('h2', 'Recent imports'));
            if (!batches.length) this.history.append(node('p', 'No imports on this page.'));
            for (const batch of batches) this.history.append(this.showBatch(batch));
            if (offset > 0) {
                const newer = button('Newer imports', () => this.run(newer, () => this.showHistory(offset - 25)));
                this.history.append(newer);
            }
            if (hasMore) {
                const older = button('Older imports', () => this.run(older, () => this.showHistory(offset + 25)));
                this.history.append(older);
            }
        }
    };
});
