define('eli-industrial-crm:views/property-list', ['views/record/list'], List => {
    return class extends List {
        mandatorySelectAttributeList = [
            'addressCity', 'eliOffering', 'eliAskingRent', 'eliRentBasis',
            'eliSaleQuote', 'eliSaleBasis', 'eliSaleTotal', 'eliSalePerSf',
        ];
    };
});
