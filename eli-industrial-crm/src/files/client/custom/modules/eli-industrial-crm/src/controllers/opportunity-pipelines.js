define('eli-industrial-crm:controllers/opportunity-pipelines', ['controllers/record'], Record =>
    class extends Record {
        async actionCreate(options = {}) {
            const attributes = await Espo.Ajax.getRequest('EliWorkspace/create-defaults', {target: 'Opportunity'});
            await this.create({...options, attributes: {...attributes, ...options.attributes}});
        }

        actionList() {
            this.main('eli-industrial-crm:views/opportunity-pipelines', {}, view => view.render());
        }
    });
