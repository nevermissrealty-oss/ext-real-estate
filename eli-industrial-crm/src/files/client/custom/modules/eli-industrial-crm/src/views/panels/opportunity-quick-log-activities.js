define('eli-industrial-crm:views/panels/opportunity-quick-log-activities',
    ['crm:views/opportunity/record/panels/activities', 'eli-industrial-crm:views/panels/quick-log-links'], (Panel, showQuickLog) => class extends Panel {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate', () => this.collection.fetch());
        }

        afterRender() {
            super.afterRender();
            showQuickLog(this);
        }
    });
