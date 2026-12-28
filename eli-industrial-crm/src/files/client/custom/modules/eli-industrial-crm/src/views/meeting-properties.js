define('eli-industrial-crm:views/meeting-properties', ['helpers/record-modal'], RecordModal => {
    const endpoint = 'EliWorkspace/meeting-properties';

    function element(tag, text) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        return node;
    }

    function button(text, action) {
        const control = element('button', text);
        control.type = 'button';
        control.className = 'btn btn-default';
        control.onclick = action;
        return control;
    }

    return async function (container, view) {
        const id = view.model.id;
        const status = element('p');
        status.setAttribute('role', 'status');
        const list = element('ul');
        const choices = element('ul');
        const search = element('input');
        search.type = 'search';
        search.className = 'form-control';
        search.setAttribute('aria-label', 'Search by property name or address');
        const toolbar = element('div');
        toolbar.hidden = true;
        function render(data) {
            toolbar.hidden = !data.canEdit;
            list.replaceChildren();
            if (!data.properties.length) list.append(element('li', 'No properties linked.'));
            for (const property of data.properties) {
                const row = element('li');
                const link = element('a', [property.name, property.address].filter(Boolean).join(' · '));
                link.href = '#RealEstateProperty/view/' + encodeURIComponent(property.id);
                row.append(link);
                if (data.canEdit) {
                    row.append(document.createTextNode(' '), button('Remove', event => {
                        if (window.confirm('Remove this property from the meeting? Saved notes are kept.')) {
                            change(event.currentTarget, 'remove', property.id);
                        }
                    }));
                }
                list.append(row);
            }
            return data;
        }
        const run = async (control, action) => {
            if (control) control.disabled = true;
            status.textContent = '';
            try {
                await action();
            } catch (error) {
                if (error?.status) error.errorIsHandled = true;
                status.textContent = error?.getResponseHeader?.('X-Status-Reason') || 'Meeting properties could not be loaded or saved.';
            } finally {
                if (control) control.disabled = false;
            }
        };
        const change = (control, action, propertyId) => run(control, async () => {
            render(await Espo.Ajax.postRequest(endpoint, {meetingId: id, propertyId, action}));
            choices.replaceChildren();
            container.dispatchEvent(new Event('meeting-properties-changed'));
        });
        const searchButton = button('Search properties', event => run(event.currentTarget, async () => {
            const q = search.value.trim();
            if (!q) return;
            const results = await Espo.Ajax.getRequest(endpoint, {id, q});
            choices.replaceChildren(...results.choices.map(property => {
                const row = element('li');
                row.append(button(`Add ${[property.name, property.address].filter(Boolean).join(' · ')}`,
                    click => change(click.currentTarget, 'add', property.id)));
                return row;
            }));
            if (!results.choices.length) choices.append(element('li', 'No unlinked properties match.'));
        }));
        search.onkeydown = event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                searchButton.click();
            }
        };
        const searchBox = element('div');
        searchBox.append(search, searchButton, choices);
        if (view.getAcl().checkScope('RealEstateProperty', 'create')) {
            const addNew = button('Add new', () => new RecordModal().showCreate(view, {
                entityType: 'RealEstateProperty', fullFormDisabled: true,
                afterSave: property => change(addNew, 'add', property.id),
            }));
            addNew.className = 'btn btn-primary';
            toolbar.append(addNew);
        }
        toolbar.append(button('Link existing', () => search.focus()), searchBox);
        container.append(element('h3', 'Meeting properties'), status, list, toolbar);
        container.addEventListener('meeting-notes-changed',
            () => run(null, async () => render(await Espo.Ajax.getRequest(endpoint, {id}))));
        await run(null, async () => render(await Espo.Ajax.getRequest(endpoint, {id})));
    };
});
