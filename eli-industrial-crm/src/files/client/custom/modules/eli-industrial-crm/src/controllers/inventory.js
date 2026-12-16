define('eli-industrial-crm:controllers/inventory', ['controllers/record'], Record => {
    return class extends Record {
        actionList(options) {
            this.main('eli-industrial-crm:views/inventory', {primaryFilter: options?.primaryFilter}, view => view.render());
        }

        actionAddInventoryProperty(options) {
            const deal = {sale: 'Sale', lease: 'Lease', leased: 'Lease'}[options?.deal] ?? '';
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
