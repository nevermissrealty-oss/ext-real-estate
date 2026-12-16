define('eli-industrial-crm:views/panels/quick-log-links', [], () => async panel => {
    if (!panel.getAcl().checkScope('EliQuickActivity', 'read')) return;
    const container = document.createElement('div');
    container.className = 'list-container eli-quick-log-panel';
    container.hidden = true;
    panel.el.append(container);
    try {
        const result = await Espo.Ajax.getRequest(panel.model.entityType + '/' + panel.model.id + '/eliQuickActivities', {
            select: 'name,loggedOn', maxSize: 10, orderBy: 'loggedOn', order: 'desc',
        });
        if (!container.isConnected || !result.list.length) return;
        const title = document.createElement('strong');
        title.textContent = 'Quick-log activity';
        const list = document.createElement('ul');
        list.className = 'list-unstyled';
        for (const row of result.list) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = '#EliQuickActivity/view/' + encodeURIComponent(row.id);
            link.textContent = row.name;
            item.append(link);
            list.append(item);
        }
        container.append(title, list);
        container.hidden = false;
    } catch (error) {
        if (error?.status === 403 || error?.status === 404) return;
        container.textContent = 'Quick Log entries are temporarily unavailable.';
        container.hidden = false;
    }
});
