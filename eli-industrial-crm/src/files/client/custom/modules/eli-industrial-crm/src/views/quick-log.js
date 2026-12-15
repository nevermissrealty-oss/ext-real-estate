define('eli-industrial-crm:views/quick-log', ['view', 'eli-industrial-crm:views/quick-log-language'], (View, Language) => {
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
        return [item.name, item.address].filter(Boolean).join(' · ');
    }

    return class extends View {
        template = 'eli-industrial-crm:quick-log';

        afterRender() {
            this.form = this.el.querySelector('.ql-form');
            this.feedback = this.el.querySelector('.ql-status');
            new Language(this.el.querySelector('.ql-language'), localDate);
            this.reset();
            this.form.onsubmit = event => {
                event.preventDefault();
                this.save();
            };
        }

        reset() {
            this.form.reset();
            this.form.elements.date.value = localDate();
            this.form.querySelector('details').open = false;
            this.key = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
            this.contact = this.picker('contact', this.form.querySelector('[data-picker=contact]'));
            this.property = this.picker('property', this.form.querySelector('[data-picker=property]'));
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
                        }));
                    if (editor) editor.hidden = true;
                    if (create) create.hidden = true;
                    if (create) selected.lastChild.addEventListener('click', () => { create.hidden = false; });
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
                const companyBox = element('div');
                company = this.picker('company', companyBox);
                [addCompany] = field('Create a new company', 'newCompany');
                const toggle = addCompany.querySelector('input');
                toggle.type = 'checkbox';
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
                fields = [field('Property name', 'name'), field('Street address', 'street'), field('City', 'city')];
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
                } else if (!data.name || !data.street || !data.city) {
                    feedback.textContent = 'Enter the property name, street address, and city.';
                    return;
                }
                commit.disabled = cancel.disabled = true;
                feedback.textContent = 'Saving…';
                try {
                    picker.select(await Espo.Ajax.postRequest(api + kind, data));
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
            for (const kind of ['contact', 'property']) {
                if (!this[kind].value) {
                    this.feedback.textContent = 'Select or create a ' + names[kind] + ' first.';
                    this[kind].search.focus();
                    return;
                }
            }
            const {date, notes, communicationType, interestStatus} = this.form.elements;
            const save = this.form.querySelector('[type=submit]');
            this.saving = save.disabled = true;
            this.feedback.textContent = 'Saving activity…';
            try {
                const result = await Espo.Ajax.postRequest(api + 'save', {date: date.value, notes: notes.value,
                    communicationType: communicationType.value, interestStatus: interestStatus.value,
                    contactId: this.contact.value.id, propertyId: this.property.value.id, submissionKey: this.key});
                this.reset();
                const link = element('a', 'Open customer file');
                link.href = '#Contact/view/' + encodeURIComponent(result.contactId);
                this.feedback.replaceChildren(document.createTextNode('Saved activity for ' + result.customer + ' and ' + result.property + '.'), link);
                this.form.elements.date.focus();
            } catch {
                this.feedback.textContent = 'Activity could not be saved. Check your selections and try again.';
            } finally {
                this.saving = save.disabled = false;
            }
        }
    };
});
