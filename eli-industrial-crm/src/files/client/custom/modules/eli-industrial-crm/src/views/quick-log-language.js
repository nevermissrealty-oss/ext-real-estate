define('eli-industrial-crm:views/quick-log-language', ['eli-industrial-crm:views/quick-log-requirement',
    'eli-industrial-crm:views/quick-log-mic', 'eli-industrial-crm:views/duplicate-warning'],
    (requirementSearch, mic, confirmDuplicates) => {
    const endpoint = 'EliWorkspace/quick-log-language-';
    const labels = {contact: 'Contact', company: 'Company', property: 'Property', opportunity: 'Opportunity'};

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
        {timeout: operation === 'preview' ? 26000 : 12000, error: xhr => { xhr.errorIsHandled = true; }});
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
            this.input.rows = 6;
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
            this.quota.textContent = `${remaining} AI logs remaining today (estimate; some reviews use two requests).`;
        }

        showOffline(reason, atCap = false) {
            this.status.textContent = (reason || 'The CRM did not return an AI review.') + ' Use manual Quick Log below.';
            this.previewButton.hidden = atCap;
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
                const spinner = el('span', '', 'fas fa-spinner fa-spin');
                spinner.setAttribute('aria-hidden', 'true');
                this.status.replaceChildren(spinner, ' Parsing…');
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
                this.updateQuota(preview.remaining);
                if (!preview.available) {
                    this.previewButton.textContent = 'Retry review';
                    return this.showOffline(preview.message, preview.remaining === 0);
                }
                this.previewButton.textContent = 'Review activity';
                this.status.textContent = '';
                if (preview.remaining === 0) this.showOffline('No AI logs remaining within today’s limits.', true);
                this.render({original, ...preview});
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
            const original = saved?.originalWording ?? preview.original;
            const facts = preview?.facts ?? {};
            const form = el('form', null, 'ql-language-preview');
            const error = el('p');
            error.setAttribute('role', 'status');
            form.append(el('h3', saved ? 'Edit saved activity' : 'Review activity'),
                el('blockquote', original, 'ql-original'), error);
            const pair = el('div', null, 'ql-language-grid');
            const confirmation = el('p', '', 'ql-compact-summary');
            confirmation.setAttribute('aria-live', 'polite');
            const details = el('details');
            details.open = true;
            details.append(el('summary', 'Edit details'), pair);
            form.append(confirmation, details);
            const date = field(pair, 'Date', saved?.loggedOn ?? facts.date, null, 'date');
            const type = field(pair, 'Activity type', saved?.communicationType ?? facts.type,
                ['Call', 'Email', 'Showing', 'Text', 'Note'].map(v => [v, v]));
            const interest = field(pair, 'Interest', saved?.interestStatus ?? facts.interest,
                options(['Interested', 'Not Interested', 'Under Consideration']));
            const followUp = field(pair, 'Follow-up date', saved?.followUpOn ?? facts.followUp, null, 'date');
            const selectors = {};
            const resetOptions = (select, choices, selected, blank = 'None') => {
                select.replaceChildren(new Option(blank, ''), ...choices.map(row =>
                    new Option([row.name, row.company, row.address, row.buildingArea, row.stage].filter(Boolean).join(' · '), row.id)));
                select.value = selected || '';
            };
            for (const kind of ['contact', 'company', 'property']) {
                const link = preview?.links?.[kind];
                const current = saved?.links?.[kind];
                const box = el('div', null, 'ql-language-link');
                pair.append(box);
                const initial = link?.state === 'ambiguous' ? 'Choose a match or None' : 'None';
                const select = selectors[kind] = field(box, labels[kind], '', [['', initial]]);
                resetOptions(select, current ? [current] : link?.choices ?? [], current?.id ?? link?.selected, initial);
                if (link?.state === 'ambiguous') select.add(new Option('None', '__none'));
                const hint = el('small', link?.state === 'ambiguous' ? 'Multiple or uncertain matches. Choose before saving.' :
                    link?.state === 'none' ? 'No matching record. You can search again or add it below.' :
                        !current && link?.state === 'blank' ? 'No reference stated.' : '');
                box.append(hint);
                const search = field(box, 'Search ' + labels[kind].toLowerCase(), link?.query, null, 'search');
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
                            resetOptions(select, choices, select.value, initial);
                            if (link?.state === 'ambiguous') select.add(new Option('None', '__none'));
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
            const notes = field(details, 'Notes', saved?.notes ?? original, null, 'textarea');
            notes.rows = 3;
            const effects = el('div', null, 'ql-language-effects');
            details.append(effects);
            const effect = (title, on) => {
                const section = el('div', null, 'ql-effect');
                const label = el('label', null, 'ql-effect-toggle');
                const check = el('input');
                check.type = 'checkbox';
                check.checked = on;
                label.append(check, document.createTextNode(title));
                const fields = el('div', null, 'ql-language-grid');
                fields.hidden = !on;
                check.onchange = () => { fields.hidden = !check.checked; };
                section.append(label, fields);
                effects.append(section);
                return {check, fields};
            };
            const changes = {};
            const make = (key, title, on, definition) => {
                const item = effect(title, on);
                const inputs = Object.fromEntries(definition.map(([name, label, value, choices]) =>
                    [name, field(item.fields, label, value, choices)]));
                changes[key] = () => item.check.checked ? Object.fromEntries(
                    Object.entries(inputs).map(([name, value]) => [name, value.value])) : null;
                return item;
            };
            let statusLabel, statusChoice;
            if (!saved) {
                if (facts.change === 'status') {
                    const change = effect('Change Property status', false);
                    statusLabel = el('p', 'Select a Property to check its current status.');
                    change.fields.append(statusLabel);
                    statusChoice = field(change.fields, 'New status', '', options(['Leased', 'Off Market'], 'Choose a status'));
                    changes.status = () => change.check.checked ? {value: statusChoice.value} : null;
                }
                const contactName = preview.links.contact.query;
                make('newContact', 'Create a Contact', false, [
                    ['firstName', 'First name'], ['lastName', 'Contact name', contactName],
                    ['role', 'Contact Type', '', options(['Prospect', 'Tenant', 'Landlord', 'Broker'], 'Choose a type')],
                    ...[['emailAddress', 'Email (optional)'], ['phoneNumber', 'Phone (optional)']]
                        .filter(([name]) => this.acl.checkField('Contact', name, 'edit')),
                ]);
                make('newCompany', 'Create a Company', false, [['name', 'Company name', preview.links.company.query]]);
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
                make('newProperty', 'Create a Property', facts.change === 'listing' && !preview.links.property.selected &&
                    !preview.links.property.choices.length, [
                    ['street', 'Street address', facts.street || facts.property], ['town', 'Town', facts.town],
                    ['state', 'State', facts.state], ['zip', 'ZIP', facts.zip], ['dealType', 'Deal type', deal, options(['Sale', 'Lease', 'Both'])],
                    ['status', 'Status', '', options(['Available'])], ...sizes,
                    ['price', 'Asking price', quantity(price.replace(/^\$/, ''))],
                    ['priceBasis', 'Price basis', basis, options(['USD total', 'USD/SF', 'USD/SF/year', 'USD/month', 'USD/year'])],
                ]);
                if (facts.change === 'requirement') make('requirement', 'Create a Requirement', true, [
                    ['name', 'Requirement name'], ['town', 'Town', facts.town],
                    ['dealType', 'Deal type', deal === 'Sale' ? 'Buy' : deal, options(['Buy', 'Lease'])], ...sizes,
                ]);
                const task = effect('Create a follow-up Task', !!facts.followUp);
                task.fields.append(el('p', 'Uses the follow-up date above.'));
                changes.task = () => task.check.checked;
            }
            const selected = kind => selectors[kind].value === '__none' ? '' : selectors[kind].value;
            let generation = 0;
            let contextPending = false;
            const refreshLinks = async (initial = false, keepOpportunity = false) => {
                clearRequirementSearch();
                const turn = ++generation;
                contextPending = true;
                save.disabled = true;
                try {
                    const prior = initial && saved ? saved.opportunityId : keepOpportunity ? opportunity.value : '';
                    const context = await post('context', {contactId: selected('contact'), propertyId: selected('property'),
                        opportunityId: prior});
                    if (turn !== generation) return;
                    if (context.company && (!initial || !selected('company'))) {
                        resetOptions(selectors.company, [context.company], context.company.id);
                    }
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
                    const refreshSummary = () => {
                        confirmation.textContent = [type.value, ...['contact', 'company', 'property']
                            .filter(kind => selected(kind)).map(kind => selectors[kind].selectedOptions[0]?.textContent),
                            followUp.value ? 'Follow up ' + followUp.value : 'No follow-up date'].filter(Boolean).join(' · ');
                    };
                    details.oninput = refreshSummary;
                    refreshSummary();
                    if (initial && !saved && !facts.change &&
                        !Object.values(preview.links).some(link => ['ambiguous', 'none'].includes(link.state)) &&
                        [opportunity, requirement].every(select => select.value || select.options.length === 1)) {
                        details.open = false;
                    }
                } catch {
                    resetOptions(opportunity, [], '', 'None');
                    resetOptions(requirement, [], '', 'None');
                    if (statusLabel) statusLabel.textContent = 'Current status unavailable.';
                } finally {
                    if (turn === generation) {
                        contextPending = false;
                        save.disabled = false;
                    }
                }
            };
            selectors.contact.onchange = () => refreshLinks();
            selectors.property.onchange = () => refreshLinks(false, true);
            opportunity.onchange = () => refreshLinks(false, true);
            this.output.replaceChildren(form);
            const save = button(saved ? 'Save changes' : 'Save activity', null, true);
            const unlinked = button('Save without linking', null);
            save.type = unlinked.type = 'submit';
            form.append(save, unlinked, button('Cancel', () => saved ? this.success(saved) : this.output.replaceChildren()));
            refreshLinks(true);
            form.onsubmit = event => {
                event.preventDefault();
                if (save.disabled || contextPending) return;
                error.textContent = '';
                for (const kind of ['contact', 'company', 'property']) {
                    if (!saved && preview.links[kind].state === 'ambiguous' && !selectors[kind].value) {
                        error.textContent = 'Choose a ' + labels[kind].toLowerCase() + ' or explicitly select None.';
                        selectors[kind].focus();
                        return;
                    }
                }
                for (const select of [opportunity, requirement]) {
                    if (!select.value && select.options.length > 2) {
                        error.textContent = 'Choose a related record or explicitly select None.';
                        select.focus();
                        return;
                    }
                }
                const linkValue = select => select.value === '__none' ? '' : select.value;
                const data = {date: date.value, type: type.value, interest: interest.value, followUp: followUp.value,
                    notes: notes.value, contactId: selected('contact'), companyId: selected('company'),
                    propertyId: selected('property'), opportunityId: linkValue(opportunity), requirementId: linkValue(requirement)};
                if (!saved) {
                    for (const [name, get] of Object.entries(changes)) data[name] = get();
                    if (data.status && !data.status.value) {
                        error.textContent = 'Choose Leased or Off Market, or turn off the status change.';
                        statusChoice.focus();
                        return;
                    }
                    data.status = data.status?.value || '';
                    if ((data.newContact && data.contactId) || (data.newCompany && data.companyId) ||
                        (data.newProperty && data.propertyId)) {
                        error.textContent = 'Choose an existing record or create one, then save.';
                        return;
                    }
                }
                const linked = [data.contactId, data.companyId, data.propertyId, data.opportunityId, data.requirementId,
                    data.newContact, data.newCompany, data.newProperty, data.requirement].some(Boolean);
                if (!data.notes.trim() || (!linked && event.submitter !== unlinked)) {
                    error.textContent = contextMessage;
                    if (!data.notes.trim()) notes.focus();
                    return;
                }
                if (!linked) {
                    if (!window.confirm('Save this note without linking it to a CRM record?')) return;
                    data.confirmUnlinked = true;
                }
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
