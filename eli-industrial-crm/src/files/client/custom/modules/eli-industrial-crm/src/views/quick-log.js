define('eli-industrial-crm:views/quick-log', ['view', 'eli-industrial-crm:views/quick-log-language',
    'eli-industrial-crm:views/quick-log-requirement', 'eli-industrial-crm:views/meeting-start',
    'eli-industrial-crm:views/duplicate-warning'],
    (View, Language, requirementSearch, startMeeting, confirmDuplicates) => {
    const api = 'EliWorkspace/quick-log-';
    const labels = {contact: 'Customer company / customer name', property: 'Property shown', company: 'Company'};
    const names = {contact: 'customer', property: 'property', company: 'company'};

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(text, action, style = 'default') {
        const node = element('button', text, 'btn btn-' + style);
        node.type = 'button';
        node.onclick = action;
        return node;
    }

    function field(label, name, options) {
        const wrapper = element('label', label);
        const input = element(options ? 'select' : 'input', null, 'form-control');
        input.name = name;
        if (options) {
            for (const option of options) input.append(element('option', option));
        }
        wrapper.append(input);
        return [wrapper, input];
    }

    function localDate() {
        const now = new Date();
        return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    }

    function describe(kind, item) {
        if (kind === 'contact') return item.name + ' · ' + (item.company || 'Company not entered');
        return [item.name, item.address, item.buildingArea].filter(Boolean).join(' · ');
    }

    return class extends View {
        template = 'eli-industrial-crm:quick-log';

        afterRender() {
            this.form = this.el.querySelector('.ql-form');
            this.feedback = this.el.querySelector('.ql-status');
            const meetings = element('section', null, 'eli-quick-log-meetings');
            this.el.querySelector('.eli-quick-log-meetings')?.remove();
            this.form.before(meetings);
            startMeeting(this, meetings, true);
            const updateDraft = () => {
                const dirty = this.el.querySelector('.ql-language-source')?.value.trim() ||
                    this.form.elements.notes.value.trim() || this.contact?.value || this.property?.value;
                const router = this.getRouter();
                if (dirty) router.addLeaveOutObject(this);
                else router.removeLeaveOutObject(this);
            };
            const language = this.el.querySelector('.ql-language');
            language.addEventListener('input', updateDraft);
            this.form.addEventListener('input', updateDraft);
            this.form.addEventListener('change', updateDraft);
            this.once('remove', () => this.getRouter().removeLeaveOutObject(this));
            this.updateDraft = updateDraft;
            this.quickLogLanguage?.disposeMic();
            this.quickLogLanguage = new Language(language, localDate, this.getAcl());
            this.once('remove', () => this.quickLogLanguage?.disposeMic());
            if (this.getAcl().checkScope('RealEstateRequest', 'read')) {
                this.clearRequirementSearch = requirementSearch(this.form.elements.requirementId);
            }
            this.reset();
            const loaded = this.key;
            Espo.Ajax.getRequest(api + 'recent').then(({activity}) => {
                if (activity && this.key === loaded && !this.saving && !this.feedback.textContent) this.showSaved(activity, true);
            }).catch(() => {});
            this.form.onsubmit = event => {
                event.preventDefault();
                this.save();
            };
        }

        reset() {
            this.form.reset();
            this.clearRequirementSearch?.();
            this.form.elements.date.value = localDate();
            for (const details of this.form.querySelectorAll('details')) details.open = false;
            this.key = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
            this.contact = this.picker('contact', this.form.querySelector('[data-picker=contact]'));
            this.property = this.picker('property', this.form.querySelector('[data-picker=property]'));
            this.form.elements.opportunityId.onchange = () => this.refreshLinks(true);
            this.refreshLinks();
            this.updateDraft();
        }

        async refreshLinks(keepOpportunity = false) {
            const turn = this.linkTurn = (this.linkTurn || 0) + 1;
            const {opportunityId, requirementId} = this.form.elements;
            const hint = this.form.querySelector('.ql-link-status');
            const fill = (select, rows, prior = '') => {
                const choose = rows.length > 0 && !rows.some(row => row.id === prior);
                select.replaceChildren(new Option(choose ? 'Choose a record' : 'None', ''),
                    ...rows.map(row => new Option([row.name, row.stage].filter(Boolean).join(' · '), row.id)));
                if (choose) select.add(new Option('None', '__none'));
                select.value = choose ? '' : prior;
                select.disabled = !rows.length;
            };
            const contactId = this.contact?.value?.id ?? '';
            const propertyId = this.property?.value?.id ?? '';
            const prior = keepOpportunity ? opportunityId.value : '';
            this.checkingLinks = Boolean(contactId || propertyId);
            fill(opportunityId, []);
            fill(requirementId, []);
            this.clearRequirementSearch?.();
            hint.textContent = this.checkingLinks ? 'Checking related records…' : '';
            if (!this.checkingLinks) return;

            try {
                const context = await Espo.Ajax.postRequest(api + 'language-context', {
                    contactId, propertyId, opportunityId: prior,
                });
                if (turn !== this.linkTurn) return;
                fill(opportunityId, context.opportunities, prior || context.suggestedOpportunityId);
                if (prior === '__none' && context.opportunities.length) opportunityId.value = prior;
                fill(requirementId, context.requirements, context.requirements.length === 1 ? context.requirements[0].id : '');
                hint.textContent = '';
                this.form.querySelector('.ql-links').open ||= [opportunityId, requirementId]
                    .some(select => !select.disabled && !select.value);
            } catch {
                if (turn === this.linkTurn) hint.textContent = 'Related records are unavailable. You can save without them.';
            } finally {
                if (turn === this.linkTurn) this.checkingLinks = false;
            }
        }

        showSaved(result, recent = false) {
            const link = element('a', result.contactId ? 'Open customer file' : 'Open activity');
            link.href = result.contactId ? '#Contact/view/' + encodeURIComponent(result.contactId) :
                '#EliQuickActivity/view/' + encodeURIComponent(result.id);
            const undo = button('Undo', async () => {
                undo.disabled = true;
                try {
                    await Espo.Ajax.postRequest(api + 'language-undo', {id: result.id, revision: result.revision});
                    this.feedback.textContent = 'Activity undone.';
                } catch {
                    undo.disabled = false;
                    error.textContent = 'This activity could not be undone. Review the related records and try again.';
                }
            });
            const error = element('span');
            const customer = result.links?.contact?.name ?? 'No contact';
            const property = result.links?.property?.name ?? 'No property';
            this.feedback.replaceChildren(document.createTextNode(
                (recent ? 'Recent activity: ' : 'Saved activity for ') + customer + ' and ' + property + '. '), link, undo, error);
            if (result.followUpTask) {
                const followUp = element('a', 'Open follow-up task');
                followUp.href = '#Task/view/' + encodeURIComponent(result.followUpTask.id);
                this.feedback.append(' ', followUp);
            }
        }

        picker(kind, container) {
            const [label, search] = field(labels[kind], kind + 'Search');
            search.type = 'search';
            search.autocomplete = 'off';
            search.placeholder = {contact: 'Search company or contact name', property: 'Search name, street, or city',
                company: 'Search existing companies'}[kind];
            const selected = element('div', null, 'ql-selected');
            const results = element('div', null, 'ql-results');
            results.setAttribute('aria-live', 'polite');
            const picker = {
                value: null,
                select: item => {
                    picker.value = item;
                    clearTimeout(timer);
                    count++;
                    search.value = '';
                    label.hidden = true;
                    results.replaceChildren();
                    selected.replaceChildren(element('strong', labels[kind] + ' — ' + describe(kind, item)),
                        button('Change ' + names[kind], () => {
                            picker.value = null;
                            selected.replaceChildren();
                            label.hidden = false;
                            search.focus();
                            if (kind !== 'company') {
                                this.refreshLinks(kind === 'property');
                                this.updateDraft();
                            }
                        }));
                    if (editor) editor.hidden = true;
                    if (create) create.hidden = true;
                    if (create) selected.lastChild.addEventListener('click', () => { create.hidden = false; });
                    if (kind !== 'company') {
                                this.refreshLinks(kind === 'property');
                                this.updateDraft();
                            }
                },
                search,
            };
            let count = 0;
            let timer;
            search.oninput = () => {
                const value = search.value.trim();
                const request = ++count;
                clearTimeout(timer);
                results.replaceChildren();
                if (!value) return;
                timer = setTimeout(async () => {
                    try {
                        const rows = await Espo.Ajax.getRequest(api + 'search', {kind, q: value});
                        if (request !== count || !search.isConnected) return;
                        if (!rows.length) results.replaceChildren(element('span', 'No matching ' + names[kind] + ' found.'));
                        else results.replaceChildren(...rows.map(row => button(describe(kind, row), () => picker.select(row))));
                    } catch {
                        if (request === count) results.replaceChildren(element('span', 'Search unavailable. Try again.'));
                    }
                }, 180);
            };
            search.onkeydown = event => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                if (results.querySelector('button')) results.querySelector('button').focus();
                else search.oninput();
            };
            container.classList.add('ql-picker');
            container.replaceChildren(label, selected, results);
            let editor, create;
            if (kind !== 'company') {
                editor = element('div', null, 'ql-inline');
                editor.hidden = true;
                create = button('Create ' + names[kind], () => {
                    editor.hidden = false;
                    create.hidden = true;
                    this.editInline(kind, editor, picker, create);
                });
                if (this.getAcl().checkScope(kind === 'contact' ? 'Contact' : 'RealEstateProperty', 'create')) {
                    container.append(create, editor);
                }
            }
            return picker;
        }

        editInline(kind, editor, picker, create) {
            let fields, company, companyName, addCompany;
            editor.replaceChildren(element('strong', 'New ' + names[kind]));
            if (kind === 'contact') {
                fields = [field('First name', 'firstName'), field('Last name', 'lastName'),
                    field('Contact Type', 'role', ['Prospect', 'Tenant', 'Landlord', 'Broker'])];
                for (const [name, label] of [['emailAddress', 'Email (optional)'], ['phoneNumber', 'Phone (optional)']]) {
                    if (this.getAcl().checkField('Contact', name, 'edit')) fields.push(field(label, name));
                }
                const companyBox = element('div');
                company = this.picker('company', companyBox);
                [addCompany] = field('Create a new company', 'newCompany');
                const toggle = addCompany.querySelector('input');
                toggle.type = 'checkbox';
                toggle.classList.remove('form-control');
                addCompany.classList.add('ql-checkbox');
                addCompany.prepend(toggle);
                [companyName] = field('New company name', 'companyName');
                companyName.hidden = true;
                toggle.onchange = () => {
                    companyName.hidden = !toggle.checked;
                    companyBox.hidden = toggle.checked;
                    (toggle.checked ? companyName.querySelector('input') : company.search).focus();
                };
                editor.append(...fields.map(([label]) => label), companyBox);
                if (this.getAcl().checkScope('Account', 'create')) editor.append(addCompany, companyName);
            } else {
                fields = [field('Property name', 'name'), field('Street address', 'street'), field('City', 'city'),
                    field('State', 'state')];
                editor.append(...fields.map(([label]) => label));
            }

            const feedback = element('div');
            feedback.setAttribute('role', 'status');
            const cancel = button('Cancel', () => {
                editor.hidden = true;
                editor.replaceChildren();
                create.hidden = false;
                create.focus();
            });
            const commit = button('Save ' + names[kind], async () => {
                const data = Object.fromEntries(fields.map(([, input]) => [input.name, input.value.trim()]));
                if (kind === 'contact') {
                    if (!data.lastName) {
                        feedback.textContent = 'Enter the customer’s last name.';
                        return;
                    }
                    data.newCompany = addCompany.querySelector('input').checked;
                    data.companyId = company.value?.id;
                    data.companyName = companyName.querySelector('input').value.trim();
                    if (data.newCompany ? !data.companyName : !data.companyId) {
                        feedback.textContent = data.newCompany ? 'Enter the new company name.' : 'Select an existing company or create a new one.';
                        return;
                    }
                } else if (!data.name || !data.street || !data.city || !data.state) {
                    feedback.textContent = 'Enter the property name, street address, city, and state.';
                    return;
                }
                commit.disabled = cancel.disabled = true;
                feedback.textContent = 'Saving…';
                try {
                    const record = await confirmDuplicates(confirmed => Espo.Ajax.postRequest(api + kind,
                        {...data, confirmDuplicates: confirmed}, {error: xhr => { xhr.errorIsHandled = true; }}));
                    feedback.textContent = '';
                    if (!record) return;
                    picker.select(record);
                    this.feedback.textContent = (kind === 'contact' ? 'Customer' : 'Property') + ' created and selected.';
                } catch {
                    feedback.textContent = 'Could not create the ' + names[kind] + '. Check the fields and try again.';
                } finally {
                    commit.disabled = cancel.disabled = false;
                }
            }, 'primary');
            const actions = element('div', null, 'ql-actions');
            actions.append(commit, cancel);
            editor.append(actions, feedback);
            fields[0][1].focus();
        }

        async save() {
            if (this.saving) return;
            const {date, notes, communicationType, interestStatus, opportunityId, requirementId, followUp} = this.form.elements;
            if ((!this.contact.value && !this.property.value) || !notes.value.trim()) {
                this.feedback.textContent = 'Add who or what this was about before saving.';
                (!notes.value.trim() ? notes : this.contact.search).focus();
                return;
            }
            if (this.checkingLinks) {
                this.feedback.textContent = 'Wait for the related records to load, then save.';
                return;
            }
            for (const select of [opportunityId, requirementId]) {
                if (!select.disabled && !select.value && select.options.length > 2) {
                    this.form.querySelector('.ql-links').open = true;
                    this.feedback.textContent = 'Choose a related record or select None.';
                    select.focus();
                    return;
                }
            }
            const save = this.form.querySelector('[type=submit]');
            this.saving = save.disabled = true;
            this.feedback.textContent = 'Saving activity…';
            try {
                const result = await Espo.Ajax.postRequest(api + 'save', {date: date.value, notes: notes.value,
                    communicationType: communicationType.value, interestStatus: interestStatus.value,
                    contactId: this.contact.value?.id ?? '', propertyId: this.property.value?.id ?? '', submissionKey: this.key,
                    opportunityId: opportunityId.value === '__none' ? '' : opportunityId.value,
                    requirementId: requirementId.value === '__none' ? '' : requirementId.value, followUp: followUp.value});
                this.reset();
                this.showSaved(result);
                this.form.elements.date.focus();
            } catch {
                this.feedback.textContent = 'Activity could not be saved. Check your selections and try again.';
            } finally {
                this.saving = save.disabled = false;
            }
        }
    };
});
