define('eli-industrial-crm:views/panels/opportunity-quick-log-activities',
    ['crm:views/opportunity/record/panels/activities', 'eli-industrial-crm:views/panels/quick-log-links'], (Panel, showQuickLog) => class extends Panel {
        afterRender() {
            super.afterRender();
            showQuickLog(this);
        }
    });
