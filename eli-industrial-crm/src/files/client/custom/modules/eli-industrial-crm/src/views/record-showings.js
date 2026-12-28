define('eli-industrial-crm:views/record-showings',
    ['eli-industrial-crm:views/record-link-actions'], linkActions => (view, target = null) => {
    const grid = view.el?.querySelector('.record-grid');
    if ((!grid && !target) || (target || view.el).querySelector('[data-name=eliRecordShowings]') || !view.getAcl().checkScope('Meeting', 'read')) return;
    const scope = view.model.entityType;
    const id = view.model.id;
    const panel = document.createElement('section');
    panel.className = 'panel panel-default headered';
    panel.dataset.name = 'eliRecordShowings';
    const heading = document.createElement('div');
    heading.className = 'panel-heading';
    const title = document.createElement('h4');
    title.className = 'panel-title';
    title.textContent = 'Showings';
    heading.append(title);
    const body = document.createElement('div');
    body.className = 'panel-body';
    const actions = scope === 'RealEstateProperty' ? heading : body;
    if (view.getAcl().checkScope('Meeting', 'create')) {
        const add = document.createElement('a');
        add.className = 'btn btn-primary btn-sm eli-showing-create';
        add.textContent = 'Add new';
        add.setAttribute('aria-label', 'Add new showing');
        add.href = `#EliWorkspace/showing/id=${encodeURIComponent(id)}&source=${scope}`;
        actions.append(add);
    }
    const relation = {Contact: 'meetings', RealEstateProperty: 'eliMeetings', RealEstateRequest: 'eliShowings'}[scope];
    if (relation) {
        linkActions(view, actions, relation, 'Meeting', true, {create: false});
        view.listenToOnce(view.model, 'after:relate:' + relation, () => {
            if (panel.isConnected) view.reRender();
        });
    }
    const output = document.createElement('div');
    output.setAttribute('role', 'status');
    output.textContent = 'Loading showings…';
    body.append(output);
    panel.append(heading, body);
    if (target) target.prepend(panel);
    else grid.after(panel);
    Espo.Ajax.getRequest('EliWorkspace/record-showings', {scope, id}, {
        error: xhr => { xhr.errorIsHandled = true; },
    }).then(rows => {
        if (!panel.isConnected) return;
        if (!rows.length) {
            output.textContent = 'No showings recorded.';
            return;
        }
        const list = document.createElement('ul');
        for (const row of rows) {
            const item = document.createElement('li');
            const open = document.createElement('a');
            open.href = '#Meeting/view/' + encodeURIComponent(row.id);
            open.textContent = row.name;
            item.append(open, ' · ' + [row.people.map(person => person.name).join(', '),
                row.start ? view.getDateTime().toDisplay(row.start) : '', row.status, row.outcome].filter(Boolean).join(' · '));
            list.append(item);
        }
        output.replaceChildren(list);
    }).catch(() => { if (panel.isConnected) output.textContent = 'Showings could not be loaded.'; });
});
