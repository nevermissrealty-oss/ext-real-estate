define('eli-industrial-crm:views/fields/opportunity-amount', ['views/fields/currency'], Currency => {
    return class extends Currency {
        data() {
            const data = super.data();
            return this.isReadMode() && this.model.get(this.name) == null ?
                {...data, isNotEmpty: true, value: 'Not entered', currencyValue: '', currencySymbol: ''} : data;
        }
    };
});
