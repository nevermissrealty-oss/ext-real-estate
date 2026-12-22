define('eli-industrial-crm:views/connectors', ['view', 'eli-industrial-crm:views/loopnet-client'], (View, loopnet) => {
    const icons = {
        gmail: 'fas fa-envelope', googlesheets: 'fas fa-table', googlecalendar: 'far fa-calendar-alt',
        microsoft_excel: 'fas fa-file-excel', outlook: 'fas fa-envelope-open',
        googledrive: 'fas fa-folder-open', mailchimp: 'fas fa-bullhorn', docusign: 'fas fa-file-signature',
        quickbooks: 'fas fa-calculator', linkedin: 'fas fa-id-card',
    };
    const outlookCards = [
        {label: 'Outlook Mail', icon: icons.outlook, read: 'mail', draft: 'mail-draft',
            description: 'Read inquiries and alerts. Proposed replies stay in Approval Queue.'},
        {label: 'Outlook Calendar', icon: 'far fa-calendar-alt', read: 'calendar', draft: 'calendar-draft',
            description: 'Read showings and follow-ups. Proposed calendar changes stay in Approval Queue.'},
    ];

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(label, handler) {
        const control = element('button', label, 'btn ec-button');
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
            this.notice = this.el.querySelector('[data-role=notice]');
            this.status = this.el.querySelector('[data-role=notice-text]');
            this.cards = this.el.querySelector('[data-role=connectors]');
            this.refreshButton = this.el.querySelector('[data-action=refresh]');
            this.refreshButton.onclick = () => this.refresh();
            if (this.getUser().get('type') === 'admin') {
                this.showGoogleSignInStatus();
                this.showAiStatus();
            }
            const intake = this.el.querySelector('[data-role=intake-settings]');
            Espo.Ajax.getRequest('EliWorkspace/summary').then(({canManageIntake}) => {
                if (intake.isConnected && canManageIntake) intake.hidden = false;
            }).catch(() => {});
            this.showLoopNet();
            this.refresh();
        }

        async showLoopNet() {
            if (!await loopnet.access() || !this.cards.isConnected) return;
            const panel = element('section', null, 'ec-card ln-card');
            const status = element('p', 'Not connected.');
            status.setAttribute('role', 'status');
            const label = element('label', 'Chrome extension ID');
            const input = element('input', null, 'form-control');
            input.maxLength = 32;
            input.autocomplete = 'off';
            label.append(input);
            const key = loopnet.storageKey(this.getUser().id);
            input.value = localStorage.getItem(key) || '';
            const verify = async allow => {
                allowButton.disabled = true;
                try {
                    const result = await loopnet.call(input.value.trim(), {type: 'ping'});
                    if (result.status !== 'ready') throw new Error('The extension did not respond.');
                    if (allow) localStorage.setItem(key, input.value.trim());
                    status.textContent = result.weekly ? 'Connected · Weekly listing refresh enabled' : 'Connected';
                    unlink.hidden = false;
                    weekly.hidden = this.getUser().get('type') !== 'admin';
                    weekly.textContent = result.weekly ? 'Renew weekly refresh' : 'Enable weekly refresh';
                } catch (error) {
                    status.textContent = error.message;
                } finally {
                    allowButton.disabled = false;
                }
            };
            const allowButton = button('Allow LoopNet + broker sites', () => verify(true));
            const weekly = button('Enable weekly refresh', async () => {
                weekly.disabled = true;
                try {
                    const id = localStorage.getItem(key);
                    const {token} = await loopnet.post('refresh-pair', {});
                    const result = await loopnet.call(id, {type: 'configure', token});
                    if (!result.weekly) throw new Error('Chrome did not confirm the weekly schedule.');
                    status.textContent = 'Connected · Weekly listing refresh enabled';
                    weekly.textContent = 'Renew weekly refresh';
                } catch (error) {
                    status.textContent = error.message || 'Could not enable weekly refresh.';
                } finally {
                    weekly.disabled = false;
                }
            });
            const unlink = button('Disconnect', async () => {
                try {
                    if (this.getUser().get('type') === 'admin') await loopnet.post('refresh-unpair', {});
                    await loopnet.call(localStorage.getItem(key), {type: 'configure', token: null}).catch(() => {});
                    localStorage.removeItem(key);
                    status.textContent = 'Not connected.';
                    unlink.hidden = weekly.hidden = true;
                } catch {
                    status.textContent = 'Could not revoke weekly access. Try Disconnect again.';
                }
            });
            unlink.hidden = weekly.hidden = true;
            const open = element('a', 'Open enrichment queue', 'btn ec-button');
            open.href = '#EliConnectors/loopnet';
            const actions = element('div', null, 'ln-actions');
            actions.append(allowButton, weekly, unlink, open);
            panel.append(element('h2', 'LoopNet enrichment', 'h4'),
                element('p', 'Allow LoopNet + broker sites in this browser. Weekly listing refresh is optional and stages changes for review.'),
                label, actions, status);
            this.cards.before(panel);
            if (input.value) await verify(false);
        }

        async showGoogleSignInStatus() {
            const panel = element('section', null, 'ec-card');
            panel.setAttribute('aria-label', 'Google sign-in status');
            panel.append(element('h2', 'Google sign-in', 'h4'));
            this.cards.before(panel);
            try {
                const state = await Espo.Ajax.getRequest('EliGoogleSignIn/admin');
                panel.append(element('p', (state.configured ? 'Configured' : 'Not configured') +
                    ' · ' + (state.available ? 'Available' : 'Unavailable') +
                    ' · ' + state.allowlistCount + ' allowlisted accounts'));
                if (state.reason) panel.append(element('p', state.reason));
            } catch {
                panel.append(element('p', 'Google sign-in status is unavailable.'));
            }
        }

        async showAiStatus() {
            const panel = element('section', null, 'ec-card');
            panel.setAttribute('aria-label', 'Bussel Assist AI status');
            panel.append(element('h2', 'Bussel Assist AI status', 'h4'));
            this.cards.before(panel);
            try {
                const state = await Espo.Ajax.getRequest('EliWorkspace/assistant-ai-status');
                panel.append(element('p', (state.available ? 'Available' : 'Offline') + ' · ' +
                     (state.enabled ? 'Enabled by operator' : 'Disabled') + ' · ' + state.provider),
                    element('p', state.reason || (state.stub ? 'Synthetic transport' : 'Server transport configured')),
                     element('p', `Quick lookup: ${state.routes.lookup.model} · ${state.routes.lookup.timeout}s`),
                     element('p', `Review and inbox questions: ${state.routes.review.model} · ${state.routes.review.timeout}s`),
                     element('p', `Data tier: ${state.dataTier} · Review timeout: ${state.timeout}s · Retries: ${state.retries}`));
                if (state.production && state.enabled && state.dataTier === 'free') {
                    panel.append(element('p', 'Free tier is for synthetic data only. Use an approved paid tier or provider before using real customer data.', 'alert alert-warning'));
                }
                for (const period of ['daily', 'monthly']) {
                    const totals = state.usage[period];
                    panel.append(element('p', `${period === 'daily' ? 'Today' : 'This month'} · ${totals.requests}/${totals.requestCap} requests · ` +
                        `$${Number(totals.estimatedCost).toFixed(4)} / $${totals.spendCap} estimated · ${totals.inputTokens} input / ${totals.outputTokens} output tokens`));
                }
                panel.append(element('p', `Per-user daily request cap: ${state.usage.perUserDailyCap}`));
            } catch {
                panel.append(element('p', 'AI status is temporarily unavailable.'));
            }
        }

        async refresh(message) {
            this.refreshButton.disabled = true;
            this.cards.replaceChildren();
            this.showNotice('Checking connections…');
            try {
                const states = await Espo.Ajax.getRequest('EliConnectors');
                const messages = Object.values(states).map(state => state.message);
                const sharedMessage = messages.every(value => value === messages[0]) ? messages[0] : null;
                this.showNotice(message || sharedMessage);
                for (const [id, state] of Object.entries(states)) {
                    if (id !== 'outlook') {
                        this.cards.append(this.card(id, state, sharedMessage));
                        continue;
                    }
                    for (const {label, icon, description, read, draft} of outlookCards) {
                        this.cards.append(this.card(id, {...state, label, icon, description,
                            reads: {[read]: state.reads[read]}, drafts: {[draft]: state.drafts[draft]}}, sharedMessage));
                    }
                }
            } catch {
                this.showNotice('Connector status is temporarily unavailable. Try refreshing.');
            } finally {
                this.refreshButton.disabled = false;
            }
        }

        showNotice(message) {
            this.status.textContent = message || '';
            this.notice.hidden = !message;
        }

        card(id, state, sharedMessage) {
            const card = element('section', null, 'ec-card');
            const main = element('div', null, 'ec-card-main');
            const identity = element('div', null, 'ec-identity');
            const icon = element('span', null, 'ec-provider-icon ec-icon-' + id);
            const glyph = element('span', null, state.icon || icons[id]);
            icon.setAttribute('aria-hidden', 'true');
            icon.append(glyph);
            const name = element('div');
            name.append(element('h2', state.label), element('span',
                state.connected ? 'Connected' : 'Not connected', state.connected ? 'ec-pill ec-connected' : 'ec-pill'));
            identity.append(icon, name);
            const description = element('div', null, 'ec-description');
            description.append(element('p', state.description));
            if (id === 'outlook') {
                description.append(element('p', 'One Microsoft sign-in connects both.', 'ec-note'));
            }
            if ((state.message && !sharedMessage) || state.pending) {
                description.append(element('p', state.message || 'Authorization is pending. Refresh after completing it.', 'ec-note'));
            }
            const status = element('p', null, 'ec-card-status');
            status.setAttribute('role', 'status');
            const output = element('div', null, 'ec-detail');
            const actions = element('div', null, 'ec-actions');
            const connection = element('div', null, 'ec-controls');
            const operations = element('div', null, 'ec-controls');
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
                if (operation === 'connect') control.classList.add('ec-connect');
                if (operation === 'disconnect' && !state.connected && !state.pending) {
                    control.disabled = true;
                    control.title = 'There is no connection to disconnect.';
                    control.setAttribute('aria-label', title + ' ' + state.label + ' — no connection to disconnect');
                }
                connection.append(control);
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
                            .map(value => value == null || value === '' ? '—' : value).join(' · '))));
                        if (!filtered.length) rows.append(element('li', 'No matching results.'));
                    };
                    if (search) search.oninput = render;
                    output.append(rows);
                    render();
                }));
                operations.append(read);
            }
            if (id === 'microsoft_excel') {
                operations.append(button('Preview XLSX', () => this.preview(output, status)));
            }
            for (const [action, title] of Object.entries(state.drafts)) {
                operations.append(button(title, () => this.draft(output, status, id, action, title)));
            }
            actions.append(connection, operations);
            main.append(identity, description, actions);
            card.append(main, status, output);
            return card;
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
                    const values = Object.values(row.values).map(value => value == null || value === '' ? '—' : value);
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
