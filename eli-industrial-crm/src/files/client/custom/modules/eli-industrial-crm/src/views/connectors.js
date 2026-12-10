define('eli-industrial-crm:views/connectors', ['view'], View => {
    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(label, handler) {
        const control = element('button', label, 'btn btn-default');
        control.type = 'button';
        control.onclick = handler;
        return control;
    }

    function field(parent, title, tag = 'input', values = {}) {
        const label = element('label', title, 'form-group');
        label.style.display = 'block';
        const control = element(tag, null, 'form-control');
        for (const [value, name] of Object.entries(values)) {
            const option = element('option', name);
            option.value = value;
            control.append(option);
        }
        label.append(control);
        parent.append(label);
        return control;
    }

    function post(data) {
        return Espo.Ajax.postRequest('EliConnectors', data);
    }

    return class extends View {
        template = 'eli-industrial-crm:connectors';

        afterRender() {
            this.status = this.el.querySelector('[role=status]');
            this.cards = this.el.querySelector('[data-role=connectors]');
            this.refreshButton = this.el.querySelector('[data-action=refresh]');
            this.refreshButton.onclick = () => this.refresh();
            this.refresh();
        }

        async refresh(message) {
            this.refreshButton.disabled = true;
            this.cards.replaceChildren();
            this.status.textContent = 'Checking connections…';
            try {
                const states = await Espo.Ajax.getRequest('EliConnectors');
                const messages = Object.values(states).map(state => state.message);
                const sharedMessage = messages.every(value => value === messages[0]) ? messages[0] : null;
                this.status.textContent = message || sharedMessage || '';
                for (const [id, state] of Object.entries(states)) {
                    this.cards.append(this.card(id, state, sharedMessage));
                }
            } catch {
                this.status.textContent = 'Connector status is temporarily unavailable. Try refreshing.';
            } finally {
                this.refreshButton.disabled = false;
            }
        }

        card(id, state, sharedMessage) {
            const column = element('section', null, 'col-xs-12 col-sm-6 col-lg-4');
            const panel = element('div', null, 'panel panel-default');
            const body = element('div', null, 'panel-body');
            body.append(element('h2', state.label, 'h4'), element('p', state.description),
                element('p', state.connected ? 'Connected' : 'Not connected'));
            if ((state.message && !sharedMessage) || state.pending) {
                body.append(element('p', state.message || 'Authorization is pending. Refresh after completing it.', 'help-block'));
            }
            const status = element('p', null, 'help-block');
            status.setAttribute('role', 'status');
            const output = element('div');
            const actions = element('div', null, 'btn-toolbar');
            for (const [operation, title] of [['connect', 'Connect'], ['disconnect', 'Disconnect']]) {
                const control = button(title, () => {
                    if (state.message) {
                        status.textContent = state.message;
                        return;
                    }
                    if (operation === 'connect' && (state.connected || state.pending)) {
                        status.textContent = state.connected ? 'This account is already connected.' : 'Authorization is pending.';
                        return;
                    }
                    if (operation === 'disconnect' && !state.connected && !state.pending) {
                        status.textContent = 'There is no connection to disconnect.';
                        return;
                    }
                    this.run(control, status, async () => {
                        const result = await post({connector: id, operation});
                        if (result.authorizationUrl) {
                            window.location.assign(result.authorizationUrl);
                        } else {
                            await this.refresh(result.message);
                        }
                    });
                });
                control.setAttribute('aria-label', title + ' ' + state.label);
                actions.append(control);
            }
            for (const [kind, title] of Object.entries(state.reads)) {
                const read = button(title, () => this.run(read, status, async () => {
                    const result = await post({connector: id, operation: 'read', kind});
                    status.textContent = result.message || result.rows.length + ' results loaded.';
                    output.replaceChildren();
                    if (!result.rows) return;
                    let search;
                    if (id === 'googledrive') search = field(output, 'Search listed files', 'input');
                    const rows = element('ul');
                    const render = () => {
                        const query = search?.value.trim().toLowerCase() || '';
                        const filtered = result.rows.filter(row => !query || String(row.name || '').toLowerCase().includes(query));
                        rows.replaceChildren(...filtered.map(row => element('li', Object.values(row)
                            .map(value => value == null || value === '' ? 'Missing' : value).join(' · '))));
                        if (!filtered.length) rows.append(element('li', 'No matching results.'));
                    };
                    if (search) search.oninput = render;
                    output.append(rows);
                    render();
                }));
                actions.append(read);
            }
            if (id === 'microsoft_excel') {
                actions.append(button('Preview XLSX', () => this.preview(output, status)));
            }
            for (const [action, title] of Object.entries(state.drafts)) {
                actions.append(button(title, () => this.draft(output, status, id, action, title)));
            }
            body.append(actions, status, output);
            panel.append(body);
            column.append(panel);
            return column;
        }

        async run(control, status, execute) {
            control.disabled = true;
            status.textContent = 'Working…';
            try {
                await execute();
            } catch {
                status.textContent = 'Could not complete the request. Check the inputs and try again.';
            } finally {
                control.disabled = false;
            }
        }

        preview(output, status) {
            output.replaceChildren();
            status.textContent = 'Choose a workbook and optional range. Preview creates no CRM records.';
            const file = field(output, 'Workbook (.xlsx)');
            file.type = 'file';
            file.accept = '.xlsx';
            const kind = field(output, 'Preview type', 'select', {lease: 'Lease', property: 'Property'});
            const sheet = field(output, 'Worksheet name (optional)');
            const range = field(output, 'Range with header row (optional)');
            range.placeholder = 'A1:F40';
            const criteria = element('div');
            const transaction = field(criteria, 'Matcher transaction', 'select', {Lease: 'Lease', Buy: 'Buy'});
            const minimumSf = field(criteria, 'Minimum Available SF');
            minimumSf.type = 'number';
            minimumSf.min = 1;
            minimumSf.value = 1;
            criteria.hidden = true;
            kind.onchange = () => { criteria.hidden = kind.value !== 'property'; };
            const results = element('div');
            const preview = button('Run preview', () => this.run(preview, status, async () => {
                results.replaceChildren();
                if (!file.files[0] || file.files[0].size > 1048576) {
                    status.textContent = 'Choose an XLSX file up to 1 MB.';
                    return;
                }
                const bytes = new Uint8Array(await file.files[0].arrayBuffer());
                let binary = '';
                for (let index = 0; index < bytes.length; index += 8192) {
                    binary += String.fromCharCode(...bytes.subarray(index, index + 8192));
                }
                const result = await post({connector: 'microsoft_excel', operation: 'preview', workbook: btoa(binary),
                    kind: kind.value, sheet: sheet.value.trim(), range: range.value.trim(),
                    transaction: transaction.value, minimumSf: minimumSf.value});
                status.textContent = result.sheet + ' · ' + result.rowCount + ' rows · ' + result.duplicateCount + ' duplicates. Preview only.';
                results.append(element('p', 'Mapped columns: ' + Object.values(result.mapping).filter(Boolean).join(', ')));
                const rows = element('ol');
                for (const row of result.rows) {
                    const values = Object.values(row.values).map(value => value == null || value === '' ? 'Missing' : value);
                    const issues = [...new Set(row.flags)];
                    if (row.duplicateOf !== null) issues.push('Duplicate of row ' + row.duplicateOf);
                    if (row.eligible !== undefined) issues.push(row.eligible ? 'Fits preview criteria' : 'Fails preview criteria');
                    rows.append(element('li', 'Row ' + row.row + ' · ' + values.join(' · ') + (issues.length ? ' — ' + issues.join('; ') : '')));
                }
                results.append(rows);
            }));
            output.append(criteria, preview, results);
        }

        draft(output, status, connector, action, title) {
            output.replaceChildren(element('h3', title, 'h5'));
            status.textContent = 'Enter proposal details for the Approval Queue.';
            const subject = field(output, 'Subject');
            subject.maxLength = 255;
            const body = field(output, 'Proposal details', 'textarea');
            body.maxLength = 6000;
            let reference, type, record;
            if (action === 'file-reference') {
                reference = field(output, 'Google Drive or Docs link');
                type = field(output, 'Record type', 'select', {
                    RealEstateProperty: 'Property', EliLease: 'Lease', Opportunity: 'Opportunity',
                });
                record = field(output, 'Record', 'select');
                const load = async () => {
                    const current = type.value;
                    record.replaceChildren();
                    status.textContent = 'Loading records…';
                    try {
                        const rows = await Espo.Ajax.getRequest('EliWorkspace/choices', {scope: current});
                        if (type.value !== current) return;
                        record.append(element('option', 'Choose a record'));
                        record.options[0].value = '';
                        for (const row of rows) {
                            const option = element('option', row.name);
                            option.value = row.id;
                            record.append(option);
                        }
                        status.textContent = rows.length ? 'Choose a record for this reference.' : 'No records are available.';
                    } catch {
                        status.textContent = 'Records could not be loaded.';
                    }
                };
                type.onchange = load;
                load();
            }
            const save = button('Queue draft', () => this.run(save, status, async () => {
                if (!subject.value.trim() || !body.value.trim() ||
                    (reference && (!reference.value.trim() || !record.value))) {
                    status.textContent = 'Fill in the subject and proposal details, and select any required reference.';
                    return;
                }
                const result = await post({connector, operation: 'draft', action, subject: subject.value, body: body.value,
                    reference: reference?.value, recordType: type?.value, recordId: record?.value});
                const link = element('a', 'Open in Approval Queue');
                link.href = '#EliWorkspace/draft/id=' + encodeURIComponent(result.id);
                output.replaceChildren(link);
                status.textContent = 'Draft queued for review.';
                link.focus();
            }));
            output.append(save, button('Cancel', () => {
                output.replaceChildren();
                status.textContent = 'Draft cancelled.';
            }));
        }
    };
});
