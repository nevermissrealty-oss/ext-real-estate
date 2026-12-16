define('eli-industrial-crm:views/panels/quick-log-history',
    ['crm:views/record/panels/history', 'eli-industrial-crm:views/panels/quick-log-links'], (Panel, showQuickLog) => class extends Panel {
        afterRender() {
            super.afterRender();
            showQuickLog(this);
        }
    });
