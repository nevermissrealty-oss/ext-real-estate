define('eli-industrial-crm:views/meeting-start', ['moment'], moment => {
    function node(tag, text = '') {
        const element = document.createElement(tag);
        element.textContent = text;
        return element;
    }

    function input(form, title, type = 'text') {
        const label = node('label', title);
        label.style.display = 'block';
        const control = node('input');
        control.type = type;
        control.className = 'form-control';
        label.append(control);
        form.append(label);
        return control;
    }

    function button(text, action) {
        const control = node('button', text);
        control.type = 'button';
        control.className = 'btn btn-default';
        control.onclick = action;
        return control;
    }

    return async (view, container, quickLog = false) => {
        if (!view.getAcl().checkScope('Meeting', 'create')) return;
        try {
            const {allowed} = await Espo.Ajax.getRequest('EliWorkspace/meeting-field-access');
            if (!allowed || !container.isConnected) return;
        } catch (error) {
            if (error?.status) error.errorIsHandled = true;
            return;
        }
        const form = node('form');
        form.className = 'panel panel-body panel-default';
        form.hidden = true;
        const open = type => {
            form.hidden = false;
            form.replaceChildren(node('h3', type === 'General' ? 'Record meeting' : `Start ${type.toLowerCase()}`));
            const typeChoice = node('select');
            typeChoice.append(...['General', 'Canvass', 'Site Tour'].map(value => new Option(value, value)));
            typeChoice.value = type;
            if (quickLog) {
                const label = node('label', 'Meeting type ');
                label.append(typeChoice);
                form.append(label);
            }
            const name = input(form, 'Meeting name');
            name.required = true;
            name.maxLength = 150;
            const date = input(form, 'Start date and time', 'datetime-local');
            date.required = true;
            const dateTime = view.getDateTime();
            const format = 'YYYY-MM-DDTHH:mm';
            date.value = dateTime.getNowMoment().format(format);
            const area = input(form, 'Area or town');
            area.required = type === 'Canvass';
            let suggestedName = '';
            const suggestName = () => {
                const title = typeChoice.value === 'General' ? 'Meeting' : typeChoice.value;
                const next = [title, area.value.trim() || picked.values().next().value, date.value.slice(0, 10)]
                    .filter(Boolean).join(' — ').slice(0, 150);
                if (!name.value || name.value === suggestedName) name.value = next;
                suggestedName = next;
            };
            typeChoice.onchange = () => {
                area.required = typeChoice.value === 'Canvass';
                suggestName();
            };
            area.maxLength = 100;
            const partner = input(form, 'Partner (optional)');
            partner.maxLength = 100;
            const search = input(form, 'Search for each property by name or address', 'search');
            const choices = node('ul');
            const selected = node('ul');
            const picked = new Map();
            suggestName();
            area.oninput = date.onchange = suggestName;
            const status = node('p');
            status.setAttribute('role', 'status');
            const run = async (control, action) => {
                control.disabled = true;
                status.textContent = '';
                try {
                    await action();
                } catch (error) {
                    if (error?.status) error.errorIsHandled = true;
                    status.textContent = error?.getResponseHeader?.('X-Status-Reason') || error?.message || 'The request could not be completed.';
                } finally {
                    control.disabled = false;
                }
            };
            function displayPicked() {
                suggestName();
                selected.replaceChildren(...[...picked].map(([id, description]) => {
                    const item = node('li');
                    item.append(button(`Remove ${description}`, () => { picked.delete(id); displayPicked(); }));
                    return item;
                }));
            }
            const searchButton = button('Find properties', event => run(event.currentTarget, async () => {
                const q = search.value.trim();
                if (!q) return;
                const results = await Espo.Ajax.getRequest('EliWorkspace/quick-log-search', {kind: 'property', q});
                choices.replaceChildren();
                for (const property of results || []) {
                    const description = [property.name, property.address].filter(Boolean).join(' · ');
                    const row = node('li');
                    const inspect = node('a', 'Open property');
                    inspect.href = '#RealEstateProperty/view/' + encodeURIComponent(property.id);
                    inspect.target = '_blank';
                    inspect.rel = 'noopener';
                    row.append(button(`Select ${description}`, () => { picked.set(property.id, description); displayPicked(); }), inspect);
                    choices.append(row);
                }
                if (!choices.children.length) choices.append(node('li', 'No matching properties.'));
            }));
            search.onkeydown = event => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                searchButton.click();
            };
            const save = node('button', 'Create meeting');
            save.className = 'btn btn-primary';
            form.append(searchButton, choices, selected, status, save, button('Cancel', () => { form.hidden = true; }));
            form.onsubmit = event => {
                event.preventDefault();
                run(save, async () => {
                    if (quickLog && !picked.size) throw new Error('Select the properties to link before saving.');
                    const inZone = moment.tz(date.value, format, true, dateTime.getTimeZone());
                    if (!inZone.isValid() || inZone.format(format) !== date.value) throw new Error('Choose a valid start time.');
                    const start = inZone.utc().format('YYYY-MM-DD HH:mm:ss');
                    const {meetingId} = await Espo.Ajax.postRequest('EliWorkspace/meeting-field', {action: 'start', type: typeChoice.value,
                        name: name.value, start, area: area.value, partner: partner.value, propertyIds: [...picked.keys()]});
                    view.getRouter().navigate('#Meeting/view/' + encodeURIComponent(meetingId), {trigger: true});
                });
            };
        };
        if (quickLog) container.append(button('Record meeting at multiple properties', () => open('General')));
        else container.append(button('Start canvass', () => open('Canvass')), button('Start site tour', () => open('Site Tour')));
        container.append(form);
    };
});
