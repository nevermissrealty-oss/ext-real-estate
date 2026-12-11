define('eli-industrial-crm:controllers/leases', ['controllers/record'], Record => {
    return class extends Record {
        actionList() {
            this.getRouter().navigate('#RealEstateProperty/list/primaryFilter=leased', {trigger: true, replace: true});
        }
    };
});
