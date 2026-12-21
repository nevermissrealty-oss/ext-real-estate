define('eli-industrial-crm:views/intake-settings', ['view'], View => {
    const endpoint = 'EliWorkspace/';
    const requestOptions = {timeout: 18000, error: xhr => { xhr.errorIsHandled = true; }};

    function node(tag, text, className) {
        const el = document.createElement(tag);
        if (text != null) el.textContent = text;
        if (className) el.className = className;
        return el;
    }

    function input(label) {
        const wrapper = node('label', label, 'form-group');
        const control = node('input', null, 'form-control');
        control.type = 'email';
        control.required = true;
        control.maxLength = 254;
        wrapper.append(control);
        return {wrapper, control};
    }

    function button(text, type = 'button') {
        const control = node('button', text, 'btn ec-button');
        control.type = type;
        return control;
    }

    function post(operation, data) {
        return Espo.Ajax.postRequest(endpoint + operation, data, requestOptions);
    }

    function message(error) {
        if (error?.status === 403) return 'Email intake settings are available only to Joseph and Eli.';
        if ([400, 409].includes(error?.status)) return error.getResponseHeader?.('X-Status-Reason') || 'Check the sender address.';
        return 'Email intake settings could not complete the request. Try again.';
    }

    return class extends View {
        template = 'eli-industrial-crm:intake-settings';

        async afterRender() {
            const content = this.el.querySelector('[data-role=intake-settings-content]');
            const notice = this.el.querySelector('[data-role=intake-settings-status]');
            this.sampleForwarders = new Set();
            try {
                const settings = await Espo.Ajax.getRequest(endpoint + 'intake-settings', {}, requestOptions);
                if (!content.isConnected) return;
                this.el.querySelector('[data-role=approval-tray]').hidden = false;
                const senderSection = node('section', null, 'ec-card');
                const auditSection = node('section', null, 'ec-card');
                content.append(senderSection, this.preview(), auditSection);
                this.renderSettings(senderSection, auditSection, notice, settings);
                content.hidden = false;
                notice.textContent = '';
            } catch (error) {
                if (notice.isConnected) notice.textContent = message(error);
            }
        }

        renderSettings(section, audit, notice, settings) {
            const form = node('form');
            const address = input('Exact original sender address');
            const add = button('Add sender', 'submit');
            form.append(address.wrapper, add);
            const list = node('ul');
            const mutate = async (action, value) => {
                if (action === 'add' && this.sampleForwarders.has(value.trim().toLowerCase())) {
                    notice.textContent = 'That address forwarded a sample. Add the independently verified original sender instead.';
                    return;
                }
                const controls = [...section.querySelectorAll('button, input')];
                controls.forEach(control => { control.disabled = true; });
                notice.textContent = '';
                try {
                    const updated = await post('intake-allowlist', {action, address: value});
                    if (!section.isConnected) return;
                    this.renderSettings(section, audit, notice, updated);
                    notice.textContent = action === 'add' ? 'Sender is on the allowlist.' : 'Sender is off the allowlist.';
                } catch (error) {
                    notice.textContent = message(error);
                } finally {
                    controls.forEach(control => { control.disabled = false; });
                }
            };
            form.onsubmit = event => {
                event.preventDefault();
                void mutate('add', address.control.value);
            };
            for (const row of settings.senders) {
                const item = node('li');
                const rate = row.approvalRate === null ? 'No tray decisions' :
                    `${new Intl.NumberFormat(undefined, {style: 'percent', maximumFractionDigits: 1}).format(row.approvalRate)} approved (${row.approved}/${row.approved + row.rejected})`;
                const remove = button('Remove');
                remove.setAttribute('aria-label', 'Remove ' + row.address);
                remove.onclick = () => {
                    if (window.confirm(`Remove ${row.address} from email intake?`)) void mutate('remove', row.address);
                };
                item.append(node('strong', row.address), document.createTextNode(' — ' + rate + ' '), remove);
                list.append(item);
            }
            section.replaceChildren(node('h2', 'Allowlisted senders'), node('p', 'An empty allowlist reads no mail in scheduled intake. Changes do not enable polling.'),
                settings.senders.length ? list : node('p', 'No senders are allowlisted.'), form);
            audit.replaceChildren(node('h2', 'Change history'));
            if (!settings.audit.length) audit.append(node('p', 'No changes recorded.'));
            const entries = node('ul');
            for (const row of settings.audit) {
                entries.append(node('li', `${row.action}${row.address ? ': ' + row.address : ''} — ${row.by} · ${row.at}`));
            }
            if (entries.childElementCount) audit.append(node('p', 'Most recent changes (up to 100).'), entries);
        }

        preview() {
            const section = node('section', null, 'ec-card');
            const form = node('form');
            const mailbox = node('select', null, 'form-control');
            mailbox.append(new Option('My Outlook Inbox', 'outlook'), new Option('My Gmail Inbox', 'gmail'));
            const label = node('label', 'Mailbox', 'form-group');
            label.append(mailbox);
            const address = input('Sender as delivered to my Inbox');
            const test = button('Test-parse latest email', 'submit');
            const output = node('div');
            output.setAttribute('aria-live', 'polite');
            form.append(label, address.wrapper, test);
            form.onsubmit = async event => {
                event.preventDefault();
                if (test.disabled) return;
                test.disabled = true;
                output.replaceChildren(node('p', 'Checking your selected Inbox…'));
                try {
                    const data = await post('intake-test-parse', {mailbox: mailbox.value, address: address.control.value});
                    output.replaceChildren(node('p', data.message));
                    if (!data.sample) return;
                    const sample = data.sample;
                    output.append(node('p', `${sample.receivedAt} · ${sample.sender} · ${sample.subject || '(no subject)'}`));
                    if (data.forwarded) {
                        this.sampleForwarders.add(sample.sender);
                        output.append(node('p', data.originalSender ?
                            `Forwarded sample. Original From shown in the message: ${data.originalSender}. Verify it independently before adding it.` :
                            'Forwarded sample. The original sender could not be identified from the forwarded header.'));
                        output.append(node('p', 'Do not add the forwarding address for scheduled intake.'));
                    }
                    for (const item of data.items) {
                        output.append(node('h3', `Confidence: ${item.confidence}`));
                        const fields = node('dl');
                        for (const [key, value] of Object.entries(item.fields)) {
                            fields.append(node('dt', key), node('dd', value ?? 'Unverified'));
                        }
                        output.append(fields);
                    }
                } catch (error) {
                    output.replaceChildren(node('p', message(error)));
                } finally {
                    test.disabled = false;
                }
            };
            section.append(node('h2', 'Test-parse a sample'),
                node('p', 'Read the newest matching email from your own connected, verified read-only Inbox. This local preview shows clearly labeled fields without calling a paid model, saving records, adding senders, or changing mailbox state.'),
                form, output);
            return section;
        }
    };
});
