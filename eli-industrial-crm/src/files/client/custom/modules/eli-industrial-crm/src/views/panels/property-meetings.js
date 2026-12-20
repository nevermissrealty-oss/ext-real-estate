define('eli-industrial-crm:views/panels/property-meetings', [], () => async (panel, history) => {
    if (panel.model.entityType !== 'RealEstateProperty' || !panel.getAcl().checkScope('Meeting', 'read')) return;
    const region = document.createElement('div');
    region.hidden = true;
    panel.el.append(region);
    try {
        const {meetings} = await Espo.Ajax.getRequest('EliWorkspace/property-meetings', {id: panel.model.id});
        if (!region.isConnected) return;
        const rows = meetings.filter(row => !row.primary && (history ? row.status !== 'Planned' : row.status === 'Planned'));
        if (!rows.length) return;
        const heading = document.createElement('strong');
        heading.textContent = 'Linked meetings';
        const list = document.createElement('ul');
        for (const row of rows) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = '#Meeting/view/' + encodeURIComponent(row.id);
            link.textContent = row.name;
            item.append(link, document.createTextNode(' · ' + row.type));
            list.append(item);
        }
        region.append(heading, list);
        region.hidden = false;
    } catch (error) {
        if (error?.status) error.errorIsHandled = true;
    }
});
