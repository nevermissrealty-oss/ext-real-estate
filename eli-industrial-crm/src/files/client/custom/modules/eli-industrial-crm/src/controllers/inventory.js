define('eli-industrial-crm:controllers/inventory', ['controllers/record'], Record => {
    return class extends Record {
        actionList(options) {
            this.main('eli-industrial-crm:views/inventory', {primaryFilter: options?.primaryFilter}, view => view.render());
        }

        actionAddInventoryProperty(options) {
            const deal = options?.deal === 'sale' ? 'Sale' : 'Lease';
            this.create({
                attributes: {eliOffering: deal, status: options?.deal === 'leased' ? 'Leased' : 'Available'},
                returnUrl: '#RealEstateProperty',
            });
        }

        beforeAddInventoryProperty() {
            this.handleCheckAccess('create');
        }
    };
});
