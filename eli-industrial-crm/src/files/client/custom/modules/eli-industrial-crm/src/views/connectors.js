define('eli-industrial-crm:views/connectors', ['view'], View => {
    const catalog = {gmail: 'Gmail', googlesheets: 'Google Sheets', googlecalendar: 'Google Calendar'};

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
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

        async refresh() {
            this.refreshButton.disabled = true;
            this.cards.replaceChildren();
            this.status.textContent = 'Checking connections…';
            try {
                const states = await Espo.Ajax.getRequest('EliConnectors');
                const messages = Object.values(states).map(state => state.message);
                const sharedMessage = messages.every(message => message === messages[0]) ? messages[0] : null;
                this.status.textContent = sharedMessage || '';
                for (const [id, label] of Object.entries(catalog)) {
                    this.cards.append(this.card(id, label, states[id], sharedMessage));
                }
            } catch {
                this.status.textContent = 'Connector status is temporarily unavailable. Try refreshing.';
            } finally {
                this.refreshButton.disabled = false;
            }
        }

        card(id, label, state, sharedMessage) {
            const column = element('section', null, 'col-xs-12 col-sm-4');
            const panel = element('div', null, 'panel panel-default');
            const body = element('div', null, 'panel-body');
            body.append(element('h2', label, 'h4'));
            body.append(element('p', state.connected ? 'Connected' : 'Not connected'));
            if ((state.message && !sharedMessage) || state.pending) {
                body.append(element('p', state.message || 'Authorization is pending. Refresh after completing it.', 'help-block'));
            }

            const buttons = element('div', null, 'btn-group');
            for (const [operation, title] of [['connect', 'Connect'], ['disconnect', 'Disconnect']]) {
                const button = element('button', title, 'btn btn-default');
                button.type = 'button';
                button.setAttribute('aria-label', title + ' ' + label);
                button.disabled = !state.message &&
                    (operation === 'connect' ? state.connected || state.pending : !state.connected && !state.pending);
                button.onclick = () => {
                    if (state.message) {
                        this.status.textContent = state.message;
                        return;
                    }
                    this.change(id, operation, button);
                };
                buttons.append(button);
            }
            body.append(buttons);
            panel.append(body);
            column.append(panel);
            return column;
        }

        async change(connector, operation, button) {
            if (this.changing) return;
            this.changing = true;
            button.disabled = true;
            try {
                const result = await Espo.Ajax.postRequest('EliConnectors', {connector, operation});
                if (result.authorizationUrl) {
                    window.location.assign(result.authorizationUrl);
                    return;
                }
                await this.refresh();
                this.status.textContent = result.message;
            } catch {
                this.status.textContent = 'The connector could not be updated. Try refreshing.';
            } finally {
                this.changing = false;
                button.disabled = false;
            }
        }
    };
});
