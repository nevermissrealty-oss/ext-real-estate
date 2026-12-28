define('eli-industrial-crm:views/record-email-link', [], () => view => {
    if (view.mode !== view.MODE_DETAIL || view.getUser().get('type') !== 'regular' || view.model.isNew()) return;
    const grid = view.el.querySelector('.record-grid');
    if (!grid) return;
    view.el.querySelector('.eli-record-email-shortcut')?.remove();
    const row = document.createElement('div');
    row.className = 'eli-record-email-shortcut';
    row.hidden = true;
    grid.before(row);
    Espo.Ajax.getRequest('EliRecordMail/access', {}, {error: xhr => { xhr.errorIsHandled = true; }})
        .then(({allowed}) => {
            if (!allowed || !row.isConnected) return;
            const link = document.createElement('a');
            link.className = 'btn btn-default';
            link.href = '#EliConnectors/email/scope=' + encodeURIComponent(view.model.entityType) +
                '&id=' + encodeURIComponent(view.model.id);
            link.textContent = 'Compose email';
            row.append(link);
            row.hidden = false;
        }).catch(() => row.remove());
});
