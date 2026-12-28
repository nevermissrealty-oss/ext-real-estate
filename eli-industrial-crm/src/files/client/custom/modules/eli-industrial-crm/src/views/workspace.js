define('eli-industrial-crm:views/workspace', ['view', 'moment', 'eli-industrial-crm:views/duplicate-warning'],
    (View, moment, confirmDuplicates) => {
    const base = 'client/custom/modules/eli-industrial-crm/res/';

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text != null) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    return class extends View {
        template = 'eli-industrial-crm:workspace';

        data() {
            return {assistant: !!this.options.assistant, assistantTitle: this.options.actionPage ? 'Let AI Do It' : 'Bussel Assist'};
        }

        afterRender() {
            for (const [rel, file] of [['stylesheet', 'workspace.css'], ['manifest', 'manifest.webmanifest'], ['apple-touch-icon', 'eli-180.png']]) {
                const url = new URL(base + file, document.baseURI).href;
                if (!Array.from(document.querySelectorAll('link')).some(link => link.href === url)) {
                    const link = element('link');
                    link.rel = rel;
                    link.href = url;
                    document.head.append(link);
                }
            }
            this.panel = this.el.querySelector('.eli-panel');
            this.status = this.el.querySelector('.eli-status');
            for (const button of this.el.querySelectorAll('[data-panel]')) {
                button.onclick = () => {
                    const routes = {overview: '#EliWorkspace', inquiry: '#EliWorkspace/inquiry',
                        matcher: '#EliWorkspace/match', showing: '#EliWorkspace/showing',
                        queue: '#EliWorkspace/queue', reports: '#EliReports', askAi: '#EliAssistant'};
                    const panel = button.dataset.panel;
                    const keepContext = ['matcher', 'showing'].includes(panel) && this.options.panel === panel && this.options.recordId;
                    const route = keepContext ? window.location.hash : routes[panel];
                    if (route && window.location.hash !== route) {
                        this.getRouter().navigate(route, {trigger: true});
                        return;
                    }
                    if (!keepContext) this.options.recordId = null;
                    this.openPanel(panel);
                };
            }
            this.get('summary').then(summary => {
                if (summary.canViewOperations) this.el?.classList.add('eli-operations-allowed');
                if (summary.approver || this.getUser().isAdmin()) this.el?.classList.add('eli-lease-follow-up-allowed');
            }).catch(() => {});
            this.openPanel(this.options.panel || (this.options.assistant ? 'askAi' : 'overview'));
        }

        async openPanel(name) {
            this.panel.replaceChildren();
            this.notice('Loading…');
            for (const button of this.el.querySelectorAll('[data-panel]')) {
                button.setAttribute('aria-pressed', String(button.dataset.panel === name));
            }
            const generation = (this.generation || 0) + 1;
            this.generation = generation;
            const surface = element('div', null, 'eli-panel');
            surface.dataset.workspacePanel = name;
            const skeleton = element('div', null, 'eli-loading');
            skeleton.setAttribute('aria-hidden', 'true');
            this.panel.append(skeleton, surface);
            this.panel.setAttribute('aria-busy', 'true');
            try {
                await this[name](surface);
                if (this.generation === generation) this.notice('');
            } catch (error) {
                if (this.generation === generation) this.notice(this.errorMessage(error), true);
            } finally {
                skeleton.remove();
                if (this.generation === generation) this.panel.removeAttribute('aria-busy');
            }
        }

        notice(text, error = false) {
            this.status.textContent = text;
            this.status.dataset.error = String(error);
        }

        errorMessage(error) {
            if (error?.status === 403) return 'You don’t have permission for this action. Ask your CRM admin.';
            if (error?.status === 404) return 'This record isn’t available. Refresh and select it again.';
            if (error?.status >= 500) return 'The CRM couldn’t complete that request. Refresh to check its status, then try again.';
            const message = error?.getResponseHeader?.('X-Status-Reason') || error?.message;
            return message && !/internal server error|[a-f0-9]{17,}|[a-z]+Id\b/i.test(message) ? message :
                'The action couldn’t be completed. Check your selections and try again.';
        }

        get(path, query = {}) {
            return this.workspaceRequest(Espo.Ajax.getRequest('EliWorkspace/' + path, query, {timeout: 12000}));
        }

        post(path, body, options = {}) {
            return this.workspaceRequest(Espo.Ajax.postRequest('EliWorkspace/' + path, body,
                {timeout: path === 'assistant-ai' ? 65000 : path === 'assistant-preview' ? 50000 : 12000, ...options}));
        }

        async workspaceRequest(request) {
            try {
                return await request;
            } catch (error) {
                if (error?.status && error.status !== 401) error.errorIsHandled = true;
                throw error;
            }
        }

        card(title) {
            const card = element('section', null, 'eli-card');
            card.append(element('h2', title));
            return card;
        }

        pageHeading(section, title, detail) {
            const heading = element('header', null, 'eli-page-heading');
            heading.append(element('p', section, 'eli-eyebrow'), element('h2', title), element('p', detail));
            return heading;
        }

        button(text, action, primary = false, feedback = null) {
            const button = element('button', text, 'btn ' + (primary ? 'btn-primary' : 'btn-default'));
            button.type = 'button';
            button.onclick = async () => {
                button.disabled = true;
                this.notice('');
                try {
                    await action();
                } catch (error) {
                    if (feedback) feedback.replaceChildren(element('p', this.errorMessage(error), 'alert alert-warning'));
                    else this.notice(this.errorMessage(error), true);
                } finally {
                    button.disabled = false;
                }
            };
            return button;
        }

        field(parent, title, type = 'input') {
            const label = element('label', title, 'eli-field');
            const control = element(type, null, 'form-control');
            label.append(control);
            parent.append(label);
            return control;
        }

        cancelLink(route = '#EliWorkspace') {
            const cancel = element('a', 'Cancel', 'btn btn-default');
            cancel.href = route;
            return cancel;
        }

        async picker(parent, label, scope, searchable = false, initialId = '') {
            const searchLabel = scope === 'Contact' ? 'Search contacts by name or company' :
                scope === 'RealEstateProperty' ? 'Search by property name or address' : 'Search by record name';
            const search = searchable ? this.field(parent, searchLabel) : null;
            const control = this.field(parent, label, 'select');
            const placeholder = new Option('Select a record', '');
            control.append(placeholder);
            const records = await this.get('choices', {scope});
            const render = (query = '', selected = '') => {
                const matches = records.filter(record =>
                    [record.name, record.address, record.company, record.context].some(value => value?.toLowerCase().includes(query)));
                const options = searchable ? matches.slice(0, 20) : matches;
                const prior = records.find(record => record.id === selected);
                if (prior && !options.some(record => record.id === selected)) options.unshift(prior);
                const optionLabel = record => (searchable || scope === 'RealEstateProperty') ?
                    [record.name, record.address || record.company || record.context].filter(Boolean).join(' — ') : record.name;
                const labelCounts = new Map();
                for (const item of records) {
                    const label = optionLabel(item);
                    labelCounts.set(label, (labelCounts.get(label) || 0) + 1);
                }
                const duplicatePositions = new Map();
                for (const record of records) {
                    const label = optionLabel(record);
                    const list = duplicatePositions.get(label) || [];
                    list.push(record.id);
                    duplicatePositions.set(label, list);
                }
                control.replaceChildren(placeholder, ...options.map(record => {
                    const label = optionLabel(record);
                    const count = labelCounts.get(label);
                    const position = duplicatePositions.get(label).indexOf(record.id) + 1;
                    return new Option(count > 1 ? `${label} · Record ${position} of ${count}` : label, record.id);
                }));
                control.value = prior ? selected : '';
                if (!search) return;
                hint.textContent = !matches.length ? 'No matching records.' :
                    matches.length > options.length ? 'Showing the first 20 matches. Narrow your search to see more.' : '';
            };
            const hint = element('span', null, 'help-block');
            if (search) {
                search.type = 'search';
                search.parentElement.append(hint);
                hint.setAttribute('role', 'status');
                search.oninput = () => render(search.value.trim().toLowerCase(), control.value);
            }
            render('', initialId);
            return control;
        }

        async overview(parent) {
            const summary = await this.get('summary');
            const card = this.card('Industrial workspace');
            card.append(element('p', 'Manage properties and requirements, review a listing inquiry, and prepare your next follow-up.'));
            const actions = element('div', null, 'eli-actions');
            for (const [scope, label] of Object.entries({
                RealEstateProperty: 'Properties',
                ...(this.getAcl().checkScope('EliListing', 'read') ? {EliListing: 'Listings'} : {}),
                RealEstateRequest: 'Requirements',
                Contact: 'Contacts', Account: 'Companies', EliShowings: 'Showings',
                Task: 'Tasks', Opportunity: 'Opportunities', EliNote: 'Working notes',
                ...(summary.canViewOperations ? {EliReports: 'Reports'} : {}),
            })) {
                const link = element('a', label, 'btn btn-default');
                link.href = '#' + scope;
                actions.append(link);
                if (scope === 'EliListing') {
                    // Use the same record service and default filters as the Listings page.
                    Espo.Ajax.getRequest('EliListing', {maxSize: 1}).then(({total}) => {
                        if (total >= 0) link.textContent = `Listings (${total})`;
                    }).catch(() => {});
                }
            }
            card.append(actions);
            parent.append(card);
            if (!summary.fixtureControls || summary.fixtureCount === null) return;

            const data = element('details', null, 'eli-card');
            data.append(element('summary', 'Demo Tools · Admin only'));
            data.append(element('p', `${summary.fixtureCount} registered fixture records.`));
            data.append(element('p', 'Bussel demo guardrails: FAKE data only. Dry run is on, SMS is off, and approvals do not send.'));
            const controls = element('div', null, 'eli-actions');
            controls.append(this.button('Migration import', () => this.openPanel('migration'), true));
            controls.append(this.button('Load FAKE fixtures', async () => {
                const result = await this.post('seed', {});
                await this.openPanel('overview');
                this.notice(result.created ? 'FAKE fixtures loaded.' : 'FAKE fixtures already exist.');
            }));
            controls.append(this.button('Delete all FAKE data', async () => {
                const phrase = `DELETE ${summary.fixtureCount} FAKE RECORDS`;
                if (window.prompt(`This removes ${summary.fixtureCount} registered fixture records. Type ${phrase} to confirm.`) !== phrase) return;
                const result = await this.post('cleanup', {count: summary.fixtureCount, confirmation: phrase});
                await this.openPanel('overview');
                this.notice(`${result.deleted} FAKE records deleted.`);
            }));
            data.append(controls);
            parent.append(data);
        }

        async inquiry(parent) {
            const card = this.card('Record a listing inquiry');
            const listing = await this.picker(card, 'Listing', 'EliListing');
            const requirement = await this.picker(card, 'Requirement (optional)', 'RealEstateRequest');
            const recipient = await this.picker(card, 'Contact', 'Contact', true);
            const message = this.field(card, 'Inquiry details', 'textarea');
            message.rows = 4;
            const submissionId = crypto.randomUUID();
            const submit = this.button('Request approval', async () => {
                if (!listing.value || !recipient.value || !message.value.trim()) {
                    throw new Error('Select a listing and enter a synthetic recipient and inquiry details.');
                }
                const result = await this.post('inquiry', {
                    submissionId, listingId: listing.value, requirementId: requirement.value,
                     contactId: recipient.value, message: message.value,
                });
                this.notice(result.replayed ? 'This inquiry already has one workflow and draft.' : 'Inquiry recorded. Draft ready for review.');
                for (const field of [listing, requirement, recipient, message]) field.disabled = true;
                const draft = element('a', 'Open approval draft', 'btn btn-primary');
                draft.href = '#EliWorkspace/draft/id=' + result.draftId;
                submit.replaceWith(draft);
            }, true);
            card.append(submit, this.cancelLink());
            parent.append(card);
        }

        async askAi(parent) {
            const dedicated = this.options.assistant;
            let aiAvailable = dedicated ?
                await this.get('summary').then(summary => summary.assistantAiAvailable === true).catch(() => false) : true;
            const card = this.card('Ask AI');
            const context = dedicated ? element('div') : card;
            if (!dedicated) card.append(element('p', 'Read-only answers from your CRM. Choose a topic or use AI to route a question.'));
            const kind = this.field(context, 'Topic', 'select');
            for (const [value, label] of [['matches', 'Find matching properties'], ['explain', 'Explain a property match'], ['geocode', 'Explain map location'], ['tasks', 'My open follow-ups']]) {
                const option = element('option', label);
                option.value = value;
                kind.append(option);
            }
            const requirement = await this.picker(context, 'Requirement', 'RealEstateRequest');
            const property = await this.picker(context, 'Property', 'RealEstateProperty');
            const output = element('div', null, 'eli-panel');
            output.setAttribute('aria-live', 'polite');
            kind.onchange = () => {
                requirement.parentElement.hidden = ['tasks', 'geocode'].includes(kind.value);
                property.parentElement.hidden = !['explain', 'geocode'].includes(kind.value);
                output.replaceChildren();
            };
            kind.onchange();
            const answerQuestion = async () => {
                if (kind.value === 'geocode') {
                    if (!property.value) throw new Error('Choose a property first.');
                    const question = 'Why is ' + property.selectedOptions[0].textContent + ' not geocoded?';
                    const result = await this.post('assistant-ai', {question, geocodePropertyId: property.value});
                    output.replaceChildren();
                    if (result.available) this.renderAiEvidence(output, result.answer);
                    else output.append(element('p', result.message));
                    return;
                }
                if (kind.value !== 'tasks' && !requirement.value) throw new Error('Select a requirement first.');
                if (kind.value === 'explain' && !property.value) throw new Error('Select a property to explain.');
                output.replaceChildren(element('p', 'Looking up CRM records…'));
                const answer = await this.post('assistant-ask', {
                    kind: kind.value, requirementId: requirement.value, propertyId: property.value,
                });
                output.replaceChildren();
                if (answer.kind === 'tasks') {
                    output.append(element('h2', `${answer.total} open follow-ups`),
                        element('p', `Assigned to ${answer.assignee || 'the signed-in user'}.`));
                    for (const task of answer.tasks) {
                        const link = element('a', `${task.name} · ${task.due || 'No due date'}`);
                        link.href = '#Task/view/' + task.id;
                        output.append(element('p', null, 'eli-assist-result-row'));
                        output.lastChild.append(link);
                    }
                    if (!answer.tasks.length) output.append(element('p', 'No open follow-up tasks are assigned to you.'));
                    const create = element('a', 'Create task', 'btn btn-primary');
                    create.href = '#Task/create';
                    output.append(create);
                    return;
                }
                if (answer.kind === 'explain') {
                    this.renderAiEvidence(output, answer);
                    return;
                }
                if (answer.missingCriteria.length) {
                    output.append(element('p', answer.missingCriteria.join(' ')));
                    return;
                }
                this.renderMatches(output, answer);
            };
            const getAnswer = this.button('Get answer', answerQuestion, true, output);
            let pendingTopic = null;
            let lastTopic = null;
            const chooseRecord = (select, text) => {
                const query = text.toLocaleLowerCase();
                const records = Array.from(select.options).filter(option => option.value);
                const hits = records.filter(option => {
                    const name = option.text.toLocaleLowerCase().replace(/^fake /, '');
                    const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                    return new RegExp(`(?:^|[^\\p{L}\\p{N}])${escaped}(?:$|[^\\p{L}\\p{N}])`, 'u').test(query);
                });
                if (hits.length === 1) select.value = hits[0].value;
                if (hits.length > 1) select.value = '';
                return records;
            };
            const search = async (text, topic = null, literal = false) => {
                const query = text.toLocaleLowerCase();
                const selected = literal ? null : topic || (/\b(follow[- ]?ups?|tasks?|overdue)\b/.test(query) ? 'tasks' :
                    /\b(why|failed|explain|rejected)\b/.test(query) ? 'explain' :
                    /\b(match\w*|fit|eligible|shortlist)\b/.test(query) ? 'matches' :
                    pendingTopic || (/\b(those|them|these|that one)\b/.test(query) ? lastTopic : null));
                if (!selected) {
                    const result = await this.post('assistant-ask', {kind: 'search', query: text});
                    output.replaceChildren(element('h2', `${result.total} ${literal ? 'literal keyword results' : 'CRM results'}`));
                    for (const record of result.records) {
                        const link = element('a', `${record.name} · ${record.label}`);
                        link.href = `#${record.scope}/view/${record.id}`;
                        const row = element('p', null, 'eli-assist-result-row');
                        row.append(link);
                        output.append(row);
                    }
                    if (!result.total) output.append(element('p', literal ?
                        'No keyword match found. Try a shorter keyword, such as a town, address, company, or contact name. This does not mean no matching properties exist.' :
                        'No records found. Try a name, address, or town.'));
                    return;
                }
                const next = selected;
                if (next !== pendingTopic && next !== lastTopic && next !== 'explain') {
                    requirement.value = '';
                    property.value = '';
                }
                pendingTopic = next;
                kind.value = next;
                kind.onchange();
                if (next !== 'tasks') {
                    const needs = [[requirement, 'requirement'], ...(next === 'explain' ? [[property, 'property']] : [])];
                    const missing = [];
                    for (const [select, label] of needs) {
                        const records = chooseRecord(select, text);
                        if (!select.value && records.length === 1) select.value = records[0].value;
                        if (!select.value) {
                            const examples = records.slice(0, 3).map(record => record.text).join(', ');
                            missing.push(`Which ${label}? ${examples ? `Type its name, for example: ${examples}.` : `There are no ${label} records available.`}`);
                        }
                    }
                    if (missing.length) {
                        output.replaceChildren(...missing.map(message => element('p', message)));
                        return;
                    }
                }
                await answerQuestion();
                lastTopic = next;
                pendingTopic = null;
            };
            if (!dedicated) {
                const question = this.field(card, 'Optional question for AI');
                question.placeholder = 'Why did this warehouse fail?';
                question.maxLength = 300;
                card.append(this.button('Choose topic with AI', async () => {
                    if (!question.value.trim()) throw new Error('Enter a search first.');
                    kind.value = await this.localAction(question.value, ['matches', 'explain', 'tasks']);
                    kind.onchange();
                    this.notice('Topic selected. Check it and choose any related records.');
                }));
                context.append(getAnswer);
                parent.append(card, output);
                return;
            }
            const offlineNotice = element('p',
                'AI offline — keyword search only. Try a town, address, company, or contact name.', 'alert alert-info');
            offlineNotice.setAttribute('role', 'status');
            offlineNotice.hidden = aiAvailable;
            const keywordPlaceholder = 'Search by town, address, company…';
            const keywordHint = 'Literal keyword search';
            const showOffline = () => {
                aiAvailable = false;
                offlineNotice.hidden = false;
                const question = parent.querySelector('.eli-assist-prompt');
                if (question) {
                    question.placeholder = keywordPlaceholder;
                    question.setAttribute('aria-label', keywordHint);
                }
                const hint = parent.querySelector('.eli-assist-search-hint');
                if (hint) hint.textContent = keywordHint;
            };
            this.assistConversation(parent, {
                heading: 'What’s next?',
                intro: 'Find a property fit, understand the tradeoffs, or prepare the next step.',
                placeholder: aiAvailable ? 'Ask about a property, follow-up, or inbox reply…' : keywordPlaceholder,
                verb: 'Ask', hint: aiAvailable ? 'Ask about your CRM' : keywordHint,
                notice: offlineNotice,
                footer: 'Ask AI is read-only. Nothing sends automatically.',
                prompts: [
                    ['matches', 'Find properties for a requirement', 'See what fits the recorded industrial specs.'],
                    ['explain', 'Explain why a warehouse didn’t match', 'Check failed and missing specs before price.'],
                    ['tasks', 'Show my open follow-ups', 'See what’s due and open the task directly.'],
                ],
                respond: async (text, topic, reply) => {
                    output.replaceChildren();
                    let response = null;
                    const ranked = /^(?:(?:show(?: me)?|list|find|give me|what are|which are) )?(?:the )?(?:top|best)\b|^how many\b|^(?:find|show(?: me)?|compare|list)\s+(?:the\s+)?(?:matches|properties|warehouses)\s+(?:for|against)\b/i.test(text);
                    if (!topic && (aiAvailable || ranked || /^(?:explain )?why\b/i.test(text))) {
                        try {
                            response = await this.post('assistant-ai', {
                                question: text,
                                explain: /\b(why|failed|explain)\b/i.test(text),
                            }, {timeout: 18000});
                        } catch {
                            reply.replaceChildren(element('p', 'The review failed or timed out. Your question is still here. Press Ask to retry.'));
                            return false;
                        }
                    }
                    reply.replaceChildren();
                    if (response?.reviewFailed) {
                        reply.append(element('p', response.message));
                        return false;
                    }
                    if (response?.available) {
                        this.renderAiEvidence(reply, response.answer);
                        if (response.answer.needsRequirement) {
                            const picker = this.field(reply, 'Requirement', 'select');
                            picker.replaceChildren(...[...requirement.options].map(option => new Option(option.text, option.value)));
                            picker.value = '';
                            const status = element('p');
                            status.setAttribute('role', 'status');
                            reply.append(this.button(ranked ? 'Show matches' : 'Compare property', async () => {
                                if (!picker.value) throw new Error('Choose a requirement.');
                                status.textContent = 'Checking the CRM…';
                                const id = picker.value;
                                try {
                                    const compared = await this.post('assistant-ai', {question: text, requirementId: id}, {timeout: 18000});
                                    if (!reply.isConnected || picker.value !== id) return;
                                    if (compared.available) {
                                        reply.replaceChildren();
                                        this.renderAiEvidence(reply, compared.answer);
                                    } else {
                                        status.textContent = compared.message;
                                    }
                                } catch {
                                    status.textContent = 'The review failed or timed out. Retry the selected requirement.';
                                }
                            }), status);
                            return false;
                        }
                    } else {
                        if (!topic) showOffline();
                        await search(text, topic, !topic && !aiAvailable);
                        if (response) reply.append(element('p', response.message));
                        reply.append(...output.childNodes);
                        if (!topic) return false;
                    }
                },
            });
        }

        async actionConversation(parent) {
            const summary = await this.get('summary');
            this.assistConversation(parent, {
                heading: 'What should I prepare?',
                intro: summary.approver ? 'Prepare a shortlist, a follow-up task, and an email draft to review.' :
                    'Prepare a follow-up task or property note for review.',
                placeholder: 'Ask for a shortlist or a follow-up…',
                verb: 'Prepare', hint: 'Prepare a CRM action',
                notice: summary.assistantAiAvailable ? null :
                    element('p', 'AI is offline. Choose an action manually to prepare it.', 'alert alert-info'),
                footer: 'Review and confirm before creating records. Nothing sends automatically.',
                prompts: [
                    ...(summary.approver ? [['bundle', 'Prepare a shortlist and draft the email',
                        'Choose a requirement, review the match, and prepare the next step.']] : []),
                    ['manual', 'Choose an action manually', 'Select the records and review a preview.'],
                    ['task', 'Prepare a follow-up task', 'Pick a property and due date before confirming.'],
                ],
                respond: async (text, topic, reply) => {
                    const evidence = element('div');
                    let source = null;
                    if (summary.approver && !topic && summary.assistantAiAvailable) {
                        const response = await this.post('assistant-ai', {mode: 'action', question: text});
                        if (response.available) {
                            source = response.answer.source;
                            if (response.answer.kind === 'clarify') this.renderAiEvidence(evidence, response.answer);
                            else {
                                const details = element('details', null, 'eli-assist-sources');
                                details.append(element('summary', 'CRM matcher evidence'));
                                this.renderAiEvidence(details, response.answer);
                                evidence.append(details);
                            }
                        } else {
                            evidence.append(element('p', response.message));
                        }
                    }
                    if (!topic && !summary.assistantAiAvailable) {
                        evidence.append(element('p', 'AI is offline. Fill in the action details manually before previewing.'));
                    }
                    if (!source && summary.approver && !topic) {
                        evidence.append(element('p', 'Select the exact requirement before previewing.'));
                    }
                    if (!topic && !source) {
                        evidence.append(element('p', 'I could not identify a supported action from that request. Choose an action manually; nothing has been created.'));
                        const manual = this.button('Choose an action manually', async () => {
                            const form = element('div');
                            await this.doIt(form, {summary, source: null, instruction: text, kind: 'manual'});
                            reply.replaceChildren(evidence, form);
                        });
                        reply.replaceChildren(evidence, manual);
                        return false;
                    }
                    const form = element('div');
                    await this.doIt(form, {summary, source, instruction: topic ? '' : text, kind: topic});
                    reply.replaceChildren(evidence, form);
                },
            });
        }

        assistConversation(parent, settings) {
            const card = this.card('');
            card.className = 'eli-assist-intro';
            const name = this.getUser().get('firstName') || this.getUser().get('name') || this.getUser().get('userName');
            card.querySelector('h2').replaceChildren(element('span', name ? `Hello, ${name}.` : 'Hello.', 'eli-assist-gradient'),
                ' ' + settings.heading);
            card.prepend(element('p', 'BUSSEL ASSIST / INDUSTRIAL CRE', 'eli-assist-eyebrow'));
            card.append(element('p', settings.intro));
            if (settings.notice) card.append(settings.notice);

            const starters = element('div', null, 'eli-assist-starters');
            starters.append(element('h3', 'Try asking'));
            const conversation = element('div', null, 'eli-assist-thread');
            conversation.setAttribute('role', 'log');
            const question = element('textarea', null, 'eli-assist-prompt');
            question.rows = 1;
            question.maxLength = 300;
            question.placeholder = settings.placeholder;
            question.setAttribute('aria-label', settings.hint);
            let busy = false;
            let previousTurn;
            const send = async (text, topic = null) => {
                if (busy) return;
                busy = true;
                starters.hidden = true;
                const turn = element('section', null, 'eli-assist-turn');
                turn.append(element('p', text, 'eli-assist-message-user'));
                const reply = element('div', 'Checking the CRM…', 'eli-assist-message-reply');
                turn.append(reply);
                if (previousTurn?.text === text && previousTurn.topic === topic) previousTurn.node.remove();
                conversation.append(turn);
                previousTurn = {text, topic, node: turn};
                try {
                    const completed = await settings.respond(text, topic, reply);
                    if (!topic && completed !== false && question.value.trim() === text) question.value = '';
                } catch (error) {
                    reply.textContent = this.errorMessage(error);
                } finally {
                    busy = false;
                    if (conversation.isConnected) question.focus();
                }
            };
            const route = this.button('↑', async () => {
                const text = question.value.trim();
                if (!text) throw new Error('Enter a request first.');
                if (Array.from(text).length > 300) throw new Error('Use 300 characters or fewer, then retry.');
                await send(text);
            }, true);
            route.setAttribute('aria-label', settings.verb);
            route.title = settings.verb;
            route.classList.add('eli-assist-send');
            question.onkeydown = event => {
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                    event.preventDefault();
                    route.click();
                }
            };
            for (const [index, [value, label, subtitle]] of settings.prompts.entries()) {
                const starter = this.button('', () => send(label, value));
                starter.className = 'eli-assist-starter';
                const description = element('span', null, 'eli-assist-starter-text');
                description.append(element('strong', label), element('span', subtitle));
                const arrow = element('span', '→', 'eli-assist-arrow');
                arrow.setAttribute('aria-hidden', 'true');
                starter.append(element('span', `0${index + 1}`, 'eli-assist-index'), description, arrow);
                starters.append(starter);
            }
            const composer = element('div', null, 'eli-assist-composer');
            const actions = element('div', null, 'eli-assist-composer-actions');
            actions.append(element('span', settings.hint, 'eli-assist-search-hint'), route);
            composer.append(question, actions);
            const bottom = element('div', null, 'eli-assist-bottom');
            bottom.append(composer, element('p', settings.footer + ' Questions: 300 characters max.'));
            parent.classList.add('eli-assist-conversation');
            parent.append(card, starters, conversation, bottom);
        }

        renderAiEvidence(output, answer) {
            const link = record => {
                const anchor = element('a', record.name);
                anchor.href = `#${record.scope}/view/${record.id}`;
                return anchor;
            };
            if (answer.kind === 'rankedMatches' && answer.countOnly) {
                output.append(element('p', `${answer.total} eligible properties.`));
            }
            if (answer.source) output.append(link(answer.source));
            if (answer.message) output.append(element('p', answer.message));
            if (answer.locationNote) output.append(element('p', answer.locationNote, 'text-warning'));
            if (answer.kind === 'emailSearch') {
                const list = element('ul');
                for (const item of answer.messages) {
                    const row = element('li');
                    row.append(element('strong', item.subject), element('p', `${item.receivedAt} UTC · ${item.sender}`));
                    list.append(row);
                }
                if (list.childElementCount) output.append(list);
                return;
            }
            if (answer.verdict) output.append(element('p', answer.verdict, 'eli-match-verdict'));
            if (answer.kind === 'rankedMatches') {
                output.append(element('h3', 'CRM matcher results'));
                if (answer.missingCriteria.length) {
                    output.append(element('p', 'Cannot rank matches: ' + answer.missingCriteria.join(' ')));
                } else if (!answer.total && !answer.countOnly) {
                    output.append(element('p', 'The CRM matcher found no eligible properties for this requirement.'));
                } else if (!answer.countOnly) {
                    output.append(element('p', `Showing ${answer.matches.length} of ${answer.total} eligible properties in matcher order.`));
                }
                if (answer.closest) {
                    const closest = element('p', 'Closest result: ');
                    closest.append(link({...answer.closest, scope: 'RealEstateProperty'}),
                        ' — ' + [...answer.closest.failed, ...answer.closest.missing].join(' '));
                    output.append(closest);
                }
                output.append(element('p', `${answer.nearMissCount} ${answer.nearMissCount === 1 ? 'near miss' : 'near misses'} (no failed criteria, but some are unverified).`));
                if (answer.missingSpecCount) {
                    output.append(element('p', `${answer.missingSpecCount} excluded with unverified required criteria.`));
                }
                const list = element('ol');
                for (const row of answer.matches) {
                    const item = element('li');
                    item.append(link({...row, scope: 'RealEstateProperty'}));
                    if (row.buildingArea) item.append(element('p', row.buildingArea));
                    const reasons = element('ul');
                    for (const reason of row.passed) reasons.append(element('li', reason));
                    for (const warning of row.warnings) reasons.append(element('li', 'Review: ' + warning));
                    item.append(reasons);
                    if (row.unverified?.length) {
                        const unverified = element('details');
                        unverified.append(element('summary', `Unverified optional details (${row.unverified.length})`),
                            element('p', row.unverified.join(', ')));
                        item.append(unverified);
                    }
                    list.append(item);
                }
                if (list.childElementCount) output.append(list);
                return;
            }
            if (answer.kind === 'matches' || answer.kind === 'explain') {
                output.append(element('h3', 'CRM matcher results'));
                if (answer.missingCriteria.length) output.append(element('p', answer.missingCriteria.join(' ')));
                if (answer.verdict) {
                    const row = answer.matches[0] || answer.rejected[0];
                    if (!row) return;
                    output.append(link({...row, scope: 'RealEstateProperty'}));
                    for (const [title, reasons] of [['Pass', row.passed], ['Fail', row.failed],
                        ['Needs information', row.missing], ['Review', row.warnings]]) {
                        for (const reason of reasons) output.append(element('p', title + ' · ' + reason));
                    }
                    return;
                }
                const missing = answer.rejected.filter(row => row.missing.length);
                output.append(element('p', `${answer.total} eligible · ${answer.rejected.length - missing.length} failed · ${missing.length} missing specs`));
                const sections = [
                    ['Eligible', answer.matches, row => row.passed],
                    ['Failed', answer.rejected.filter(row => !row.missing.length), row => row.failed],
                    ['Missing specs', missing, row => [...row.missing, ...row.failed]],
                ];
                const focus = {eligible: 'Eligible', failed: 'Failed', missing: 'Missing specs'}[answer.focus];
                sections.sort((a, b) => Number(b[0] === focus) - Number(a[0] === focus));
                for (const [label, rows, reason] of sections) {
                    if (!rows.length) continue;
                    output.append(element('h4', label));
                    for (const row of rows.slice(0, 20)) {
                        const line = element('p');
                        line.append(link({...row, scope: 'RealEstateProperty'}), document.createTextNode(
                            [row.town, ...reason(row)].filter(Boolean).map(value => ' · ' + value).join('')));
                        output.append(line);
                    }
                }
                if (!answer.matches.length && !answer.rejected.length && !answer.missingCriteria.length) {
                    output.append(element('p', 'No eligible or rejected record is available in the CRM for this selection.'));
                }
                return;
            }
            const records = answer.records || (answer.tasks || []).map(task =>
                ({...task, scope: 'Task', facts: {Due: task.due || '—'}}));
            for (const row of records) {
                const line = element('p', null, 'eli-assist-result-row');
                line.append(link(row));
                for (const [label, value] of Object.entries(row.facts || {})) {
                    line.append(document.createTextNode(` · ${label}: ${value === 'Missing' ? '—' : value}`));
                }
                output.append(line);
                if (row.reason) output.append(element('p', row.reason));
            }
            if (!records.length && !answer.message) output.append(element('p', 'That information is not in the CRM results.'));
        }

        async doIt(parent, context) {
            const card = this.card('Action details');
            const {summary, source} = context;
            card.append(element('p', summary.approver ?
                'Prepare a follow-up task or a shortlist draft for the Approval Queue.' :
                'Prepare a follow-up task. The configured approver can prepare shortlist drafts.'));
            const kind = this.field(card, 'Action', 'select');
            for (const [value, label] of [['task', 'Create a follow-up task'], ['note', 'Create a property note'], ...(summary.approver ? [['shortlist', 'Prepare a shortlist email draft'], ['bundle', 'Prepare shortlist, follow-up task and email draft'], ['email', 'Draft a follow-up email for approval']] : [])]) {
                const option = element('option', label);
                option.value = value;
                kind.append(option);
            }
            const property = await this.picker(card, 'Property', 'RealEstateProperty');
            const title = this.field(card, 'Task title');
            const due = this.field(card, 'Due date');
            due.type = 'date';
            const requirement = await this.picker(card, 'Requirement', 'RealEstateRequest');
            const recipient = this.field(card, summary.assistantProduction ? 'Recipient email' : 'Synthetic recipient');
            recipient.type = 'email';
            recipient.placeholder = 'demo@example.invalid';
            const instruction = this.field(card, 'Draft instructions');
            instruction.value = context.instruction;
            instruction.maxLength = 300;
            const body = this.field(card, 'Draft or note text', 'textarea');
            body.maxLength = 4000;
            const output = element('div', null, 'eli-panel');
            const invalidate = () => output.replaceChildren();
            for (const field of [property, title, due, requirement, recipient, body, instruction]) field.oninput = invalidate;
            kind.onchange = () => {
                const outbound = ['shortlist', 'bundle', 'email'].includes(kind.value);
                property.parentElement.hidden = outbound;
                title.parentElement.hidden = outbound && kind.value !== 'email';
                requirement.parentElement.hidden = recipient.parentElement.hidden = !outbound;
                instruction.parentElement.hidden = !outbound;
                due.parentElement.hidden = !['bundle', 'task'].includes(kind.value);
                body.parentElement.hidden = !['note', 'email'].includes(kind.value);
                invalidate();
            };
            if (summary.approver && context.kind !== 'task') kind.value = 'bundle';
            if (source) requirement.value = source.id;
            kind.onchange();
            card.append(this.button('Preview action', async () => {
                const input = {kind: kind.value, propertyId: property.value, title: title.value, due: due.value,
                    instruction: instruction.value.trim(), generateDraft: !!instruction.value.trim(),
                    requirementId: requirement.value, recipient: recipient.value, body: body.value, requestId: crypto.randomUUID()};
                let proposal = await this.post('assistant-preview', input);
                let draftSubject, draftBody;
                const preview = this.card(proposal.title);
                if (proposal.kind === 'task') {
                    preview.append(element('p', `Assign to me · ${property.selectedOptions[0].textContent} · Due ${proposal.due}`));
                } else if (proposal.kind === 'note') {
                    preview.append(element('p', proposal.sourceName), element('p', proposal.body));
                } else {
                    if (proposal.kind === 'bundle') preview.append(element('p',
                        `${proposal.sourceName} · One shortlist draft · Task: ${proposal.taskTitle}, due ${proposal.due} · One Approval Queue email draft`));
                    preview.append(element('p', `To: ${proposal.recipient}`));
                    if (proposal.draftSource) preview.append(element('p', proposal.draftSource));
                    draftSubject = this.field(preview, 'Draft subject');
                    draftSubject.maxLength = 150;
                    draftSubject.value = proposal.title;
                    draftBody = this.field(preview, 'Draft email', 'textarea');
                    draftBody.rows = 7;
                    draftBody.maxLength = 4000;
                    draftBody.value = proposal.body;
                    if (proposal.draftSource === 'Gemini-assisted wording') {
                        input.draftSubject = proposal.title;
                        input.draftBody = proposal.body;
                    }
                }
                const controls = element('div', null, 'eli-actions');
                controls.append(this.button('Discard', invalidate));
                const confirm = this.button('Confirm and create', async () => {
                    if (draftSubject && (draftSubject.value !== proposal.title || draftBody.value !== proposal.body)) {
                        throw new Error('Review the edited draft before confirming.');
                    }
                    const result = await this.post('assistant-apply', {...input, token: proposal.token,
                        confirmation: proposal.confirmation, expires: proposal.expires});
                    const links = [];
                    const addLink = (label, href) => {
                        const link = element('a', label, 'btn btn-default');
                        link.href = href;
                        links.push(link);
                    };
                    if (result.type === 'Task' || result.type === 'EliNote') {
                        addLink(proposal.title, `#${result.type}/view/${result.id}`);
                    } else {
                        if (proposal.kind === 'bundle') {
                            addLink('Shortlist · ' + proposal.sourceName, '#EliWorkspace/shortlist/id=' + result.targets[0]);
                            addLink(proposal.taskTitle, '#Task/view/' + result.targets[1]);
                        }
                        addLink('Open Approval Queue draft', '#EliWorkspace/draft/id=' + result.id);
                    }
                    output.replaceChildren(element('p', 'Confirmed and saved. Nothing sent.'), ...links);
                }, true);
                if (draftSubject) {
                    controls.append(this.button('Review edited draft', async () => {
                        const edits = {draftSubject: draftSubject.value.trim(), draftBody: draftBody.value.trim()};
                        proposal = await this.post('assistant-preview', {...input, ...edits, generateDraft: false});
                        Object.assign(input, edits);
                        draftSubject.value = proposal.title;
                        draftBody.value = proposal.body;
                        preview.querySelector('h2').textContent = proposal.title;
                        this.notice('Edited draft ready to confirm.');
                    }));
                }
                controls.append(confirm);
                preview.append(controls);
                output.replaceChildren(preview);
            }, true));
            parent.append(card, output);
        }

        async localAction(text, allowed) {
            const response = await this.post('assistant-ai', {question: text});
            if (!response.available) throw new Error(response.message);
            const kind = response.answer.kind;
            if (!allowed.includes(kind)) throw new Error('Choose a topic manually or specify the record.');
            return kind;
        }

        async savedShortlist(parent) {
            const card = this.card('Saved shortlist');
            this.renderAiEvidence(card, await this.get('assistant-shortlist', {id: this.options.recordId}));
            parent.append(card);
        }

        async migration(parent) {
            const card = this.card('Migration import');
            const batches = this.card('Synthetic import history');
            const updateBatches = async () => {
                const rows = await this.get('import-batches');
                batches.replaceChildren(element('h2', 'Synthetic import history'));
                if (!rows.length) batches.append(element('p', 'No active synthetic batches.'));
                for (const batch of rows) {
                    const entry = element('div');
                    entry.append(element('p', `${batch.name} · ${batch.source} · ${batch.count} records`));
                    entry.append(this.button('Undo this batch', async () => {
                        if (window.prompt('This removes records made by this synthetic batch. Type UNDO FAKE IMPORT to confirm.') !==
                            'UNDO FAKE IMPORT') return;
                        await this.post('import-undo', {id: batch.id, confirmation: 'UNDO FAKE IMPORT'});
                        result.replaceChildren();
                        await updateBatches();
                        this.notice('Synthetic batch undone.');
                    }));
                    batches.append(entry);
                }
            };
            const fieldLabel = field => field.replace(/^eli/, '').replace(/([a-z])([A-Z])/g, '$1 $2')
                .replace(/Ref$/, ' link').replace(/^./, first => first.toUpperCase());
            card.append(element('p', 'Preview multiple synthetic CSV exports together. Existing records are skipped; nothing is updated or merged.'));
            const source = this.field(card, 'Source', 'select');
            for (const [key, label] of [['ghl', 'GoHighLevel'], ['salesforce', 'Salesforce']]) {
                const option = element('option', label);
                option.value = key;
                source.append(option);
            }
            const namespace = this.field(card, 'Stable source account or organization key');
            namespace.placeholder = 'demo-organization';
            const upload = this.field(card, 'Export CSV files (select multiple)');
            upload.type = 'file';
            upload.accept = '.csv,text/csv';
            upload.multiple = true;
            const selectors = element('div');
            const result = element('div', null, 'eli-panel');
            const choices = new Map();
            const kinds = ['companies', 'contacts', 'properties', 'requirements', 'listings', 'opportunities', 'tasks', 'notes'];
            upload.onchange = () => {
                choices.clear();
                selectors.replaceChildren();
                result.replaceChildren();
                for (const file of upload.files) {
                    const choice = this.field(selectors, file.name, 'select');
                    const blank = element('option', 'Select record type');
                    blank.value = '';
                    choice.append(blank);
                    for (const kind of kinds) {
                        const option = element('option', kind[0].toUpperCase() + kind.slice(1));
                        option.value = kind;
                        choice.append(option);
                    }
                    const hint = file.name.toLowerCase().replace(/[^a-z]/g, '');
                    choice.value = kinds.find(kind => hint.includes(kind) || hint.includes(kind.slice(0, -1))) ??
                        (hint.includes('account') ? 'companies' : '');
                    choice.onchange = () => result.replaceChildren();
                    choices.set(file, choice);
                }
            };
            source.onchange = namespace.oninput = () => result.replaceChildren();
            const preview = async payload => {
                const data = await this.post('import-preview', payload);
                if (!result.isConnected) return;
                result.replaceChildren();
                const mappings = this.card('Review field mappings');
                const selections = {};
                let currentToken = data.previewToken;
                const invalidate = () => {
                    currentToken = null;
                    confirmation.disabled = true;
                    this.notice('Mapping changed. Preview again before importing.');
                };
                for (const [kind, definition] of Object.entries(data.files)) {
                    mappings.append(element('h3', kind));
                    selections[kind] = {};
                    for (const field of definition.fields) {
                        const select = this.field(mappings, fieldLabel(field), 'select');
                        const empty = element('option', 'Skip column');
                        empty.value = '';
                        select.append(empty);
                        for (const header of definition.headers) {
                            const option = element('option', header);
                            option.value = header;
                            select.append(option);
                        }
                        select.value = definition.mapping[field] ?? '';
                        select.onchange = invalidate;
                        selections[kind][field] = select;
                    }
                }
                const actions = element('div', null, 'eli-actions');
                actions.append(this.button('Preview revised mappings', () => {
                    const files = payload.files.map(file => ({...file, mapping: Object.fromEntries(
                        Object.entries(selections[file.kind]).filter(([, select]) => select.value)
                            .map(([field, select]) => [field, select.value])
                    )}));
                    return preview({...payload, files});
                }));
                actions.append(this.button('Download header schema for local AI', () => {
                    const json = JSON.stringify(data.files, null, 2);
                    const url = URL.createObjectURL(new Blob([json], {type: 'application/json'}));
                    const link = element('a');
                    link.href = url;
                    link.download = 'eli-import-headers.json';
                    link.click();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                }));
                mappings.append(actions);
                const suggestions = this.field(mappings, 'Load local AI mapping suggestions (optional JSON)');
                suggestions.type = 'file';
                suggestions.accept = '.json,application/json';
                suggestions.onchange = async () => {
                    try {
                        const suggested = JSON.parse(await suggestions.files[0].text());
                        for (const [kind, proposal] of Object.entries(suggested)) {
                            const controls = selections[kind];
                            if (!controls) continue;
                            for (const [field, header] of Object.entries(proposal)) {
                                const control = Object.hasOwn(controls, field) ? controls[field] : null;
                                if (control && !control.value && Array.from(control.options).some(option => option.value === header)) {
                                    control.value = header;
                                }
                            }
                        }
                        invalidate();
                    } catch {
                        this.notice('Could not read the AI mapping JSON.', true);
                    }
                };
                const review = this.card('Batch preview');
                let ready = 0;
                for (const [kind, counts] of Object.entries(data.counts)) {
                    ready += counts.create;
                    review.append(element('p', `${kind}: ${counts.create} create · ${counts.skip} skip · ${counts.review} need review`));
                }
                const details = element('details');
                details.append(element('summary', 'Review individual records and relationships'));
                for (const row of data.rows) {
                    const title = row.values.name || row.values.lastName || 'Unnamed record';
                    details.append(element('p', `${row.kind} row ${row.row} · ${row.action} · ${title}: ${[...row.errors, ...row.warnings].join(' ')}`));
                    const fields = [
                        ...Object.entries(row.values).map(([key, value]) => `${fieldLabel(key)}: ${value}`),
                        ...Object.keys(row.references).map(key => fieldLabel(key)),
                    ].join(' · ');
                    details.append(element('p', fields));
                }
                review.append(details);
                const issues = data.rows.filter(row => row.errors.length || row.warnings.length);
                if (issues.length) {
                    review.append(this.button('Download error report', () => {
                        this.download({
                            title: 'Import error report',
                            columns: ['Record type', 'Row', 'Action', 'Errors', 'Warnings'],
                            rows: issues.map(row => [row.kind, row.row, row.action, row.errors.join(' '), row.warnings.join(' ')]),
                        });
                    }));
                }
                const confirmation = this.button(`Import ${ready} FAKE records`, async () => {
                    if (!currentToken || !window.confirm('Confirm that these exports contain synthetic data only. Create eligible records and skip all other rows?')) return;
                    const imported = await this.post('import-apply', {...payload, previewToken: currentToken, synthetic: true});
                    result.replaceChildren();
                    await updateBatches();
                    this.notice(`${Object.values(imported).reduce((total, counts) => total + counts.create, 0)} FAKE records imported.`);
                }, true);
                confirmation.disabled = !ready;
                review.append(confirmation);
                result.append(review, mappings);
            };
            card.append(selectors, this.button('Preview batch', async () => {
                if (!choices.size || !namespace.value.trim() || Array.from(choices.values()).some(choice => !choice.value)) {
                    throw new Error('Enter the source key and select a record type for each file.');
                }
                if (Array.from(choices.keys()).reduce((size, file) => size + file.size, 0) > 2000000) {
                    throw new Error('The batch exceeds 2 MB.');
                }
                const files = await Promise.all(Array.from(choices, async ([file, choice]) => ({kind: choice.value, csv: await file.text()})));
                await preview({source: source.value, namespace: namespace.value.trim(), files});
            }, true));
            parent.append(card, result, batches);
            await updateBatches();
        }

        async matcher(parent) {
            const card = element('div', null, 'eli-card eli-panel-controls');
            const output = element('div', null, 'eli-panel');
            const context = this.options.recordId;
            const heading = element('p');
            const render = async requirementId => {
                const result = await this.get('matches', {id: requirementId});
                output.replaceChildren();
                if (context) heading.textContent = result.requirementName || 'Selected requirement';
                if (result.locationNote) output.append(element('p', result.locationNote, 'text-warning'));
                if (result.missingCriteria.length) {
                    output.append(element('p', result.missingCriteria.join(' ')));
                    return;
                }
                this.renderMatches(output, result, requirementId);
            };
            if (context) {
                card.append(heading, this.button('Find matching properties', () => render(context), true),
                    this.cancelLink('#RealEstateRequest/view/' + encodeURIComponent(context)));
            } else {
                const picker = await this.picker(card, 'Requirement', 'RealEstateRequest');
                card.append(this.button('Find matching properties', () => {
                    if (!picker.value) throw new Error('Select a requirement.');
                    this.getRouter().navigate('#EliWorkspace/match/id=' + encodeURIComponent(picker.value), {trigger: true});
                }, true), this.cancelLink());
                output.append(element('p', 'Choose a requirement and run the matcher to review property fit.', 'eli-empty'));
            }
            parent.append(this.pageHeading('Requirements / Matcher', 'Match requirements',
                'Hard filters first. Verified price is used only after fit.'), card, output);
            if (context) await render(context);
        }

        async propertyMatcher(parent) {
            const propertyId = this.options.recordId;
            const result = await this.get('property-matches', {id: propertyId});
            parent.append(this.pageHeading('Properties / Matcher', result.propertyName || 'Match property',
                'Open requirements ranked by fit. Verified price is used only after fit.'),
                this.cancelLink('#RealEstateProperty/view/' + encodeURIComponent(propertyId)));
            this.renderMatches(parent, result, null, propertyId);
        }

        async showing(parent) {
            const card = this.card('Record showing');
            card.append(element('p', 'Save the showing in the CRM only. No calendar invitation is sent.'));
            const initialId = this.options.recordId || '';
            const source = initialId ? this.options.showingSource || 'RealEstateProperty' : '';
            const defaults = await this.get('create-defaults', {target: 'Meeting', id: initialId,
                source});
            const property = await this.picker(card, 'Property', 'RealEstateProperty', true, defaults.propertyId);
            if (defaults.assignedUserName) card.append(element('p', 'Assigned User: ' + defaults.assignedUserName));
            const name = this.field(card, 'Name');
            name.maxLength = 255;
            let previousName = '';
            const suggestName = () => {
                const next = property.value ? `Showing — ${property.selectedOptions[0].textContent}`.slice(0, 255) : 'Showing';
                if (!name.value || name.value === previousName) name.value = next;
                previousName = next;
            };
            property.addEventListener('change', suggestName);
            suggestName();
            const requirement = await this.picker(card, 'Requirement (optional)', 'RealEstateRequest', false, defaults.requirementId);
            const opportunity = await this.picker(card, 'Opportunity (optional)', 'Opportunity', false, defaults.opportunityId);
            const attendee = await this.picker(card, 'Attendee (optional)', 'Contact', true, defaults.contactId);
            const dateTime = this.getDateTime();
            const zone = dateTime.getTimeZone();
            const start = this.field(card, 'Starts (' + zone + ')');
            const localFormat = 'YYYY-MM-DDTHH:mm';
            const inZone = value => {
                const time = moment.tz(value, localFormat, true, zone);
                if (!time.isValid() || time.format(localFormat) !== value) {
                    throw new Error('Choose a valid local time in ' + zone + '.');
                }
                return time;
            };
            const duration = this.field(card, 'Duration in minutes');
            duration.type = 'number';
            duration.min = '1';
            duration.max = '480';
            duration.value = '30';
            const feedback = this.field(card, 'Outcome / feedback (optional)', 'textarea');
            const followUp = this.field(card, 'Follow-up task due (optional)');
            for (const input of [start, followUp]) input.type = 'datetime-local';
            const suggestedStart = this.options.showingStart;
            start.value = dateTime.getNowMoment().format(localFormat);
            if (typeof suggestedStart === 'string' && /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(suggestedStart)) {
                start.value = dateTime.toMoment(suggestedStart).format(localFormat);
            }
            card.append(this.button('Save showing', async () => {
                if (!property.value || !start.value || !duration.value || !duration.checkValidity()) {
                    throw new Error('Select a property, enter the start time, and set a duration from 1 to 480 minutes.');
                }
                const starts = inZone(start.value).toDate();
                const ends = new Date(starts.getTime() + duration.valueAsNumber * 60000);
                const result = await this.post('showing', {
                    propertyId: property.value, requirementId: requirement.value, opportunityId: opportunity.value,
                    contactId: attendee.value, name: name.value.trim(),
                    start: starts.toISOString(), end: ends.toISOString(), feedback: feedback.value,
                    followUp: followUp.value ? inZone(followUp.value).toISOString() : '',
                });
                location.hash = '#Meeting/view/' + result.showingId;
            }, true), this.cancelLink(this.options.recordId ?
                `#${source}/view/` + encodeURIComponent(this.options.recordId) : '#EliShowings'));
            parent.append(card);
        }

        async intake(parent, offset = 0) {
            const {items, total} = await this.get('intake-tray', {offset});
            if (!items.length && offset > 0) return this.intake(parent, Math.max(0, offset - 25));
            parent.replaceChildren(this.pageHeading('Email intake', 'Pending email tray',
                `${total} pending. Unreviewed items expire after 14 days.`));
            const labels = {
                address: 'Street address', city: 'City', state: 'State', postalCode: 'ZIP', sf: 'Available area',
                docks: 'Docks', ceiling: 'Clear height', rent: 'Quoted rent', landlordContact: 'Landlord contact',
                brokerContact: 'Broker contact', listingId: 'Listing ID',
            };
            for (const item of items) {
                const card = this.card(item.fields.address || 'Property address unverified');
                card.classList.add('eli-intake-item');
                card.append(element('p', `${item.subject || 'No subject'} · ${item.sender}`),
                    element('p', `Evidence confidence: ${item.confidence || 'Unverified'}`),
                    element('p', `Duplicate check: ${{Match: 'Existing property', Ambiguous: 'Conflicting listing ID',
                        AddressReview: 'Existing address; review and select the property',
                        Incomplete: 'Missing identity fields', NoMatch: 'No exact match'}[item.dedupeState] || 'Not checked'}`));
                if (item.matchedPropertyId) {
                    const link = element('a', 'Open matching property');
                    link.href = '#RealEstateProperty/view/' + encodeURIComponent(item.matchedPropertyId);
                    card.append(link);
                }
                if (item.ambiguities?.length) card.append(element('p', item.ambiguities.join(' · ')));
                const source = element('details');
                source.append(element('summary', 'Source email'));
                source.addEventListener('toggle', async () => {
                    if (!source.open || source.dataset.loaded) return;
                    source.dataset.loaded = 'true';
                    try {
                        const data = await this.get('intake-source', {id: item.id});
                        const body = element('pre', data.body);
                        body.style.whiteSpace = 'pre-wrap';
                        source.append(element('p', `Message ID: ${item.messageId}`), body);
                        if (data.truncated) source.append(element('p', 'Preview shortened.'));
                        for (const file of data.attachments || []) source.append(element('p', `Attachment: ${file.name || 'Unnamed'}`));
                    } catch (error) {
                        delete source.dataset.loaded;
                        this.notice(this.errorMessage(error), true);
                    }
                });
                card.append(source);
                const inputs = Object.fromEntries(Object.entries(labels).map(([key, label]) => {
                    const input = this.field(card, label);
                    input.value = item.fields[key] ?? '';
                    input.maxLength = 255;
                    return [key, input];
                }));
                const actions = element('div', null, 'eli-actions');
                const approval = element('div');
                actions.append(this.button('Approve…', async () => {
                    if (Object.entries(inputs).some(([key, input]) => input.value !== (item.fields[key] ?? ''))) {
                        throw new Error('Save the edited specs before approving.');
                    }
                    await this.intakeApproval(approval, item, () => {
                        if (Object.entries(inputs).some(([key, input]) => input.value !== (item.fields[key] ?? ''))) {
                            throw new Error('Save the edited specs before approving.');
                        }
                    }, () => this.intake(parent, offset));
                }, true));
                actions.append(this.button('Save edits', async () => {
                    const fields = Object.fromEntries(Object.entries(inputs).map(([key, input]) => [key, input.value]));
                    await this.post('intake-update', {id: item.id, revision: item.revision, action: 'edit', fields});
                    await this.intake(parent, offset);
                }), this.button('Reject', async () => {
                    if (!window.confirm('Reject this item? No CRM records will be created.')) return;
                    await this.post('intake-update', {id: item.id, revision: item.revision, action: 'reject'});
                    await this.intake(parent, offset);
                }));
                card.append(actions, approval);
                parent.append(card);
            }
            if (!total) parent.append(element('p', 'No pending email items.'));
            if (offset) parent.append(this.button('Previous', () => this.intake(parent, Math.max(0, offset - 25))));
            if (offset + items.length < total) parent.append(this.button('Next', () => this.intake(parent, offset + 25)));
        }

        async intakeApproval(parent, item, checkEdits, refresh) {
            const form = element('section');
            form.append(element('h3', 'Review approval'));
            const property = item.matchedPropertyId ? null :
                await this.picker(form, 'Link an existing property (optional)', 'RealEstateProperty', true);
            const offering = this.field(form, 'Deal type for a new property', 'select');
            offering.append(new Option('Select a deal type', ''), ...['Sale', 'Lease', 'Both'].map(value => new Option(value, value)));
            offering.parentElement.hidden = !!item.matchedPropertyId;
            const rent = this.field(form, 'I verified the quoted rent, including its units and billing period');
            rent.type = 'checkbox';
            rent.parentElement.hidden = !!item.matchedPropertyId || !item.fields.rent;
            const requirement = await this.picker(form, 'Link a requirement (optional)', 'RealEstateRequest', true);
            const mode = this.field(form, 'Verified landlord or broker contact', 'select');
            mode.append(new Option('Skip contact', ''), new Option('Link existing Contact', 'link'),
                new Option('Create Contact', 'create'));
            const existing = element('div');
            const contact = await this.picker(existing, 'Contact', 'Contact', true);
            const creation = element('div');
            const firstName = this.field(creation, 'First name');
            const lastName = this.field(creation, 'Last name');
            const email = this.field(creation, 'Verified email');
            email.type = 'email';
            const role = this.field(creation, 'Contact role', 'select');
            role.append(new Option('Select a verified role', ''),
                ...['Broker', 'Landlord'].map(value => new Option(value, value)));
            const confirmed = this.field(form, 'I verified the identity and role of this contact');
            confirmed.type = 'checkbox';
            form.insertBefore(existing, confirmed.parentElement);
            form.insertBefore(creation, confirmed.parentElement);
            mode.onchange = () => {
                existing.hidden = mode.value !== 'link';
                creation.hidden = mode.value !== 'create';
                confirmed.parentElement.hidden = !mode.value;
                confirmed.checked = false;
            };
            mode.onchange();
            form.append(element('p', 'Approval saves CRM records and follow-up tasks. It does not send email.'),
                this.button('Confirm approval', async () => {
                    checkEdits();
                    if (mode.value && (!confirmed.checked || (mode.value === 'link' && !contact.value))) {
                        throw new Error('Verify and select a contact, or choose Skip contact.');
                    }
                    const result = await confirmDuplicates(confirmedDuplicates => this.post('intake-update', {
                        id: item.id, revision: item.revision, action: 'approve', propertyId: property?.value || '',
                        offering: offering.value, requirementId: requirement.value, rentConfirmed: rent.checked,
                        contactId: mode.value === 'link' ? contact.value : '', contactConfirmed: confirmed.checked,
                        newContact: mode.value === 'create' ? {
                            firstName: firstName.value, lastName: lastName.value, email: email.value, role: role.value,
                        } : null,
                        confirmDuplicates: confirmedDuplicates,
                    }));
                    if (!result) return;
                    await refresh();
                    if (result.status === 'Approved') this.notice('Intake item approved.');
                }, true));
            parent.replaceChildren(form);
        }

        async showings(parent) {
            parent.append(this.pageHeading('Activities / Showings', 'Showings',
                'Review property visits recorded in the CRM. No invitations are sent.'));
            const record = element('a', 'Record showing', 'btn btn-primary');
            record.href = '#EliWorkspace/showing';
            const actions = element('div', null, 'eli-actions');
            actions.append(record);
            parent.append(actions);
            let showings;
            try {
                showings = await this.get('showings');
            } catch {
                parent.append(element('p', 'Showings could not be loaded.', 'alert alert-warning'),
                    this.button('Retry', () => this.openPanel('showings')));
                return;
            }
            if (!showings.length) {
                parent.append(element('p', 'No showings recorded yet. Record a visit once the time is confirmed.', 'eli-empty'));
            }
            for (const showing of showings) {
                const card = element('article', null, 'eli-card');
                const link = element('a', showing.name);
                link.href = '#Meeting/view/' + showing.id;
                const date = showing.start ? new Date(showing.start.replace(' ', 'T') + 'Z') : null;
                card.append(link, element('p', `${date?.toLocaleString('en-US', {timeZone: this.getDateTime().getTimeZone()}) ?? 'Date not entered'} · ${showing.status}`));
                parent.append(card);
            }
        }

        paginate(parent, total, size, draw) {
            const controls = element('div', null, 'eli-actions');
            const status = element('span');
            status.setAttribute('aria-live', 'polite');
            let page = 0;
            const render = () => {
                const start = page * size;
                const end = Math.min(start + size, total);
                draw(start, end);
                status.textContent = total ? `${start + 1}–${end} of ${total}` : '0 records';
                previous.disabled = page === 0;
                next.disabled = end >= total;
            };
            const pageButton = (label, delta) => {
                const button = element('button', label, 'btn btn-default');
                button.type = 'button';
                button.onclick = () => {
                    if (button.disabled) return;
                    page += delta;
                    render();
                };
                return button;
            };
            const previous = pageButton('Previous page', -1);
            const next = pageButton('Next page', 1);
            controls.append(previous, status, next);
            if (total > size) parent.append(controls);
            render();
        }

        renderMatches(output, result, requirementId = null, propertyId = null) {
            const groups = [
                ['Matches', result.matches],
                ['Near misses — verify', result.rejected.filter(row => row.nearMiss)],
                ['Excluded', result.rejected.filter(row => !row.nearMiss)],
            ];
            const sections = [];
            const selected = new Set();
            let packet;
            if (requirementId) {
                const filters = element('div', null, 'eli-match-filters');
                filters.setAttribute('role', 'group');
                filters.setAttribute('aria-label', 'Match result groups');
                output.append(filters);
                for (const [index, [label, rows]] of groups.entries()) {
                    const filter = this.button(`${label} (${rows.length})`, () => {
                        for (const [i, section] of sections.entries()) {
                            section.hidden = i !== index;
                            filters.children[i].setAttribute('aria-pressed', String(i === index));
                        }
                    });
                    filter.setAttribute('aria-pressed', String(index === 0));
                    filters.append(filter);
                }
                packet = this.button('Download selected packet', async () => {
                    const propertyIds = result.matches.filter(row => selected.has(row.id)).map(row => row.id);
                    if (!propertyIds.length || propertyIds.length > 10) throw new Error('Select one to ten matched properties.');
                    const {pdf} = await this.post('report-packet', {requirementId, propertyIds});
                    const bytes = Uint8Array.from(atob(pdf), character => character.charCodeAt(0));
                    this.downloadFile('Property packet', 'pdf', new Blob([bytes], {type: 'application/pdf'}));
                }, true);
                packet.disabled = true;
                const packetControls = element('div', null, 'eli-actions eli-report-action');
                packetControls.append(packet, element('span', 'Select up to ten matched properties.'));
                output.append(packetControls);
            }
            for (const [index, [label, rows]] of groups.entries()) {
                const section = element('section', null, 'eli-match-section');
                section.hidden = Boolean(requirementId) && index !== 0;
                section.append(element('h2', `${label} (${rows.length})`));
                if (!rows.length) section.append(element('p', propertyId ? 'No requirements in this group.' : 'No properties in this group.', 'eli-empty'));
                const cards = element('div');
                section.append(cards);
                this.paginate(section, rows.length, 15, (start, end) => {
                    cards.replaceChildren();
                    for (const match of rows.slice(start, end)) {
                        const card = this.matchCard(match, propertyId ? 'RealEstateRequest' : 'RealEstateProperty');
                        if (propertyId && match.eligible && this.getAcl().checkScope('Opportunity', 'create')) {
                            this.addMatchConversion(card, match.id, propertyId);
                        }
                        if (requirementId && match.eligible) {
                            const choice = element('input');
                            choice.checked = selected.has(match.id);
                            choice.type = 'checkbox';
                            choice.setAttribute('aria-label', 'Select ' + match.name + ' for PDF packet');
                            const choiceLabel = element('label', null, 'eli-packet-choice');
                            choiceLabel.append(choice, document.createTextNode(' Include in packet'));
                            choice.onchange = () => {
                                if (choice.checked && selected.size >= 10) {
                                    choice.checked = false;
                                    this.notice('Select at most ten properties.', true);
                                    return;
                                }
                                if (choice.checked) selected.add(match.id);
                                else selected.delete(match.id);
                                packet.disabled = selected.size === 0;
                            };
                            card.querySelector('.eli-match-header').append(choiceLabel);
                            if (this.getAcl().checkScope('Opportunity', 'create')) {
                                this.addMatchConversion(card, requirementId, match.id);
                            }
                        }
                        cards.append(card);
                    }
                });
                sections.push(section);
                output.append(section);
            }
        }

        addMatchConversion(card, requirementId, propertyId) {
            const feedback = element('div');
            feedback.setAttribute('role', 'status');
            const openDeal = deal => {
                const message = deal.replayed ? 'This opportunity already exists.' : 'Opportunity created.';
                const link = element('a', 'Open opportunity', 'btn btn-default');
                link.href = '#Opportunity/view/' + encodeURIComponent(deal.id);
                create.replaceWith(link);
                feedback.replaceChildren(element('p', message));
                Espo.Ui.notify(message, 'success');
            };
            const create = this.button('Create opportunity', async () => {
                const result = await this.get('convert-defaults', {id: requirementId, propertyId});
                if (result.id) {
                    openDeal(result);
                    return;
                }
                const attrs = result.attributes;
                if (result.needsParty) {
                    create.classList.add('hidden');
                    this.matchPartyPicker(feedback, attrs.requestName, result.partyOptions, (party, label) => {
                        if (party.type === 'Contact') attrs.contactName = label;
                        else attrs.accountName = label;
                        showForm(attrs, party);
                    }, close);
                    return;
                }
                showForm(attrs);
            }, true, feedback);
            const close = () => {
                feedback.replaceChildren();
                create.classList.remove('hidden');
                create.focus();
            };
            const showForm = (attrs, party) => {
                const form = element('form', null, 'eli-card');
                form.append(element('h4', 'New opportunity'));
                const name = this.field(form, 'Name');
                name.value = attrs.name;
                name.required = true;
                name.maxLength = 255;
                const details = element('dl');
                for (const [label, key] of [['Requirement', 'requestName'], ['Property', 'propertyName'],
                    ['Contact', 'contactName'], ['Company', 'accountName'], ['Pipeline', 'eliPipeline'],
                    ['Stage', 'eliStage'], ['Assigned User', 'assignedUserName']]) {
                    if (attrs[key]) details.append(element('dt', label), element('dd', attrs[key]));
                }
                const error = element('p');
                error.setAttribute('role', 'alert');
                const save = element('button', 'Save opportunity', 'btn btn-primary');
                save.type = 'submit';
                const cancel = this.button('Cancel', close);
                form.onsubmit = async event => {
                    event.preventDefault();
                    if (save.disabled) return;
                    save.disabled = cancel.disabled = true;
                    error.textContent = '';
                    try {
                        const result = await confirmDuplicates(confirmed => this.post('convert', {
                            requirementId, propertyId, name: name.value.trim(),
                            party: party && {...party, confirmDuplicate: confirmed[party.type] === true},
                        }));
                        if (result) openDeal(result);
                    } catch (failure) {
                        error.textContent = this.errorMessage(failure);
                    } finally {
                        save.disabled = cancel.disabled = false;
                    }
                };
                form.append(details, error, save, cancel);
                feedback.replaceChildren(form);
                create.classList.add('hidden');
                name.focus();
            };
            card.querySelector('.eli-match-header').append(create);
            card.append(feedback);
        }

        matchPartyPicker(output, requirementName, options, next, cancel) {
            const panel = element('section', null, 'eli-card');
            panel.append(element('h4', 'Link a Contact or Company'),
                element('p', 'Choose an exact record or enter a new name. The link is saved with the opportunity.'));
            if (!options.length) {
                panel.append(element('p', 'No contact or company link can be changed with your current access.'),
                    this.button('Cancel', cancel));
                output.replaceChildren(panel);
                return;
            }
            const labels = {Contact: 'Contact', Account: 'Company'};
            if (options.some(option => option.replace)) {
                panel.append(element('p', 'An existing link is unreadable. You can replace it or choose the other record type when available.'));
            }
            const scope = this.field(panel, 'Record type', 'select');
            for (const option of options) {
                scope.add(new Option(option.replace ? 'Replace unreadable ' + labels[option.type] : labels[option.type], option.type));
            }
            const search = this.field(panel, 'Search existing records');
            search.value = (requirementName || '').replace(/\s+\d[\d,]*(?:\s*[-–—]\s*\d[\d,]*)?\s*(?:k\b|s[qf]\b|sq\s*ft\b).*$/i, '').trim();
            search.maxLength = 255;
            const list = this.field(panel, 'Existing record', 'select');
            const name = this.field(panel, 'Or create a new record with this exact name');
            name.maxLength = 100;
            const contactDetails = element('div');
            const contactFields = Object.fromEntries([['emailAddress', 'New contact email (optional)'],
                ['phoneNumber', 'New contact phone (optional)']]
                .filter(([field]) => this.getAcl().checkField('Contact', field, 'edit'))
                .map(([field, label]) => [field, this.field(contactDetails, label)]));
            const showContactDetails = () => {
                contactDetails.hidden = scope.value !== 'Contact' || !name.value.trim();
            };
            panel.append(contactDetails);
            const caches = new Map();
            let generation = 0;
            const load = async () => {
                const turn = ++generation;
                const type = scope.value;
                list.replaceChildren(new Option('Choose a record', ''));
                try {
                    if (!caches.has(type)) caches.set(type, await this.get('choices', {scope: type}));
                    if (turn !== generation) return;
                    const terms = search.value.toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
                    for (const row of caches.get(type)) {
                        const label = [row.name, row.company].filter(Boolean).join(' · ');
                        if (terms.every(term => label.toLowerCase().includes(term))) list.add(new Option(label, row.id));
                    }
                    status.textContent = list.options.length === 1 ? 'No records match. Try just the contact or company name.' : '';
                } catch (error) {
                    if (turn === generation) status.textContent = this.errorMessage(error);
                }
            };
            const status = element('p');
            status.setAttribute('role', 'alert');
            scope.onchange = () => { showContactDetails(); load(); };
            search.oninput = load;
            name.oninput = showContactDetails;
            showContactDetails();
            panel.append(status, this.button('Confirm and continue', () => {
                const id = list.value;
                const text = name.value.trim();
                if (Boolean(id) === Boolean(text)) {
                    status.textContent = 'Choose one existing record or enter one exact new name.';
                    return;
                }
                const replace = options.find(option => option.type === scope.value).replace;
                if (replace && !window.confirm(`Replace the unreadable ${labels[scope.value]} link when saving the opportunity?`)) return;
                const channels = !id && scope.value === 'Contact' ? Object.fromEntries(
                    Object.entries(contactFields).map(([field, input]) => [field, input.value.trim()])) : {};
                next({type: scope.value, id, name: text, confirmReplace: replace, ...channels},
                    id ? list.selectedOptions[0].textContent : text);
            }, true), this.button('Cancel', cancel));
            output.replaceChildren(panel);
            load();
            search.focus();
        }

        matchCard(match, scope = 'RealEstateProperty') {
            const card = element('article', null, 'eli-card eli-match-card');
            const title = element('a', match.name);
            title.href = `#${scope}/view/${encodeURIComponent(match.id)}`;
            const heading = element('h3');
            heading.append(title);
            const header = element('div', null, 'eli-match-header');
            header.append(element('span', match.rank ? String(match.rank).padStart(2, '0') : '—', 'eli-chip eli-match-rank'), heading);
            card.append(header);
            const prices = (match.prices || []).map(({amount, basis}) =>
                new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'}).format(amount) +
                ({'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr', 'USD/SF': '/SF', 'USD total': ' total'}[basis] || ' · basis missing'));
            const sf = new Intl.NumberFormat('en-US');
            const formatEvidence = reason => reason.replace(/\b\d{4,}(?=\s+SF\b|\s+to\s+\d+\s+SF\b)/g,
                number => sf.format(Number(number)));
            card.append(element('p', [
                match.availableSf == null ? 'Available SF: —' : `${sf.format(match.availableSf)} SF available`,
                [match.street, match.town, match.state].filter(Boolean).join(', ') || 'Address missing',
                match.buildingArea,
                match.offering || 'Offering: Missing',
                match.status || 'Status: Missing',
                `Clear height: ${match.clearHeight == null ? '—' : `${match.clearHeight} ft`}`,
                prices.join(' · ') || 'Price: Not entered',
            ].filter(Boolean).join(' · '), 'eli-match-specs'));
            const headlineReasons = match.eligible ? match.passed : [...match.failed, ...match.missing];
            if (headlineReasons.length) {
                card.append(element('p', headlineReasons.slice(0, 3).map(formatEvidence).join(' '), 'eli-match-specs'));
            }
            card.append(element('p', match.eligible ? 'Next: review the property or create an opportunity in the requirement matcher.' :
                match.failed.length ? 'Next: review failed criteria before reconsidering.' : 'Next: verify missing information on the property.'));
            const reasonsBox = element('details', null, 'eli-match-reasons');
            reasonsBox.append(element('summary', 'Why this result'));
            reasonsBox.open = !match.eligible;
            for (const [label, reasons] of [['Pass', match.passed], ['Failed', match.failed], ['Needs information', match.missing], ['Review', match.warnings]]) {
                if (!reasons.length) continue;
                const list = element('ul');
                for (const reason of reasons) list.append(element('li', formatEvidence(reason)));
                reasonsBox.append(element('strong', label), list);
            }
            card.append(reasonsBox);
            return card;
        }

        async leaseFollowUp(parent) {
            parent.append(this.pageHeading('Workspace / Leases', 'Lease follow-up',
                'Upcoming expiries within eight months. Drafts wait in the Approval Queue and never send.'));
            const missing = this.card('No recipient — needs tenant contact');
            const rows = await this.get('lease-missing-recipients');
            if (!rows.length) missing.append(element('p', 'No leases in this window need a tenant contact.'));
            for (const row of rows) {
                const link = element('a', row.property);
                link.href = '#EliLease/view/' + row.id;
                const details = element('p', `${row.tenant || 'Tenant missing'} · Expires ${row.expiry}`);
                const article = element('article');
                article.append(link, details);
                missing.append(article);
            }
            parent.append(missing);

            const card = this.card('Lease spreadsheet preview');
            card.append(element('p', 'Choose a UTF-8 CSV export. Use YYYY-MM-DD for dates. The preview creates no CRM records.'));
            const file = this.field(card, 'Lease spreadsheet (CSV)');
            file.type = 'file';
            file.accept = '.csv,text/csv';
            const output = element('div');
            output.setAttribute('aria-live', 'polite');
            const labels = {
                address: 'Property address', tenant: 'Tenant', contact: 'Tenant contact name',
                email: 'Tenant email', expiry: 'Lease expiry date', squareFeet: 'Square footage',
            };
            card.append(this.button('Preview spreadsheet', async () => {
                output.replaceChildren();
                if (!file.files[0]) throw new Error('Choose a CSV file first.');
                if (file.files[0].size > 1024 * 1024) throw new Error('Choose a CSV file no larger than 1 MB.');
                const preview = await this.post('lease-preview', {csv: await file.files[0].text()});
                output.append(element('h3', `${preview.rowCount} rows · ${preview.duplicateCount} duplicates`));
                const mapping = element('dl');
                for (const [field, label] of Object.entries(labels)) {
                    mapping.append(element('dt', label), element('dd', preview.mapping[field] || 'Unmapped'));
                }
                output.append(mapping);
                for (const row of preview.rows) {
                    const entry = element('article', null, 'eli-card');
                    entry.append(element('h4', `Row ${row.row} · ${row.values.address || 'Address missing'}`));
                    for (const [field, label] of Object.entries(labels)) {
                        if (field !== 'address' && row.values[field]) entry.append(element('p', `${label}: ${row.values[field]}`));
                    }
                    const issues = [...row.flags];
                    if (row.duplicateOf !== null) issues.push(`Duplicate of row ${row.duplicateOf}`);
                    if (issues.length) entry.append(element('p', issues.join(' · ')));
                    output.append(entry);
                }
            }, true), output);
            parent.append(card);
        }

        async queue(parent) {
            const summary = await this.get('summary');
            parent.append(this.pageHeading('Workspace / Approval', 'Approval Queue', `Approver: ${summary.approverName || 'Not configured'}`));
            const guardrails = element('div', null, 'eli-approval-guard');
            guardrails.append(element('span', 'Dry run', 'eli-chip'), element('span', 'SMS off', 'eli-chip'),
                element('p', 'Approval records a decision only. No email, SMS, or calendar invite is sent.'));
            if (!summary.approver) {
                if (summary.fixtureCount !== null && summary.approverName) {
                    guardrails.append(element('p', `Read-only as Admin. Sign in as ${summary.approverName} to edit or decide on drafts.`),
                        this.button('Sign out to switch accounts', () => this.getRouter().logout()));
                } else {
                    guardrails.append(element('p', summary.fixtureCount !== null
                        ? 'Read-only. Configure an approver for this fixture before reviewing drafts.'
                        : 'Read-only. Request approval from Listing inquiry.'));
                }
            }
            parent.append(guardrails);
            const records = await this.get('queue');
            const drafts = this.options.recordId ? records.filter(draft => draft.id === this.options.recordId) : records;
            if (this.options.recordId) {
                parent.append(this.button('Show all drafts', () => {
                    this.options.recordId = null;
                    return this.openPanel('queue');
                }));
            }
            drafts.sort((a, b) => Number(b.status === 'Pending review') - Number(a.status === 'Pending review'));
            if (!drafts.length) parent.append(element('p', 'There are no drafts to review.'));
            for (const draft of drafts) {
                const card = this.card(draft.property);
                card.classList.add('eli-draft-card');
                const meta = element('div', null, 'eli-draft-meta');
                meta.append(element('span', draft.status, 'eli-chip'), element('span', `Revision ${draft.revision}`));
                card.prepend(meta);
                if (draft.recipient) card.append(element('p', `To: ${draft.recipient}`));
                card.append(element('p', `${draft.sourceLabel || 'Inquiry'}: ${draft.inquiry}`));
                if (draft.recordMail) {
                    const files = draft.recordMail.attachments;
                    if (files.length) card.append(element('p', 'Attachments: ' + files.join(', ')));
                    const timeline = element('a', 'Open record email timeline', 'btn btn-default');
                    timeline.href = '#EliConnectors/email/scope=' + encodeURIComponent(draft.recordMail.scope) +
                        '&id=' + encodeURIComponent(draft.recordMail.id);
                    card.append(timeline);
                    if (draft.recordMail.simulated) card.append(element('p', 'Simulated delivery only. No email was sent.'));
                }
                const subject = this.field(card, 'Subject');
                subject.value = draft.subject;
                subject.readOnly = !summary.approver || !!draft.recordMail?.simulated;
                const body = this.field(card, 'Draft', 'textarea');
                body.value = draft.body;
                body.rows = 5;
                body.readOnly = !summary.approver || !!draft.recordMail?.simulated;
                const actions = element('div', null, 'eli-actions');
                for (const [label, decision] of [['Save edit', 'Edit'], ['Reject', 'Reject'], ['Approve dry run', 'Approve']]) {
                    if (!summary.approver || draft.recordMail?.simulated) break;
                    if (decision !== 'Edit' && draft.status !== 'Pending review') continue;
                    actions.append(this.button(label, async () => {
                        if (decision !== 'Edit' && (subject.value !== draft.subject || body.value !== draft.body)) {
                            throw new Error('Save your edit before deciding on this revision.');
                        }
                        const updated = await this.post('decision', {
                            id: draft.id, revision: draft.revision, decision, subject: subject.value, body: body.value,
                        });
                        await this.openPanel('queue');
                        this.notice(updated.status + ' — no message sent.');
                    }, decision === 'Approve'));
                }
                card.append(actions);
                parent.append(card);
            }
        }

        async reports(parent) {
            const {canViewOperations} = await this.get('summary');
            if (!canViewOperations) {
                parent.append(element('p', 'Reports are unavailable for your role.', 'alert alert-warning'));
                return;
            }
            const card = element('div', null, 'eli-card eli-panel-controls');
            const kind = this.field(card, 'Report type', 'select');
            const kinds = {
                property: ['Client property spec sheet', 'RealEstateProperty'], shortlist: ['Requirement shortlist', 'RealEstateRequest'],
                landlord: ['Landlord activity', 'EliListing'], missing: ['Missing data'], pipeline: ['Pipeline'], commission: ['Internal commission report'],
            };
            for (const [value, [label]] of Object.entries(kinds)) {
                const option = element('option', label);
                option.value = value;
                kind.append(option);
            }
            const record = element('div');
            card.append(record);
            const output = element('div', null, 'eli-report-preview');
            output.setAttribute('aria-live', 'polite');
            const refresh = async () => {
                record.replaceChildren();
                output.replaceChildren();
                const scope = kinds[kind.value][1];
                if (scope) await this.picker(record, 'Record', scope, true);
            };
            kind.onchange = () => refresh().catch(error => this.notice(this.errorMessage(error), true));
            await refresh();
            const preview = this.button('Preview report', async () => {
                const id = record.querySelector('select')?.value ?? '';
                const reportKind = kind.value;
                if (kinds[reportKind][1] && !id) throw new Error('Select a record.');
                output.replaceChildren(element('p', 'Preparing report…'));
                let result;
                try {
                    result = await this.get('report', {kind: reportKind, id});
                } catch (error) {
                    if (kind.value === reportKind) {
                        output.replaceChildren(element('p', this.errorMessage(error), 'alert alert-warning'));
                    }
                    return;
                }
                if (kind.value !== reportKind) return;
                const sheet = this.card(result.title);
                sheet.classList.add('eli-report-sheet');
                if (result.note) sheet.append(element('p', result.note));
                const table = element('table', null, 'table table-striped');
                const header = table.createTHead().insertRow();
                for (const column of result.columns) header.append(element('th', column));
                const tbody = table.createTBody();
                const wrap = element('div', null, 'eli-table');
                wrap.append(table);
                this.paginate(wrap, result.rows.length, 30, (start, end) => {
                    tbody.replaceChildren();
                    for (let rowIndex = start; rowIndex < end; rowIndex++) {
                        const row = result.rows[rowIndex];
                        const tr = tbody.insertRow();
                        for (const [columnIndex, value] of row.entries()) {
                            const cell = tr.insertCell();
                            if (columnIndex === 1 && result.links?.[rowIndex]) {
                                const link = element('a', value);
                                link.href = result.links[rowIndex];
                                cell.append(link);
                            } else {
                                cell.textContent = value;
                            }
                        }
                    }
                });
                const actions = element('div', null, 'eli-actions');
                if (reportKind === 'missing') {
                    actions.append(this.button('Refresh report', () => preview.click()));
                }
                const confirmMissing = () => !result.hasMissing ||
                    window.confirm('This spec sheet has fields marked Not entered. Continue anyway?');
                actions.append(this.button('Download CSV', () => this.download(result)));
                actions.append(this.button('Print / save PDF', () => {
                    if (confirmMissing()) window.print();
                }));
                actions.append(this.button('Download PDF', async () => {
                    if (!confirmMissing()) return;
                    const {pdf} = await this.get('report-pdf', {kind: reportKind, id, confirmMissing: result.hasMissing ? '1' : '0'});
                    const bytes = Uint8Array.from(atob(pdf), character => character.charCodeAt(0));
                    this.downloadFile(result.title, 'pdf', new Blob([bytes], {type: 'application/pdf'}));
                }, true));
                if (!result.rows.length) sheet.append(element('p', 'No records match this report.'));
                sheet.append(wrap, actions);
                const rail = this.card('Review before sharing');
                rail.classList.add('eli-report-rail');
                rail.append(element('p', result.hasMissing ? 'Some specifications are not entered. Verify them before sharing the sheet.' :
                    'Check the preview before printing or downloading.'));
                if (kind.value === 'property') {
                    rail.append(element('p', 'Client-safe preview. Commission, ownership, and internal fields are excluded. The PDF includes client-facing broker contact details when available.'));
                }
                output.replaceChildren(sheet, rail);
            }, true, output);
            card.append(preview);
            parent.append(this.pageHeading('Reports / Spec sheets', 'Reports',
                'Preview and review your report before printing or exporting.'), card, output);
        }

        download(report) {
            const quote = value => {
                let text = String(value ?? '');
                if (/^\s*[=+\-@]/.test(text) && typeof value !== 'number') text = "'" + text;
                return '"' + text.replaceAll('"', '""') + '"';
            };
            const csv = [report.columns, ...report.rows].map(row => row.map(quote).join(',')).join('\r\n');
            this.downloadFile(report.title, 'csv', new Blob([csv], {type: 'text/csv;charset=UTF-8'}));
        }

        downloadFile(title, extension, blob) {
            const url = URL.createObjectURL(blob);
            const link = element('a');
            link.href = url;
            link.download = title.toLowerCase().replaceAll(' ', '-') + '.' + extension;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            if (extension === 'pdf') Espo.Ui.notify(`${title} PDF download started.`, 'success');
        }
    };
});
