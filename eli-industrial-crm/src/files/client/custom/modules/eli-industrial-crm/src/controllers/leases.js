define('eli-industrial-crm:controllers/leases', ['controllers/record'], Record => {
    return class extends Record {
        actionList(options) {
            super.actionList({primaryFilter: 'current', ...options});
        }
    };
});
