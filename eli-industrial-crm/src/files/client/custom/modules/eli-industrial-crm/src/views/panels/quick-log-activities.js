define('eli-industrial-crm:views/panels/quick-log-activities',
    ['crm:views/record/panels/activities', 'eli-industrial-crm:views/panels/quick-log-links'], (Panel, showQuickLog) => class extends Panel {
        afterRender() {
            super.afterRender();
            showQuickLog(this);
        }
    });
