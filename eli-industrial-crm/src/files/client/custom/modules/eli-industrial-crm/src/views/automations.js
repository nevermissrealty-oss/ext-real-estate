define('eli-industrial-crm:views/automations', ['view'], View => {
    const endpoint = 'EliAutomations/';
    const options = {error: xhr => { xhr.errorIsHandled = true; }};

    function node(tag, text, css) {
        const element = document.createElement(tag);
        if (text) element.textContent = text;
        if (css) element.className = css;
        return element;
    }

    function control(text, action, css = 'btn ec-button') {
        const button = node('button', text, css);
        button.type = 'button';
        button.onclick = action;
        return button;
    }

    function link(text, hash) {
        const anchor = node('a', text, 'btn ec-button');
        anchor.href = hash;
        return anchor;
    }

    return class extends View {
        template = 'eli-industrial-crm:automations';

        async afterRender() {
            this.content = this.el.querySelector('[data-role=automation-content]');
            this.status = this.el.querySelector('[data-role=automation-status]');
            try {
                if (this.options.audit) {
                    await this.loadAudit();
                } else {
                    this.renderPage(await Espo.Ajax.getRequest(endpoint + 'page', {}, options));
                }
                this.status.textContent = '';
            } catch (error) {
                this.content.replaceChildren();
                this.status.textContent = error.status === 403 ? '403 · Automations is restricted to Joseph.' :
                    'Automations is unavailable. Check that the audit ledger has been installed.';
            }
        }

        renderPage(page) {
            const header = node('header', null, 'ec-heading');
            const title = node('div');
            title.append(node('h1', 'Automations'),
                node('p', 'Engine: stubbed / not connected', 'automation-engine'),
                node('p', 'Toggles record planning preferences. Workflows cannot run, create records, or send messages.'));
            header.append(title, link('View audit log', '#EliConnectors/automations/audit=1'));
            const safety = node('section', null, 'ec-card automation-safety');
            safety.append(node('h2', 'Kill switch', 'h4'),
                node('p', page.killSwitch ? 'Active. All workflows are off. Enabling is blocked.' :
                    'Turn all workflows off and block re-enabling. This setting persists.'));
            if (!page.killSwitch) {
                safety.append(control('Activate kill switch', () => this.change('kill', {})));
            }
            const list = node('div', null, 'automation-list');
            for (const workflow of page.workflows) {
                const row = node('section', null, 'ec-card automation-row');
                row.dataset.workflow = workflow.key;
                const text = node('div');
                text.append(node('h2', workflow.name, 'h4'),
                    node('p', workflow.enabled ? 'On for planning' : 'Off', 'automation-state'),
                    node('p', 'Last run: Never'));
                const toggle = control(workflow.enabled ? 'Turn off' : 'Turn on',
                    () => workflow.enabled ? this.change('toggle', {key: workflow.key, enabled: false}) :
                        this.confirmPlan(row, workflow));
                toggle.disabled = page.killSwitch;
                row.append(text, toggle);
                list.append(row);
            }
            this.content.replaceChildren(header, safety, list);
        }

        confirmPlan(row, workflow) {
            this.content.querySelector('.automation-confirm')?.remove();
            const review = node('section', null, 'automation-confirm');
            const heading = node('h3', 'Confirm planning toggle', 'h4');
            heading.tabIndex = -1;
            const plan = node('dl');
            for (const [label, key] of [['Trigger', 'trigger'], ['Frequency', 'frequency'], ['Reads', 'reads'],
                ['Creates', 'creates'], ['Lands in', 'lands']]) {
                plan.append(node('dt', label), node('dd', workflow[key]));
            }
            review.append(heading, plan, node('p', 'The engine is disconnected. Confirmation only saves the toggle.'),
                control('Confirm on', () => this.change('toggle', {key: workflow.key, enabled: true,
                    confirmation: workflow.confirmation}), 'btn btn-primary'),
                control('Cancel', () => { review.remove(); row.querySelector('button')?.focus(); }));
            row.append(review);
            heading.focus();
        }

        async change(operation, payload) {
            if (this.busy) return;
            this.busy = true;
            for (const button of this.content.querySelectorAll('button')) button.disabled = true;
            this.status.textContent = 'Saving…';
            try {
                const page = await Espo.Ajax.postRequest(endpoint + operation, payload, options);
                this.renderPage(page);
                this.status.textContent = page.message;
            } catch (error) {
                const reason = error.responseJSON?.message || error.getResponseHeader?.('X-Status-Reason');
                try {
                    this.renderPage(await Espo.Ajax.getRequest(endpoint + 'page', {}, options));
                } catch {
                    this.content.replaceChildren();
                }
                this.status.textContent = reason || 'Could not save the change.';
            } finally {
                this.busy = false;
            }
        }

        async loadAudit(before = null, list = null) {
            const data = await Espo.Ajax.getRequest(endpoint + 'audit', before ? {before} : {}, options);
            if (!list) {
                const header = node('header', null, 'ec-heading');
                header.append(node('h1', 'Automation audit'), link('Back to Automations', '#EliConnectors/automations'));
                list = node('div', null, 'automation-list');
                this.content.replaceChildren(header, list);
            }
            if (!data.events.length) list.append(node('p', 'No events recorded.'));
            for (const event of data.events) {
                const item = node('article', null, 'ec-card');
                const label = {on: 'On for planning', off: 'Off', kill: 'Kill switch activated', refused: 'Refused'}[event.event];
                item.append(node('h2', label, 'h4'), node('p', event.reason),
                    node('small', ['#' + event.sequence, event.recordedAt + ' UTC', event.workflowKey,
                        'Actor ' + event.actorId].filter(Boolean).join(' · ')));
                list.append(item);
            }
            if (data.before) {
                const more = control('Load older events', async () => {
                    more.disabled = true;
                    try {
                        await this.loadAudit(data.before, list);
                        more.remove();
                    } catch {
                        this.status.textContent = 'Could not load older events.';
                        more.disabled = false;
                    }
                });
                list.append(more);
            }
        }
    };
});
