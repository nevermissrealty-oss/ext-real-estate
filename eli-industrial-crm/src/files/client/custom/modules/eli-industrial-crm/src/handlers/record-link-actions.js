define('eli-industrial-crm:handlers/record-link-actions',
    ['eli-industrial-crm:views/record-link-actions'], linkActions => class {
    process(view) {
        let observer;
        view.on('after:render', () => {
            observer?.disconnect();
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
            const panels = {
                properties: 'RealEstateProperty', contacts: 'Contact', opportunities: 'Opportunity',
                requestsPrimary: 'RealEstateRequest', eliRequirements: 'RealEstateRequest',
                eliShowings: 'Meeting', eliWorkingNotes: 'EliNote', tasks: 'Task', documents: 'Document',
            };
            const setupPanels = () => {
                for (const [link, target] of Object.entries(panels)) {
                    if (!view.model.getLinkParam(link, 'type') || link === 'properties' && ['Contact', 'Account'].includes(entityType)) continue;
                    const heading = view.el.querySelector(`.panel[data-name="${link}"] > .panel-heading`);
                    if (!heading) continue;
                    const defs = view.getMetadata().get(`clientDefs.${entityType}.relationshipPanels.${link}`) || {};
                    const options = link === 'eliShowings' ? {
                        createUrl: `#EliWorkspace/showing/id=${encodeURIComponent(view.model.id)}&source=${entityType}`,
                    } : {create: defs.create, select: ['requestsPrimary', 'eliRequirements'].includes(link) || defs.select};
                    linkActions(view, heading, link, target, true, options);
                }
            };
            setupPanels();
            observer = new MutationObserver(setupPanels);
            observer.observe(view.el, {childList: true, subtree: true});
        });
        view.once('remove', () => observer?.disconnect());
    }
});
