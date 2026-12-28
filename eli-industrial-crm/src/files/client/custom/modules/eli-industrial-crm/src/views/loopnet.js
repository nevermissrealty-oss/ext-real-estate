define('eli-industrial-crm:views/loopnet', ['view', 'eli-industrial-crm:views/loopnet-client'], (View, client) => {
    function node(tag, text, className) {
        const element = document.createElement(tag);
        if (text !== undefined) element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function action(text, handler, primary = false) {
        const button = node('button', text, 'btn ' + (primary ? 'btn-primary ln-primary' : 'ec-button'));
        button.type = 'button';
        button.onclick = handler;
        return button;
    }

    const statuses = {ambiguous: 'Multiple exact sources; review manually.', stale: 'Off-market date missing or too old.',
        'no-match': 'No exact source found in the checked pages.', blocked: 'A provider blocked the lookup. Batch paused.',
        error: 'The browser could not complete this lookup. Batch paused.'};
    const address = item => [item.address.street, item.address.town, item.address.state, item.address.zip].filter(Boolean).join(', ');
    const value = field => typeof field === 'number' ? field.toLocaleString() : field || 'Blank';

    return class extends View {
        template = 'eli-industrial-crm:loopnet';

        async afterRender() {
            this.notice = this.el.querySelector('[data-role=loopnet-status]');
            this.content = this.el.querySelector('[data-role=loopnet-content]');
            this.storageKey = client.storageKey(this.getUser().id);
            this.queueKey = this.storageKey + ':queue';
            this.queue = [];
            try {
                const saved = JSON.parse(sessionStorage.getItem(this.queueKey));
                if (Array.isArray(saved)) this.queue = saved.filter(id => typeof id === 'string');
            } catch { /* Fresh queue. */ }
            this.selected = new Set(this.options.propertyId ? [this.options.propertyId] : []);
            this.once('remove', () => this.cancel());
            await this.refresh();
        }

        async refresh() {
            try {
                const [data, refresh] = await Promise.all([client.get('list'), client.get('refresh-list')]);
                if (!this.content.isConnected) return;
                this.rows = data.eligible;
                this.limit = data.limit;
                this.pending = data.pending;
                this.refreshPending = refresh.pending;
                this.draw();
                if (this.options.openRefresh) this.content.querySelector('[data-role=refresh-queue]')?.scrollIntoView({block: 'nearest'});
            } catch (error) {
                this.notice.textContent = error?.status === 403 ? 'Ask your CRM administrator to enable Property Enrichment for you.' :
                    'Could not load Property Enrichment.';
            }
        }

        draw() {
            const queue = node('section', undefined, 'ec-card ln-card');
            queue.append(node('h2', 'Eligible properties', 'h4'));
            const toolbar = node('div', undefined, 'ln-actions');
            const selection = node('span');
            const checkboxes = new Map();
            const set = on => {
                this.selected.clear();
                for (const [id, checkbox] of checkboxes) {
                    checkbox.checked = on;
                    if (on) this.selected.add(id);
                }
                update();
            };
            const all = action('Select all', () => set(true));
            const none = action('Select none', () => set(false));
            const start = action('Fill missing info', () => {
                const ids = this.rows.filter(row => this.selected.has(row.id)).map(row => row.id);
                if (ids.length > this.limit) {
                    this.notice.textContent = `Select at most ${this.limit} properties per run.`;
                    return;
                }
                this.queue = ids;
                this.store();
                this.run();
            }, true);
            const resume = action('Resume', () => this.run(), true);
            const cancel = action('Cancel', () => this.cancel());
            const update = () => {
                selection.textContent = `${this.selected.size} selected · ${this.queue.length} queued`;
                start.disabled = this.running || !this.selected.size || this.queue.length > 0;
                resume.hidden = !this.queue.length || !!this.running;
                cancel.hidden = !this.running;
                all.disabled = none.disabled = !!this.running || !this.rows.length;
                for (const input of checkboxes.values()) input.disabled = !!this.running;
            };
            toolbar.append(all, none, start, resume, cancel, selection);
            if (this.queue.length && !this.running) {
                toolbar.append(action('Clear queue', () => {
                    this.queue = [];
                    this.store();
                    this.draw();
                }));
            }
            const eligible = new Set(this.rows.map(row => row.id));
            this.selected = new Set([...this.selected].filter(id => eligible.has(id)));
            const list = node('div', undefined, 'ln-list');
            for (const row of this.rows) {
                const label = node('label', undefined, 'ln-property');
                const checkbox = node('input');
                checkbox.type = 'checkbox';
                checkbox.checked = this.selected.has(row.id);
                checkbox.onchange = () => {
                    if (checkbox.checked) this.selected.add(row.id);
                    else this.selected.delete(row.id);
                    update();
                };
                checkboxes.set(row.id, checkbox);
                const details = node('span');
                details.append(node('strong', address(row)), node('small', `Missing: ${row.missing.join(', ')}`));
                label.append(checkbox, details);
                list.append(label);
            }
            if (!this.rows.length) list.append(node('p', 'No eligible properties with a complete address.'));
            queue.append(toolbar, list);
            const reviews = node('section', undefined, 'ec-card ln-card');
            reviews.append(node('h2', 'Pending review', 'h4'));
            if (!this.pending.length) reviews.append(node('p', 'No staged proposals.'));
            for (const row of this.pending) {
                const line = node('div', undefined, 'ln-property');
                line.append(node('span', address(row)), action('Review', () => this.review(row.proposal)));
                reviews.append(line);
            }
            const listing = node('section', undefined, 'ec-card ln-card');
            listing.dataset.role = 'refresh-queue';
            listing.append(node('h2', 'Listing refresh review', 'h4'));
            if (!this.refreshPending.length) listing.append(node('p', 'No changes awaiting review.'));
            for (const row of this.refreshPending) {
                const line = node('div', undefined, 'ln-property');
                line.append(node('span', row.name), action('Review change', () => this.reviewRefresh(row.id)));
                listing.append(line);
            }
            this.content.replaceChildren(...(this.options.openRefresh ? [listing, queue, reviews] : [queue, reviews, listing]));
            if (this.getUser().get('type') === 'admin') {
                this.content.append(action('Lookup debug report', async () => {
                    try {
                        const {rows} = await client.get('lookup-report');
                        const report = node('section', undefined, 'ec-card ln-card');
                        report.append(action('Back to queue', () => this.draw()), node('h2', 'Lookup debug report', 'h4'));
                        for (const row of rows) {
                            const details = node('details');
                            details.append(node('summary', `${row.at} UTC · Property ${row.propertyId}`));
                            for (const [key, outcome] of Object.entries(row.outcomes)) {
                                details.append(node('p', typeof outcome === 'string' ? `${key} · ${outcome}` :
                                    `${outcome.status} · ${outcome.url || 'No URL'} · ${outcome.reason}`));
                            }
                            if (!Object.keys(row.outcomes).length) details.append(node('p', 'Reserved. No report returned.'));
                            report.append(details);
                        }
                        this.content.replaceChildren(report);
                    } catch {
                        this.notice.textContent = 'Could not load the lookup debug report.';
                    }
                }));
            }
            update();
        }

        store() {
            try { sessionStorage.setItem(this.queueKey, JSON.stringify(this.queue)); } catch { /* Keep the queue in this page. */ }
        }

        cancel() {
            if (!this.running) return;
            this.stopped = true;
            if (this.lookup) client.call(this.extensionId, {type: 'cancel', job: this.lookup}).catch(() => {});
            this.notice.textContent = 'Pausing after the current operation. Unfinished properties stay queued.';
        }

        async run() {
            if (this.running || !this.queue.length) return;
            this.running = true;
            this.stopped = false;
            this.draw();
            const size = this.queue.length;
            const resultNotes = [];
            try {
                const config = await client.get('access');
                if (!client.paired(this.getUser().id, config)) {
                    throw new Error('Open Connectors and click Allow, then resume this queue.');
                }
                this.extensionId = await client.verify(config.extensionId);
                if (this.stopped || !this.content.isConnected) return;
                const {jobs} = await client.post('lookup-start', {ids: this.queue});
                for (let index = 0; index < size && !this.stopped; index++) {
                    const id = this.queue[0];
                    const item = this.rows.find(row => row.id === id);
                    if (item) {
                        this.notice.textContent = `Looking up ${index + 1} of ${size}: ${address(item)}`;
                        this.lookup = crypto.randomUUID();
                        let reply;
                        try {
                            reply = await client.call(this.extensionId, {type: 'lookup', job: this.lookup, address: item.address});
                            while (reply.status === 'pending') {
                                await new Promise(resolve => setTimeout(resolve, 1500));
                                reply = await client.call(this.extensionId, {type: 'result', job: this.lookup});
                            }
                        } catch (error) {
                            reply = {status: 'error', outcomes: [{status: 'skipped', reason: error.message}]};
                        }
                        this.lookup = null;
                        await client.post('lookup-log', {job: jobs[id], outcomes: reply.outcomes ||
                            [{status: 'skipped', reason: 'Extension returned no lookup report.'}]});
                        if (this.stopped) break;
                        if (reply.status === 'blocked' || reply.status === 'error') {
                            resultNotes.push(statuses[reply.status]);
                            break;
                        }
                        if (reply.status === 'match') {
                            if (Object.keys(reply.candidate.specs).length || reply.candidate.photos.length || reply.candidate.notes.length) {
                                try {
                                    await client.post('stage', {id, candidate: reply.candidate});
                                    resultNotes.push(`${address(item)} staged for review.`);
                                } catch (error) {
                                    const reason = error?.getResponseHeader?.('X-Status-Reason') || 'CRM declined to stage the source.';
                                    await client.post('lookup-log', {job: jobs[id], outcomes: [...reply.outcomes,
                                        {url: reply.candidate.source, status: 'rejected', reason}]});
                                    resultNotes.push(`${address(item)}: ${reason}`);
                                }
                            } else {
                                resultNotes.push(`${address(item)}: Exact source found, with no proposed facts.`);
                            }
                        } else {
                            resultNotes.push(`${address(item)}: ${statuses[reply.status] || 'No proposal.'}`);
                        }
                    }
                    this.queue.shift();
                    this.selected.delete(id);
                    this.store();
                }
            } catch (error) {
                resultNotes.push(error?.getResponseHeader?.('X-Status-Reason') || error?.message || 'Lookup stopped. Resume to try again.');
            } finally {
                this.lookup = null;
                this.running = false;
                if (this.content.isConnected) {
                    this.notice.textContent = [this.stopped ? 'Paused.' : '', ...resultNotes, `${this.queue.length} remaining.`].filter(Boolean).join(' ');
                    await this.refresh();
                }
            }
        }

        async review(id) {
            try {
                const proposal = await client.get('review', {id});
                const historical = proposal.kind === 'off-market';
                const section = node('section', undefined, 'ec-card ln-card');
                section.append(node('h2', address(proposal), 'h4'),
                    node('p', historical ? '* Off-market property record — verify before use.' : 'Active listing'),
                    node('p', `Source updated: ${proposal.date || 'not stated'} · Retrieved: ${proposal.retrieved || 'not recorded'} UTC`));
                const source = node('a', 'Open public source');
                source.href = proposal.source;
                source.target = '_blank';
                source.rel = 'noopener noreferrer';
                section.append(source);
                const comparison = node('div', undefined, 'ln-comparison');
                const current = node('section', undefined, 'ln-column');
                const proposed = node('section', undefined, 'ln-column');
                current.append(node('h3', 'Current CRM record', 'h5'));
                proposed.append(node('h3', 'Source proposal', 'h5'));
                const selected = new Set();
                const checkbox = (key, text, enabled) => {
                    const label = node('label');
                    const input = node('input');
                    input.type = 'checkbox';
                    input.disabled = !enabled || proposal.status !== 'Pending';
                    input.onchange = () => input.checked ? selected.add(key) : selected.delete(key);
                    label.append(input, ' ', text);
                    return label;
                };
                for (const field of proposal.fields) {
                    current.append(node('p', `${field.label}: ${value(field.current)}`));
                    const unit = field.key === 'eliAskingRent' ? ' USD/SF/year' : '';
                    proposed.append(node('p'));
                    proposed.lastChild.append(checkbox(field.key,
                        `${field.label}${historical ? '*' : ''}: ${value(field.proposed)}${unit}${field.warning ? ' · ' + field.warning : ''}`,
                        field.willFill));
                }
                for (const note of proposal.notes || []) proposed.append(node('p', note));
                if (proposal.photos.length) {
                    current.append(node('p', `Photos: ${proposal.existingPhotos}`));
                    proposed.append(checkbox('images', `Photos${historical ? '*' : ''}: ${proposal.photos.length}`, proposal.willAddPhotos));
                }
                const photos = node('div', undefined, 'ln-photos');
                for (const photo of proposal.photos) {
                    if (!photo.data) continue;
                    const image = node('img');
                    image.src = `data:${photo.mime};base64,${photo.data}`;
                    image.alt = 'Staged property photo';
                    photos.append(image);
                }
                proposed.append(photos);
                comparison.append(current, proposed);
                section.append(comparison);
                const actions = node('div', undefined, 'ln-actions');
                const decide = async operation => {
                    if (operation === 'approve' && !selected.size) {
                        this.notice.textContent = 'Check the fields to approve.';
                        return;
                    }
                    for (const button of actions.children) button.disabled = true;
                    try {
                        const result = await client.post(operation, {id, fields: [...selected]});
                        this.notice.textContent = `${result.status}. ${result.applied.length ? `Filled: ${result.applied.join(', ')}.` : 'No property fields changed.'}`;
                        await this.refresh();
                    } catch (error) {
                        this.notice.textContent = error?.getResponseHeader?.('X-Status-Reason') || 'Could not save this decision.';
                        for (const button of actions.children) button.disabled = false;
                    }
                };
                actions.append(action('Back to queue', () => this.draw()));
                if (proposal.status === 'Pending') {
                    actions.append(action('Reject', () => decide('reject')), action('Approve checked fields', () => decide('approve'), true));
                }
                section.append(actions);
                this.content.replaceChildren(section);
            } catch {
                this.notice.textContent = 'Could not open this proposal.';
            }
        }

        async reviewRefresh(id) {
            try {
                const review = await client.get('refresh-review', {id});
                const card = node('section', undefined, 'ec-card ln-card');
                const historical = review.market !== 'active';
                card.append(node('h2', address(review), 'h4'),
                    node('p', `${historical ? '* ' : ''}Source status: ${review.market} · Checked ${review.checkedAt} UTC`));
                if (historical) card.append(node('p', '* Verify the off-market status before applying.'));
                const source = node('a', 'Open watched source');
                source.href = review.source;
                source.target = '_blank';
                source.rel = 'noopener noreferrer';
                card.append(source);
                const comparison = node('div', undefined, 'ln-comparison');
                const current = node('section', undefined, 'ln-column');
                const proposed = node('section', undefined, 'ln-column');
                current.append(node('h3', 'Current CRM', 'h5'));
                proposed.append(node('h3', 'Proposed update', 'h5'));
                for (const field of review.fields) {
                    current.append(node('p', `${field.label}: ${value(field.old)}`));
                    proposed.append(node('p', `${field.label}${historical ? '*' : ''}: ${value(field.new)}`));
                }
                comparison.append(current, proposed);
                card.append(comparison);
                const actions = node('div', undefined, 'ln-actions');
                actions.append(action('Back to queue', () => this.draw()));
                card.append(actions);
                this.content.replaceChildren(card);
            } catch {
                this.notice.textContent = 'Could not open this listing refresh.';
            }
        }
    };
});
