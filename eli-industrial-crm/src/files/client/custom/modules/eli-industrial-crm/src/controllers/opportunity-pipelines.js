define('eli-industrial-crm:controllers/opportunity-pipelines', ['controllers/record'], Record =>
    class extends Record {
        actionList() {
            this.main('eli-industrial-crm:views/opportunity-pipelines', {}, view => view.render());
        }
    });
