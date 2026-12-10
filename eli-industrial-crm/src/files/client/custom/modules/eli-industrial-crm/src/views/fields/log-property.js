define('eli-industrial-crm:views/fields/log-property', ['views/fields/link'], Link => class extends Link {
    afterRender() {
        super.afterRender();
        const id = this.model.get('propertyId');
        if (this.mode !== 'detail' || !id) return;
        const summary = document.createElement('small');
        summary.className = 'ql-property-summary';
        this.el.append(summary);
        Espo.Ajax.getRequest('RealEstateProperty/' + encodeURIComponent(id)).then(record => {
            const address = [record.addressStreet, record.addressCity, record.addressState].filter(Boolean).join(', ');
            const missing = value => value == null || value === '';
            const size = missing(record.eliAvailableSf) ? 'Missing size' : Number(record.eliAvailableSf).toLocaleString() + ' SF';
            let price = 'Missing price';
            if (record.eliOffering === 'Sale' && !missing(record.eliSaleTotal) && record.eliSaleBasis === 'USD total') {
                price = '$' + Number(record.eliSaleTotal).toLocaleString() + ' total';
            }
            if (record.eliOffering === 'Lease' && !missing(record.eliAskingRent) && record.eliRentBasis) {
                price = '$' + Number(record.eliAskingRent).toLocaleString() +
                    ({'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'}[record.eliRentBasis] || ' ' + record.eliRentBasis) +
                    (record.eliLeaseTerms ? ' ' + record.eliLeaseTerms : '');
            }
            if (price === 'Missing price' && record.eliCallBroker) price = 'Call Broker';
            summary.textContent = [address || 'Missing address', size, price, record.status || 'Missing status'].join(' · ');
        }).catch(() => { summary.textContent = 'Property details unavailable.'; });
    }
});
