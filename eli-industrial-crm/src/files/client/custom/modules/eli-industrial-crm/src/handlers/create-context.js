define('eli-industrial-crm:handlers/create-context', [], () => class {
    getAttributes(model, link) {
        return Espo.Ajax.getRequest('EliWorkspace/create-defaults', {
            source: model.entityType,
            id: model.id,
            target: model.getLinkParam(link, 'entity'),
        });
    }
});
