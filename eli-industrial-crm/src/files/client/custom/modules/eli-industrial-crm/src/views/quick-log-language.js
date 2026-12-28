define('eli-industrial-crm:views/quick-log-language', ['eli-industrial-crm:views/quick-log-requirement',
    'eli-industrial-crm:views/quick-log-mic', 'eli-industrial-crm:views/duplicate-warning'],
    (requirementSearch, mic, confirmDuplicates) => {
    const endpoint = 'EliWorkspace/quick-log-language-';
    const labels = {contact: 'Person contacted', client: 'Client', company: 'Company', property: 'Property', opportunity: 'Opportunity'};

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(text, action, primary = false) {
        const node = el('button', text, 'btn btn-' + (primary ? 'primary' : 'default'));
        node.type = 'button';
        node.onclick = action;
        return node;
    }

    function field(container, title, value = '', options, type = 'text') {
        const label = el('label', title);
        const input = el(options ? 'select' : type === 'textarea' ? 'textarea' : 'input', null, 'form-control');
        if (options) {
            for (const [key, name] of options) input.add(new Option(name, key));
        } else if (input.tagName === 'INPUT') {
            input.type = type;
            input.placeholder = '—';
        }
        input.value = value || '';
        label.append(input);
        container.append(label);
        return input;
    }

    const options = (items, blank = '—') => [['', blank], ...items.map(item => [item, item])];
    const post = (operation, data) => Espo.Ajax.postRequest(endpoint + operation, data,
        {timeout: operation === 'preview' ? 9500 : 12000, error: xhr => { xhr.errorIsHandled = true; }});
    const contextMessage = 'Add who or what this was about before saving.';
    function quantity(text) {
        const match = /^([\d,]+(?:\.\d+)?)\s*(k\b)?/i.exec(text);
        return match ? String(Number(match[1].replaceAll(',', '')) * (match[2] ? 1000 : 1)) : '';
    }

    return class {
        constructor(container, today, acl) {
            this.acl = acl;
            this.container = container;
            this.today = today;
            const composer = container.querySelector('.ql-composer');
            const examples = composer.querySelector('.ql-examples');
            this.output = el('div', null, 'ql-language-output');
            this.status = el('p', 'Checking AI availability…', 'ql-language-status');
            this.status.setAttribute('role', 'status');
            this.quota = el('p', '', 'ql-language-quota');
            this.inputBox = el('form', null, 'ql-language-compose');
            this.input = field(this.inputBox, 'Type or dictate an activity', '', null, 'textarea');
            this.input.classList.add('ql-language-source');
            this.input.rows = 5;
            this.input.addEventListener('input', () => {
                if (this.output.querySelector('form')) {
                    this.output.replaceChildren();
                    this.status.textContent = 'Text changed. Review again to replace the plan.';
                }
            });
            this.input.maxLength = 1500;
            this.input.placeholder = 'Called a tenant about a property, follow up Monday…';
            this.previewButton = button('Review activity', () => this.parse(), true);
            this.previewButton.setAttribute('aria-keyshortcuts', 'Control+Enter');
            this.inputBox.onsubmit = event => {
                event.preventDefault();
                this.parse();
            };
            this.input.addEventListener('keydown', event => {
                if (event.key !== 'Enter' || !event.ctrlKey || event.isComposing) return;
                event.preventDefault();
                if (!this.previewButton.hidden) this.inputBox.requestSubmit();
            });
            this.disposeMic = mic(this.input, this.inputBox);
            this.inputBox.append(this.previewButton);
            composer.insertBefore(this.status, examples);
            composer.insertBefore(this.quota, examples);
            composer.insertBefore(this.inputBox, examples);
            for (const chip of examples.querySelectorAll('[data-starter]')) {
                chip.onclick = () => {
                    if (this.input.value.trim()) { this.input.focus(); return; }
                    this.input.value = chip.dataset.starter;
                    this.input.dispatchEvent(new Event('input', {bubbles: true}));
                    this.input.focus();
                };
            }
            container.append(this.output);
            Espo.Ajax.getRequest(endpoint + 'status', {}, {timeout: 12000}).then(result => {
                this.updateQuota(result.remaining);
                if (this.status.textContent !== 'Checking AI availability…') return;
                if (!result.available) return this.showOffline(result.message, result.remaining === 0);
                this.status.textContent = '';
            }).catch(() => {
                if (this.status.textContent === 'Checking AI availability…') this.showOffline();
            });
        }

        updateQuota(remaining) {
            if (!Number.isInteger(remaining)) return;
            this.quota.textContent = `${remaining} AI logs remaining today (estimate).`;
        }

        showOffline(reason, atCap = false) {
            this.status.textContent = (reason || 'The CRM did not return an AI review.') + ' Use manual Quick Log below.';
            this.previewButton.hidden = false;
            const details = this.container.closest('.eli-quick-log')?.querySelector('.ql-manual');
            const manual = details?.querySelector('textarea[name=notes]');
            if (manual) {
                const useManual = button('Use text in manual Quick Log', () => {
                    details.open = true;
                    if (this.input.value && !manual.value.includes(this.input.value)) {
                        manual.value = [manual.value, this.input.value].filter(Boolean).join('\n');
                    }
                    manual.dispatchEvent(new Event('input', {bubbles: true}));
                    manual.focus();
                    manual.scrollIntoView({block: 'center'});
                });
                this.status.append(' ', useManual);
            }
        }

        async parse() {
            if (this.previewButton.disabled || this.previewButton.hidden) return;
            if (!this.input.value.trim()) {
                this.status.textContent = 'Enter a short activity sentence to review.';
                this.input.focus();
                return;
            }
            await this.run(this.previewButton, async () => {
                const original = this.input.value;
                this.output.replaceChildren();
                const spinner = el('span', '', 'fas fa-spinner fa-spin');
                spinner.setAttribute('aria-hidden', 'true');
                this.status.replaceChildren(spinner, ' Reviewing your activity…');
                this.previewButton.textContent = 'Parsing…';
                let preview;
                try {
                    preview = await post('preview', {original, today: this.today()});
                } catch (error) {
                    const reason = error?.status === 403 ? 'Your role cannot review this activity.' :
                        error?.status === 400 ? 'The CRM rejected the activity text. Check the input and try again.' :
                            'The review failed or timed out. Your text is still here. Retry review or use manual entry.';
                    this.previewButton.textContent = 'Retry review';
                    this.showOffline(reason);
                    return;
                }
                if (this.input.value !== original) {
                    this.previewButton.textContent = 'Review activity';
                    this.status.textContent = 'Text changed. Review the updated activity.';
                    return;
                }
                this.updateQuota(preview.remaining);
                if (!preview.available) {
                    this.previewButton.textContent = 'Retry review';
                    return this.showOffline(preview.message, preview.remaining === 0);
                }
                this.previewButton.textContent = 'Review activity';
                this.status.textContent = '';
                if (preview.remaining === 0) this.showOffline('No AI logs remaining within today’s limits.', true);
                this.render({original, ...preview});
                this.output.querySelector('h3')?.focus();
            });
        }

        async run(control, action) {
            control.disabled = true;
            if (!this.previewButton.hidden) this.status.textContent = '';
            try {
                await action();
            } catch (error) {
                this.status.textContent = 'Quick Log could not finish. Your text is still here. Try Review activity again or use the manual form below.';
                this.status.scrollIntoView({block: 'nearest'});
            } finally {
                control.disabled = false;
            }
        }

        render(preview, saved = null) {
            const original = saved?.originalWording ?? preview?.original;
            const facts = preview?.facts ?? {};
            const roles = {...labels, contact: facts.role === 'Broker' ? 'Listing broker' : labels.contact};
            const form = el('form', null, 'ql-language-preview');
            const error = el('p');
            error.setAttribute('role', 'status');
            const heading = el('h3', saved ? 'Edit saved activity' : 'Here’s what I’ll do');
            heading.tabIndex = -1;
            form.append(heading, el('p', 'Review the destinations and fields below. Changes are saved only when you click Save activity.'), error);
            const pair = el('div', null, 'ql-language-grid');
            const confirmation = el('ul', '', 'ql-review-destinations');
            confirmation.setAttribute('aria-live', 'polite');
            const summary = el('p', '', 'ql-not-found-summary');
            summary.setAttribute('role', 'status');
            const details = el('details');
            details.open = true;
            details.append(el('summary', 'Edit activity and destinations'), pair);
            const propertyChanges = el('div', null, 'ql-proposed-property-changes');
            form.append(summary, confirmation, propertyChanges, details);
            const activityFields = el('div', null, 'ql-language-grid');
            details.append(activityFields);
            const date = field(activityFields, 'Date', saved?.loggedOn ?? facts.date, null, 'date');
            const type = field(activityFields, 'Activity type', saved?.communicationType ?? facts.type,
                ['Call', 'Email', 'Showing', 'Text', 'Note'].map(v => [v, v]));
            const interest = field(activityFields, 'Interest', saved?.interestStatus ?? facts.interest,
                options(['Interested', 'Not Interested', 'Under Consideration']));
            const followUp = field(activityFields, 'Follow-up date', saved?.followUpOn ?? facts.followUp, null, 'date');
            const selectors = {};
            const linkRows = {};
            const resetOptions = (select, choices, selected, blank = 'None') => {
                select.replaceChildren(new Option(blank, ''), ...choices.map(row =>
                    new Option([row.name, row.company, row.address, row.buildingArea, row.stage,
                        row.lastContact ? 'Last contacted ' + row.lastContact : ['contact', 'client'].includes(select.dataset.kind) ? 'No recent contact shown' : ''].filter(Boolean).join(' · '), row.id)));
                select.value = selected || '';
            };
            for (const kind of ['contact', 'client', 'company', 'property']) {
                const link = preview?.links?.[kind];
                const current = saved?.links?.[kind];
                const box = el('div', null, 'ql-language-link');
                box.dataset.linkKind = kind;
                pair.append(box);
                const unresolved = preview?.unresolved?.includes(kind);
                const initial = unresolved ? 'Choose a record or leave unlinked' : 'No link';
                const select = selectors[kind] = field(box, roles[kind], '', [['', initial]]);
                select.dataset.kind = kind;
                resetOptions(select, current ? [current] : link?.choices ?? [], current?.id ?? link?.selected, initial);
                if (unresolved) select.add(new Option('Leave unlinked', '__none'));
                const hint = el('small', link?.state === 'ambiguous' ? 'Which ' + link.query + '? Compare company and last contacted, then choose.' :
                    link?.state === 'none' ? ({contact: 'Person', client: 'Client', company: 'Company', property: 'Property'})[kind] + ' not found —' :
                        !current && link?.state === 'blank' ? 'No reference stated.' : '');
                box.append(hint);
                const searchOptions = el('details', null, 'ql-link-search');
                searchOptions.append(el('summary', 'Search another record'));
                box.append(searchOptions);
                const search = field(searchOptions, 'Search ' + roles[kind].toLowerCase(), link?.query, null, 'search');
                if (!saved && link?.state !== 'certain') {
                    const actions = el('div', null, 'ql-link-actions');
                    const existing = button('Link existing', () => {
                        linkRows[kind]?.stopCreating?.();
                        searchOptions.open = true;
                        search.focus();
                        if (search.value) search.dispatchEvent(new Event('input', {bubbles: true}));
                    });
                    box.insertBefore(actions, searchOptions);
                    actions.append(hint, existing);
                    searchOptions.querySelector('summary').hidden = true;
                    linkRows[kind] = {box, actions, existing, searchOptions};
                }
                let generation = 0;
                let timer;
                search.oninput = () => {
                    clearTimeout(timer);
                    const query = search.value.trim();
                    const turn = ++generation;
                    timer = setTimeout(async () => {
                        if (!query) return;
                        try {
                            const choices = await Espo.Ajax.getRequest('EliWorkspace/quick-log-search', {kind, q: query});
                            if (turn !== generation || !search.isConnected) return;
                            const current = select.selectedOptions[0];
                            if (current?.value && current.value !== '__none' && !choices.some(row => row.id === current.value)) {
                                choices.unshift({id: current.value, name: current.textContent});
                            }
                            const previous = select.value;
                            resetOptions(select, choices, previous, initial);
                            if (unresolved) {
                                select.add(new Option('Leave unlinked', '__none'));
                                if (previous === '__none') select.value = previous;
                            }
                            hint.textContent = choices.length ? 'Select a CRM record.' : 'No matching record.';
                        } catch {
                            hint.textContent = 'Search unavailable.';
                        }
                    }, 200);
                };
            }
            const opportunity = field(pair, 'Opportunity', '', [['', 'None']]);
            const requirement = field(pair, 'Requirement', '', [['', 'None']]);
            const clearRequirementSearch = requirementSearch(requirement);
            const notes = field(details, 'Activity notes', saved?.notes ?? (facts.pros || facts.cons ? '' : original), null, 'textarea');
            const pros = facts.pros ? field(details, 'Pros (dated note)', facts.pros, null, 'textarea') : null;
            const cons = facts.cons ? field(details, 'Cons (dated note)', facts.cons, null, 'textarea') : null;
            notes.rows = 3;
            const effects = el('div', null, 'ql-language-effects');
            details.append(effects);
            const effect = (title, on, destination = effects) => {
                const section = el('div', null, 'ql-effect');
                const label = el('label', null, 'ql-effect-toggle');
                const check = el('input');
                check.type = 'checkbox';
                check.checked = on;
                label.append(check, document.createTextNode(title));
                const fields = el('div', null, 'ql-language-grid');
                fields.hidden = !on;
                check.onchange = () => { fields.hidden = !check.checked; updateSave(); };
                section.append(label, fields);
                destination.append(section);
                return {check, fields};
            };
            const changes = {};
            const addNew = (kind, key, title, scope, definition) => {
                const row = linkRows[kind];
                if (!row || !this.acl.checkScope(scope, 'create')) return;
                const draft = el('fieldset', null, 'ql-language-grid ql-inline-create');
                draft.hidden = true;
                draft.append(el('legend', title), el('p', 'This record is created only when you save the activity.'));
                const inputs = Object.fromEntries(definition.map(([name, label, value, choices]) =>
                    [name, field(draft, label, value, choices)]));
                const add = button('Add new', () => {
                    row.searchOptions.open = false;
                    selectors[kind].value = '';
                    draft.hidden = false;
                    add.setAttribute('aria-expanded', 'true');
                    selectors[kind].dispatchEvent(new Event('change', {bubbles: true}));
                    Object.values(inputs)[0].focus();
                    updateSave();
                }, true);
                add.setAttribute('aria-expanded', 'false');
                const stop = row.stopCreating = () => {
                    draft.hidden = true;
                    add.setAttribute('aria-expanded', 'false');
                    updateSave();
                };
                draft.append(button('Cancel add new', stop));
                row.actions.insertBefore(add, row.existing);
                row.box.append(draft);
                selectors[kind].addEventListener('change', () => { if (selectors[kind].value) stop(); });
                changes[key] = () => draft.hidden ? null : Object.fromEntries(
                    Object.entries(inputs).map(([name, input]) => [name, input.value]));
            };
            const make = (key, title, on, definition) => {
                const item = effect(title, on);
                const inputs = Object.fromEntries(definition.map(([name, label, value, choices]) =>
                    [name, field(item.fields, label, value, choices)]));
                changes[key] = () => item.check.checked ? Object.fromEntries(
                    Object.entries(inputs).map(([name, value]) => [name, value.value])) : null;
                return item;
            };
            let statusLabel, statusChoice, areaChange, areaLabel, areaValue, areaCurrent;
            if (!saved) {
                if (facts.change === 'status') {
                    const change = effect('Change Property status', false, propertyChanges);
                    statusLabel = el('p', 'Select a Property to check its current status.');
                    change.fields.before(statusLabel);
                    statusChoice = field(change.fields, 'New status', '', options(['Leased', 'Off Market'], 'Choose a status'));
                    changes.status = () => change.check.checked ? {value: statusChoice.value} : null;
                }
                if (facts.availableSf && this.acl.checkField('RealEstateProperty', 'eliAvailableSf', 'edit')) {
                    areaChange = effect('Update Property available SF', false, propertyChanges);
                    areaLabel = el('p', 'Select a Property to check available SF.');
                    areaChange.fields.before(areaLabel);
                    areaLabel.className = 'ql-proposed-value';
                    areaValue = field(areaChange.fields, 'New available SF', String(facts.availableSf), null, 'number');
                    areaValue.min = 1;
                    areaValue.max = 20000000;
                    changes.availableSfChange = () => areaChange.check.checked ?
                        {current: areaCurrent, value: areaValue.value} : null;
                }
                for (const [kind, key, title, role] of [['contact', 'newContact', 'Create person contacted', facts.role || 'Prospect'],
                    ['client', 'newClient', 'Create client', 'Prospect']]) {
                    if (!this.acl.checkScope('Contact', 'create')) continue;
                    const name = preview.links[kind]?.query || '';
                    const parts = name.trim().split(/\s+/);
                    const last = parts.pop();
                    addNew(kind, key, title, 'Contact', [
                        ['firstName', 'First name', parts.join(' ')], ['lastName', 'Last name', last],
                        ['role', 'Contact Type', role, options(['Prospect', 'Tenant', 'Landlord', 'Broker'], 'Choose a type')],
                        ...(kind === 'client' && this.acl.checkField('Contact', 'account', 'edit') ?
                            [['company', 'Client company', facts.clientCompany || '']] : []),
                        ...[['emailAddress', 'Email (optional)'], ['phoneNumber', 'Phone (optional)']]
                            .filter(([name]) => this.acl.checkField('Contact', name, 'edit')),
                    ]);
                }
                addNew('company', 'newCompany', 'Create a Company', 'Account', [['name', 'Company name', preview.links.company.query]]);
                const sizes = [
                    ['size', 'Square footage', quantity(facts.size)], ['docks', 'Loading docks', quantity(facts.docks)],
                    ['ceiling', 'Clear height', quantity(facts.ceiling)], ['driveIns', 'Drive-ins', quantity(facts.driveIns)],
                ];
                const deal = /\b(?:sale|buy|purchase)\b/i.test(facts.dealType) ? 'Sale' :
                    /\b(?:lease|rent)\b/i.test(facts.dealType) ? 'Lease' : '';
                const price = facts.price ?? '';
                const basis = /(?:\/|per\s+)sf(?:\/|\s+per\s+)y(?:ear|r)/i.test(price) ? 'USD/SF/year' :
                    /(?:\/month|per month)/i.test(price) ? 'USD/month' :
                        /(?:\/year|per year)/i.test(price) ? 'USD/year' :
                            /(?:\/sf|per sf)/i.test(price) ? 'USD/SF' : /\btotal\b/i.test(price) ? 'USD total' : '';
                addNew('property', 'newProperty', 'Create a Property', 'RealEstateProperty', [
                    ['street', 'Street address', facts.street || facts.property], ['town', 'Town', facts.town],
                    ['state', 'State', facts.state], ['zip', 'ZIP', facts.zip], ['dealType', 'Deal type', deal, options(['Sale', 'Lease', 'Both'])],
                    ['status', 'Status', facts.propertyStatus || '', options(['Available', 'Leased', 'Sold', 'Off Market'])], ...sizes,
                    ['price', 'Asking price', quantity(price.replace(/^\$/, ''))],
                    ['priceBasis', 'Price basis', basis, options(['USD total', 'USD/SF', 'USD/SF/year', 'USD/month', 'USD/year'])],
                ]);
                if (facts.change === 'requirement') make('requirement', 'Create a Requirement', false, [
                    ['name', 'Requirement name'], ['town', 'Town', facts.town],
                    ['dealType', 'Deal type', deal === 'Sale' ? 'Buy' : deal, options(['Buy', 'Lease'])], ...sizes,
                ]);
                const task = effect('Create a follow-up Task', !!facts.followUp);
                task.fields.append(el('p', 'Uses the follow-up date above.'));
                const taskTitle = field(task.fields, 'Task title (optional)');
                taskTitle.maxLength = 150;
                changes.followUpTitle = () => taskTitle.value;
                changes.task = () => task.check.checked;
                task.check.onchange = () => { task.fields.hidden = !task.check.checked; if (!task.check.checked) followUp.value = ''; updateSave(); };
            }
            const selected = kind => selectors[kind].value === '__none' ? '' : selectors[kind].value;
            const creates = {contact: 'newContact', client: 'newClient', company: 'newCompany', property: 'newProperty'};
            const unresolvedKinds = () => (preview?.unresolved || []).filter(kind =>
                !selectors[kind].value && !changes[creates[kind]]?.());
            const updateSave = () => {
                const unresolved = unresolvedKinds();
                const missing = unresolved.filter(kind => preview?.links?.[kind]?.state === 'none')
                    .map(kind => kind === 'contact' ? 'Person' : labels[kind]);
                summary.hidden = !missing.length;
                summary.textContent = missing.length ? `Not found: ${missing.join(', ')}. Add new or link an existing record below.` : '';
                save.disabled = contextPending || unresolved.length > 0 || this.saving === true;
                unlinked.disabled = save.disabled;
                gate.textContent = unresolved.length ? 'Choose, create, or leave unlinked: ' +
                    unresolved.map(kind => roles[kind]).join(', ') + '.' : '';
                const lines = Object.keys(selectors).filter(kind => selected(kind)).map(kind =>
                    roles[kind] + ': ' + selectors[kind].selectedOptions[0].textContent.split(' · Last contacted')[0]);
                for (const [label, select] of [['Opportunity', opportunity], ['Requirement', requirement]]) {
                    if (select.value && select.value !== '__none') lines.push(label + ': ' + select.selectedOptions[0].textContent);
                }
                if (lines.length) lines.unshift(type.value + ' and notes will appear under:');
                for (const [kind, key] of Object.entries(creates)) {
                    const draft = changes[key]?.();
                    if (draft) lines.push('Create ' + roles[kind].toLowerCase() + ': ' +
                        (draft.name || draft.street || [draft.firstName, draft.lastName].filter(Boolean).join(' ') || 'name not entered'));
                }
                if (changes.task?.() && followUp.value) lines.push('Follow-up task due ' + followUp.value);
                confirmation.replaceChildren(...lines.map(text => el('li', text)));
            };
            let generation = 0;
            let contextPending = false;
            const refreshLinks = async (initial = false, keepOpportunity = false) => {
                clearRequirementSearch();
                const turn = ++generation;
                contextPending = true;
                updateSave();
                try {
                    const prior = initial && saved ? saved.opportunityId : keepOpportunity ? opportunity.value : '';
                    const context = await post('context', {contactId: selected('contact'), clientId: selected('client'), propertyId: selected('property'),
                        opportunityId: prior});
                    if (turn !== generation) return;

                    const rows = context.requirements;
                    if (initial && saved?.links?.requirement && !rows.some(row => row.id === saved.requirementId)) {
                        rows.push(saved.links.requirement);
                    }
                    const suggestedRequirement = rows.length === 1 ? rows[0].id : '';
                    for (const [select, rows, id] of [[opportunity, context.opportunities, prior || context.suggestedOpportunityId],
                        [requirement, context.requirements, initial && saved ? saved.requirementId : suggestedRequirement]]) {
                        const choose = rows.length > 0 && !rows.some(row => row.id === id);
                        resetOptions(select, rows, id, choose ? 'Choose a record' : 'None');
                        if (choose) select.add(new Option('None', '__none'));
                        if (id === '__none' && choose) select.value = id;
                    }
                    if (statusLabel) statusLabel.textContent = 'Current status: ' + (context.status || '—');
                    if (areaChange) {
                        areaCurrent = context.availableSf?.current ?? null;
                        areaChange.check.disabled = !context.availableSf;
                        areaLabel.textContent = context.availableSf ?
                            `Available SF: ${areaCurrent == null ? 'Blank' : Number(areaCurrent).toLocaleString()} → ${Number(areaValue.value).toLocaleString()}` :
                            'Select an editable Property to update available SF.';
                    }
                } catch {
                    resetOptions(opportunity, [], '', 'None');
                    resetOptions(requirement, [], '', 'None');
                    if (statusLabel) statusLabel.textContent = 'Current status unavailable.';
                    if (areaChange) { areaChange.check.checked = false; areaChange.fields.hidden = true; areaChange.check.disabled = true; }
                } finally {
                    if (turn === generation) {
                        contextPending = false;
                        updateSave();
                    }
                }
            };
            selectors.contact.onchange = () => refreshLinks();
            selectors.client.onchange = () => refreshLinks();
            selectors.company.onchange = () => updateSave();
            selectors.property.onchange = () => {
                if (areaChange) { areaChange.check.checked = false; areaChange.fields.hidden = true; }
                refreshLinks();
            };
            opportunity.onchange = () => refreshLinks(false, true);
            this.output.replaceChildren(form);
            const save = button(saved ? 'Save changes' : 'Save activity', null, true);
            const unlinked = button('Save without linking', null);
            save.type = unlinked.type = 'submit';
            const gate = el('p');
            gate.setAttribute('role', 'status');
            const cancel = button('Cancel', () => {
                if (this.saving) return;
                if (saved) this.success(saved);
                else {
                    this.output.replaceChildren();
                    this.input.focus();
                }
            });
            form.append(gate, save, unlinked, cancel);
            form.oninput = () => {
                if (areaChange && !areaChange.check.disabled) {
                    areaLabel.textContent = `Available SF: ${areaCurrent == null ? 'Blank' : Number(areaCurrent).toLocaleString()} → ${Number(areaValue.value).toLocaleString()}`;
                }
                updateSave();
            };
            refreshLinks(true);
            form.onsubmit = event => {
                event.preventDefault();
                if (save.disabled || contextPending) return;
                error.textContent = '';
                for (const select of [opportunity, requirement]) {
                    if (!select.value && select.options.length > 2) {
                        error.textContent = 'Choose a related record or explicitly select None.';
                        select.focus();
                        return;
                    }
                }
                const linkValue = select => select.value === '__none' ? '' : select.value;
                const data = {date: date.value, type: type.value, interest: interest.value, followUp: followUp.value,
                    companyForClientOnly: Boolean(facts.clientCompany && !facts.company),
                    notes: notes.value, pros: pros?.value || '', cons: cons?.value || '', clientId: selected('client'), contactId: selected('contact'), companyId: selected('company'),
                    propertyId: selected('property'), opportunityId: linkValue(opportunity), requirementId: linkValue(requirement)};
                if (!saved) {
                    for (const [name, get] of Object.entries(changes)) data[name] = get();
                    if (data.status && !data.status.value) {
                        error.textContent = 'Choose Leased or Off Market, or turn off the status change.';
                        statusChoice.focus();
                        return;
                    }
                    data.status = data.status?.value || '';
                    if (!data.task) data.followUp = '';
                    if ((data.newContact && data.contactId) || (data.newCompany && data.companyId) ||
                        (data.newProperty && data.propertyId) || (data.newClient && data.clientId)) {
                        error.textContent = 'Choose an existing record or create one, then save.';
                        return;
                    }
                }
                const linked = [data.contactId, data.clientId, data.companyId, data.propertyId, data.opportunityId, data.requirementId,
                    data.newContact, data.newClient, data.newCompany, data.newProperty, data.requirement].some(Boolean);
                if (![data.notes, data.pros, data.cons].some(value => value.trim()) || (!linked && event.submitter !== unlinked)) {
                    error.textContent = contextMessage;
                    if (!data.notes.trim()) notes.focus();
                    return;
                }
                if (!linked) {
                    if (!window.confirm('Save this note without linking it to a CRM record?')) return;
                    data.confirmUnlinked = true;
                }
                this.saving = true;
                this.input.readOnly = true;
                this.previewButton.disabled = true;
                cancel.disabled = true;
                updateSave();
                this.run(save, async () => {
                    let result;
                    try {
                        result = saved ? await post('edit', {...data, id: saved.id, revision: saved.revision}) :
                            await confirmDuplicates(confirmed => post('save', {...data, original, key: preview.key,
                                proof: preview.proof, unresolved: preview.unresolved, confirmDuplicates: confirmed,
                                noLink: Object.keys(selectors).filter(kind => selectors[kind].value === '__none')}));
                    } catch (xhr) {
                        error.textContent = xhr?.getResponseHeader?.('X-Status-Reason') || 'Could not save this activity. Try again.';
                        return;
                    }
                    if (!result) return;
                    if (!saved && this.input.value === original) this.input.value = '';
                    this.input.dispatchEvent(new Event('input', {bubbles: true}));
                    this.success(result);
                }).finally(() => {
                    this.saving = false;
                    this.input.readOnly = false;
                    this.previewButton.disabled = false;
                    cancel.disabled = false;
                    updateSave();
                });
            };
        }

        success(saved) {
            const next = el('div', null, 'ql-language-success');
            const names = saved.links || {};
            const text = [saved.communicationType, names.contact?.name || names.company?.name,
                names.property?.name, saved.interestStatus].filter(Boolean).join(' — ');
            next.append(el('strong', saved.undone ? 'Activity undone.' : 'Saved: ' + text));
            if (!saved.undone) {
                const open = el('a', 'Open activity', 'btn btn-default');
                open.href = '#EliQuickActivity/view/' + saved.id;
                const undo = button('Undo', () => this.run(undo, async () => {
                    await post('undo', {id: saved.id, revision: saved.revision});
                    this.success({undone: true});
                }));
                next.append(open, button('Edit', () => this.render(null, saved)), undo);
                if (saved.followUpTask) {
                    const task = el('a', 'Open follow-up task', 'btn btn-default');
                    task.href = '#Task/view/' + encodeURIComponent(saved.followUpTask.id);
                    next.append(task);
                }
            }
            this.output.replaceChildren(next);
            this.input.focus();
        }
    };
});
