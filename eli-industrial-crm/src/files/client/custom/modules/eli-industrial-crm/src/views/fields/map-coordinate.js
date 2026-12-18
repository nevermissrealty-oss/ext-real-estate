define('eli-industrial-crm:views/fields/map-coordinate', ['views/fields/base'], Field => class extends Field {
    // Saved personal layouts may still name the field. It is map data, never display data.
    listTemplateContent = '';
    detailTemplateContent = '';
    editTemplateContent = '';
    searchTemplateContent = '';

    afterRender() {
        const parent = this.el.closest('.cell, .field, [data-name]');
        if (parent) parent.hidden = true;
    }
});
