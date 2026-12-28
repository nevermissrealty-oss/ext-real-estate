define('eli-industrial-crm:views/connected-properties',
    ['helpers/record/select-related', 'eli-industrial-crm:views/record-link-actions'], (SelectRelated, linkActions) => {
    const number = new Intl.NumberFormat('en-US');
    const dollars = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});
    const rates = {'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'};
    const section = (title, body) => {
        const panel = document.createElement('section');
        panel.className = 'panel panel-default headered';
        const heading = document.createElement('div');
        heading.className = 'panel-heading';
        const label = document.createElement('h4');
        label.className = 'panel-title';
        label.textContent = title;
        body.className = 'panel-body';
        heading.append(label);
        panel.append(heading, body);
        return panel;
    };
    const openRecord = (scope, id, name) => {
        const link = document.createElement('a');
        link.href = `#${scope}/view/${encodeURIComponent(id)}`;
        link.textContent = name;
        return link;
    };

    return (view, anchor = null) => {
        if (view.mode !== view.MODE_DETAIL || view.model.isNew()) return;
        const grid = view.el.querySelector('.record-grid');
        if (!grid) return;
        view.el.querySelector('.eli-connected-records')?.remove();
        const acl = view.getAcl();
        const model = view.model;
        const scope = model.entityType;
        const opportunity = scope === 'Opportunity';
        const canEdit = acl.checkModel(model, 'edit');
        const editUrl = `#${scope}/edit/${encodeURIComponent(model.id)}`;
        const top = document.createElement('div');
        top.className = 'eli-connected-records';
        (anchor || view.el.querySelector('.eli-opportunity-stage-container') || grid).before(top);
        const options = {error: xhr => { xhr.errorIsHandled = true; }};
        const propertyLink = opportunity ? 'property' : 'properties';
        if (acl.checkScope('RealEstateProperty', 'read') && acl.checkField('RealEstateProperty', 'name', 'read') &&
            (scope === 'Contact' || acl.checkField(scope, propertyLink, 'read'))) {
            const body = document.createElement('div');
            const panel = section('Properties', body);
            panel.dataset.name = 'eliConnectedProperties';
            top.append(panel);
            body.textContent = 'Loading properties…';
            Espo.Ajax.getRequest('EliWorkspace/connected-properties', {scope, id: model.id}, options).then(rows => {
                if (!panel.isConnected) return;
                body.replaceChildren();
                if (anchor && scope === 'Contact') {
                    const count = document.createElement('span');
                    count.className = 'badge eli-contact-property-count';
                    count.textContent = rows.length;
                    count.setAttribute('aria-label', rows.length === 1 ? '1 property' : rows.length + ' properties');
                    panel.querySelector('.panel-heading').append(count);
                }
                if (rows.length) {
                    const list = document.createElement('ul');
                    for (const row of rows) {
                        const item = document.createElement('li');
                        const sf = row.eliAvailableSf ?? row.eliBuildingSf;
                        const specs = [
                            sf != null ? `${number.format(sf)} SF ${row.eliAvailableSf != null ? 'available' : 'building'}` : '',
                            row.addressCity, row.status,
                            row.eliAskingRent != null ?
                                `Rent ${dollars.format(row.eliAskingRent)}${rates[row.eliRentBasis] || ' (basis not entered)'}` : '',
                        ].filter(Boolean);
                        const link = openRecord('RealEstateProperty', row.id, row.name);
                        if (anchor && scope === 'Contact') {
                            link.className = 'eli-contact-property-link';
                            if (specs.length) {
                                const detail = document.createElement('span');
                                detail.textContent = specs.join(' · ');
                                link.append(detail);
                            }
                            item.append(link);
                            if (row.links?.length) {
                                const via = document.createElement('small');
                                via.className = 'text-muted';
                                via.textContent = 'Connected via: ' + row.links.join(', ');
                                item.append(via);
                            }
                        } else {
                            item.append(link);
                            if (specs.length) item.append(` · ${specs.join(' · ')}`);
                            if (row.links?.length) item.append(` · Connected via: ${row.links.join(', ')}`);
                        }
                        list.append(item);
                    }
                    body.append(list);
                } else {
                    body.textContent = 'No properties connected yet.';
                }
                if (!canEdit || !acl.checkField(scope, propertyLink, 'edit') ||
                    (scope === 'Account' && !acl.checkField('RealEstateProperty', 'account', 'edit'))) return;
                linkActions(view, body, propertyLink, 'RealEstateProperty', !opportunity);
                // Opportunity retains its single native Property field and editor.
                if (opportunity) {
                    if (!model.get('propertyId')) {
                        const connect = document.createElement('a');
                        connect.href = editUrl;
                        connect.className = 'btn btn-default btn-sm';
                        connect.textContent = 'Connect a property';
                        body.append(' ', connect);
                    }
                    return;
                }
                const connect = document.createElement('button');
                connect.type = 'button';
                connect.className = 'btn btn-default btn-sm';
                connect.textContent = 'Connect a property';
                connect.onclick = () => new SelectRelated(view).process(model, 'properties');
                body.append(' ', connect);
            }).catch(() => { if (panel.isConnected) body.textContent = 'Properties could not be loaded.'; });
        }
        if (opportunity && acl.checkScope('RealEstateRequest', 'read') &&
            acl.checkField('Opportunity', 'request', 'read') && acl.checkField('RealEstateRequest', 'name', 'read')) {
            const body = document.createElement('div');
            top.append(section('Requirements', body));
            const summary = document.createElement('div');
            body.append(summary);
            const id = model.get('requestId');
            summary.textContent = id ? 'Loading requirement…' : 'No requirements connected yet.';
            if (id) {
                Espo.Ajax.getRequest(`RealEstateRequest/${encodeURIComponent(id)}`, {}, options).then(row => {
                    summary.replaceChildren(openRecord('RealEstateRequest', row.id, row.name));
                }).catch(() => { summary.textContent = 'Requirement is unavailable.'; });
            } else if (canEdit && acl.checkField('Opportunity', 'request', 'edit')) {
                const connect = document.createElement('a');
                connect.href = editUrl;
                connect.className = 'btn btn-default btn-sm';
                connect.textContent = 'Connect a requirement';
                body.append(' ', connect);
            }
            linkActions(view, body, 'request', 'RealEstateRequest');
        }
    };
});
