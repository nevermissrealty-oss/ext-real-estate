define('eli-industrial-crm:views/fields/property-list-summary', ['views/fields/varchar'], Varchar => {
    const money = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});
    const rentBases = {'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'};

    return class extends Varchar {
        data() {
            const data = super.data();
            if (!this.isReadMode()) return data;

            const value = this.name === 'eliTownDisplay' ? this.model.get('addressCity') || 'Missing' : this.price();
            return {...data, value, isNotEmpty: true};
        }

        price() {
            const get = name => this.model.get(name);
            const offering = get('eliOffering');
            if (offering === 'Sale') {
                if (get('eliSaleQuote')?.trim() && !['USD total', 'USD/SF'].includes(get('eliSaleBasis'))) return 'Quote unverified';
                if (get('eliSaleTotal') != null) return `${money.format(get('eliSaleTotal'))} total`;
                if (get('eliSalePerSf') != null) return `${money.format(get('eliSalePerSf'))}/SF`;
                return 'Not entered';
            }
            if (['Lease', 'Both'].includes(offering) && get('eliAskingRent') != null) {
                const rent = money.format(get('eliAskingRent')) + (rentBases[get('eliRentBasis')] ?? ' · basis missing');
                return offering === 'Both' ? `${rent} (lease)` : rent;
            }
            return 'Not entered';
        }
    };
});
