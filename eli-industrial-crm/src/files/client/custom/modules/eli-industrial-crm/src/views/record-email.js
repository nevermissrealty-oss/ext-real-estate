define('eli-industrial-crm:views/record-email', ['view'], View => {
    const route = 'EliRecordMail/';
    const options = {error: xhr => { xhr.errorIsHandled = true; }};
    const scopes = {Contact: 'Contact', Opportunity: 'Opportunity', RealEstateProperty: 'Property'};

    function node(tag, text, css) {
        const element = document.createElement(tag);
        if (text) element.textContent = text;
        if (css) element.className = css;
        return element;
    }

    function link(label, hash) {
        const a = node('a', label, 'btn ec-button');
        a.href = hash;
        return a;
    }

    function button(label, action) {
        const b = node('button', label, 'btn ec-button');
        b.type = 'button';
        b.onclick = action;
        return b;
    }

    function field(form, name, tag, type) {
        const label = node('label', name);
        const input = node(tag, null, 'form-control');
        if (type) input.type = type;
        label.append(input);
        form.append(label);
        return input;
    }

    function encode(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve({name: file.name, content: String(reader.result).split(',')[1]});
            reader.onerror = reject;
            reader.readAsDataURL(file);
        });
    }

    return class extends View {
        template = 'eli-industrial-crm:record-email';

        async afterRender() {
            this.content = this.el.querySelector('[data-role=email-content]');
            this.status = this.el.querySelector('[data-role=email-status]');
            try {
                await Espo.Ajax.getRequest(route + 'access', {}, options);
                if (!this.options.id) {
                    this.content.append(node('h1', 'Compose email'),
                        node('p', 'Open a record to compose an email with its timeline attached.'),
                        ...Object.entries(scopes).map(([scope, name]) => link(name + ' records', '#' + scope)),
                        link('Approval Queue', '#EliWorkspace/queue'), link('Pending intake', '#EliWorkspace/intake'));
                } else await this.load();
                this.status.textContent = '';
            } catch (error) {
                this.status.textContent = error.status === 403 ? 'Email composition is restricted to Eli.' :
                    'This record email view is unavailable.';
            }
        }

        async load() {
            this.page = await Espo.Ajax.getRequest(route + 'page', {scope: this.options.scope, id: this.options.id}, options);
            this.renderPage();
        }

        renderPage() {
            const page = this.page;
            const heading = node('header', null, 'ec-heading');
            const title = node('div');
            title.append(node('h1', 'Record email'), node('p', scopes[page.scope] + ' · ' + page.name),
                node('p', page.engine));
            heading.append(title, link('Back to record', '#' + page.scope + '/view/' + encodeURIComponent(page.id)));
            for (const provider of ['gmail', 'outlook']) {
                const sender = page.senders?.[provider];
                const label = provider === 'gmail' ? 'Gmail' : 'Outlook';
                heading.append(sender?.connected ? node('span', label + ' sender connected', 'btn ec-button disabled') :
                    button('Connect ' + label + ' sender', async () => {
                        await this.perform(async () => {
                            const result = await Espo.Ajax.postRequest(route + 'connect-sender', {provider}, options);
                            if (result.authorizationUrl) window.location.href = result.authorizationUrl;
                            else { this.status.textContent = result.message || 'Refresh to check sender status.'; await this.load(); }
                        });
                    }));
                if (sender?.message) heading.append(node('span', label + ': ' + sender.message));
            }
            this.composer = node('section', null, 'ec-card');
            const timeline = node('section', null, 'ec-card');
            timeline.append(node('h2', 'Email timeline', 'h4'),
                node('p', 'Drafts, simulated deliveries, and approved mail from the allowlisted intake tray.'),
                link('Approval Queue', '#EliWorkspace/queue'), link('Pending intake', '#EliWorkspace/intake'));
            const entries = [...page.timeline, ...page.received.map(row => ({...row, status: 'Received · approved intake'}))]
                .sort((a, b) => String(b.at || '').localeCompare(String(a.at || '')));
            if (!entries.length) timeline.append(node('p', 'No email activity for this record yet.'));
            const threads = new Map();
            for (const entry of entries) {
                let thread = timeline;
                if (entry.thread) {
                    if (!threads.has(entry.thread)) {
                        const group = node('details', null, 'eli-mail-thread');
                        group.open = true;
                        group.append(node('summary', 'Thread · ' + entry.subject));
                        timeline.append(group);
                        threads.set(entry.thread, group);
                    }
                    thread = threads.get(entry.thread);
                }
                const item = node('article', null, 'eli-mail-entry');
                item.append(node('h3', entry.subject, 'h5'), node('p', entry.status + ' · ' + entry.at + ' UTC'),
                    node('p', 'From: ' + (entry.from || 'Eli mailbox pending configuration')));
                if (entry.to) item.append(node('p', 'To: ' + entry.to + ' · ' + entry.mailbox));
                item.append(node('p', entry.body, 'eli-mail-body'));
                if (entry.id) {
                    item.append(link('Review draft', '#EliWorkspace/draft/id=' + encodeURIComponent(entry.id)));
                    for (const [index, name] of entry.attachments.entries()) {
                        item.append(button('Download ' + name, () => this.download(entry.id, index)));
                    }
                    if (entry.status.startsWith('Approved') || entry.status.startsWith('Simulated')) {
                        item.append(button('Continue thread', () => this.compose(entry)));
                    }
                    if (entry.canSend) item.append(button('Send now', async () => {
                        if (!window.confirm('Send this approved email now to ' + entry.to + '?')) return;
                        await this.perform(async () => {
                            await Espo.Ajax.postRequest(route + 'send', {id: entry.id, revision: entry.revision}, options);
                            await this.load();
                            this.status.textContent = 'Email sent and logged.';
                        });
                    }));
                    if (entry.canSimulate) item.append(button('Simulate delivery', async () => {
                        await this.perform(async () => {
                            await Espo.Ajax.postRequest(route + 'simulate', {id: entry.id, revision: entry.revision}, options);
                            await this.load();
                            this.status.textContent = 'Simulation logged. No email was sent.';
                        });
                    }));
                }
                if (entry.replyKey) item.append(button('Reply to intake email', () =>
                    this.compose({...entry, id: entry.replyKey, to: entry.from, mailbox: 'outlook'})));
                thread.append(item);
            }
            const grid = node('div', null, 'eli-mail-grid');
            grid.append(this.composer, timeline);
            this.content.replaceChildren(heading, grid);
            this.compose();
        }

        compose(reply = null) {
            const page = this.page;
            const form = node('form');
            form.append(node('h2', reply ? 'Continue email thread' : 'Compose email', 'h4'),
                node('p', 'From: ' + (page.from || 'Eli mailbox pending configuration')),
                node('p', 'Submit to Approval Queue. After approval, use Send now on the timeline. Nothing sends automatically.'));
            const provider = field(form, 'Mailbox', 'select');
            provider.add(new Option('Gmail', 'gmail'));
            provider.add(new Option('Outlook', 'outlook'));
            provider.value = reply?.mailbox || 'gmail';
            const to = field(form, 'To', 'input', 'email');
            to.required = true;
            to.value = reply?.to || page.recipient;
            to.readOnly = Boolean(reply);
            provider.disabled = Boolean(reply);
            if (reply) form.append(node('p', 'Reply in thread: ' + reply.subject));
            const template = field(form, 'Template', 'select');
            template.add(new Option('Blank email', ''));
            page.templates.forEach((item, index) => template.add(new Option(item.name, index)));
            const subject = field(form, 'Subject', 'input', 'text');
            subject.required = true;
            subject.maxLength = 255;
            if (reply) subject.value = reply.subject.startsWith('Re: ') ? reply.subject : 'Re: ' + reply.subject;
            const body = field(form, 'Message', 'textarea');
            body.required = true;
            body.maxLength = 8000;
            body.rows = 8;
            template.onchange = () => {
                const choice = page.templates[template.value];
                if (!choice) return;
                if (!subject.value) subject.value = choice.subject;
                if (!body.value) body.value = choice.body;
            };
            const attachments = field(form, 'Attachments (two PDF or text files, 512 KiB each)', 'input', 'file');
            attachments.accept = '.pdf,.txt';
            attachments.multiple = true;
            const submit = node('button', 'Submit for approval', 'btn btn-primary');
            submit.type = 'submit';
            form.append(submit, button('Clear composer', () => this.compose()));
            const key = crypto.randomUUID();
            form.onsubmit = event => {
                event.preventDefault();
                void this.perform(async () => {
                    submit.disabled = true;
                    try {
                        const files = [...attachments.files];
                        if (files.length > 2 || files.some(file => file.size > 524288)) {
                            this.status.textContent = 'Choose up to two files, 512 KiB each.';
                            return;
                        }
                        const draft = await Espo.Ajax.postRequest(route + 'stage', {
                            scope: page.scope, id: page.id, provider: provider.value, recipient: to.value,
                            subject: subject.value, body: body.value, replyTo: reply?.id || '',
                            attachments: await Promise.all(files.map(encode)), requestKey: key,
                        }, options);
                        this.status.replaceChildren('Draft submitted. ', link('Open Approval Queue draft',
                            '#EliWorkspace/draft/id=' + encodeURIComponent(draft.id)));
                        await this.load();
                    } finally {
                        submit.disabled = false;
                    }
                });
            };
            this.composer.replaceChildren(form);
            if (reply) subject.focus();
        }

        async download(id, index) {
            await this.perform(async () => {
                const file = await Espo.Ajax.getRequest(route + 'attachment', {id, index}, options);
                const bytes = Uint8Array.from(atob(file.content), char => char.charCodeAt(0));
                const url = URL.createObjectURL(new Blob([bytes], {type: 'application/octet-stream'}));
                const save = node('a');
                save.href = url;
                save.download = file.name;
                save.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            });
        }

        async perform(callback) {
            if (this.busy) return;
            this.busy = true;
            try {
                await callback();
            } catch (error) {
                this.status.textContent = error.getResponseHeader?.('X-Status-Reason') || 'Could not complete the email action. Try again.';
            } finally {
                this.busy = false;
            }
        }
    };
});
