define('eli-industrial-crm:views/panels/quick-log-activities',
    ['crm:views/record/panels/activities', 'eli-industrial-crm:views/panels/quick-log-links', 'eli-industrial-crm:views/panels/property-meetings'],
    (Panel, showQuickLog, showMeetings) => class extends Panel {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate', () => this.collection.fetch());
        }

        afterRender() {
            super.afterRender();
            showQuickLog(this);
            showMeetings(this, false);
        }
    });
