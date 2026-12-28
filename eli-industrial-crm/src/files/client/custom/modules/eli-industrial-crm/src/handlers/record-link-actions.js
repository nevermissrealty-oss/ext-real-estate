define('eli-industrial-crm:handlers/record-link-actions',
    ['eli-industrial-crm:views/record-link-actions'], linkActions => class {
    process(view) {
        view.on('after:render', () => {
            if (view.mode !== view.MODE_DETAIL || view.model.isNew()) return;
            const {entityType} = view.model;
            const fields = {
                Contact: {account: 'Account'},
                Opportunity: {account: 'Account', contact: 'Contact', contacts: 'Contact'},
                RealEstateRequest: {contact: 'Contact', eliCompany: 'Account'},
                EliNote: {contact: 'Contact', opportunity: 'Opportunity', property: 'RealEstateProperty'},
                Task: {parent: view.model.get('parentType') || 'Opportunity'},
            }[entityType] || {};
            for (const [link, target] of Object.entries(fields)) {
                const cell = view.el.querySelector(`.record-grid .cell[data-name="${link}"]`);
                if (cell && !cell.hidden) linkActions(view, cell, link, target, link === 'contacts');
            }
            if (entityType === 'Account') {
                const header = view.el.querySelector('.panel[data-name="contacts"] > .panel-heading');
                if (header) linkActions(view, header, 'contacts', 'Contact', true);
            }
        });
    }
});
