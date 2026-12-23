define('eli-industrial-crm:views/inventory-filters', [], () => {
    const empty = value => value == null || value === '';
    const size = row => empty(row.eliAvailableSf) ? -1 : Number(row.eliAvailableSf);
    const salePrice = row => row.eliSaleBasis === 'USD total' ? row.eliSaleTotal : null;
    const leaseRate = row => row.eliRentBasis === 'USD/SF/year' && row.eliLeaseTerms === 'NNN' ? row.eliAskingRent : null;
    const location = row => !empty(row.eliLatitude) && !empty(row.eliLongitude) &&
        Number.isFinite(Number(row.eliLatitude)) && Number.isFinite(Number(row.eliLongitude)) &&
        Math.abs(row.eliLatitude) <= 90 && Math.abs(row.eliLongitude) <= 180;
    const tabs = {sale: 'For Sale', lease: 'For Lease', leased: 'Lease Expiration', all: 'All', unclassified: 'Unclassified'};
    const matchesTab = (row, tab) => {
        if (tab === 'all') return true;
        if (tab === 'unclassified') return empty(row.eliOffering);
        if (tab === 'leased') return row.status === 'Leased';
        if (row.status !== 'Available') return false;
        if (tab === 'both') return ['Sale', 'Lease', 'Both'].includes(row.eliOffering);
        return row.eliOffering === (tab === 'sale' ? 'Sale' : 'Lease');
    };
    const labels = {
        rentMin: 'Minimum lease rate', rentMax: 'Maximum lease rate', priceMin: 'Minimum purchase price',
        priceMax: 'Maximum purchase price', sfMin: 'Minimum Available SF', sfMax: 'Maximum Available SF',
        officeMin: 'Minimum Office SF', officeMax: 'Maximum Office SF',
        warehouseMin: 'Minimum Warehouse SF', warehouseMax: 'Maximum Warehouse SF',
        height: 'Clear height', docks: 'Loading docks', doors: 'Drive-in doors',
        date: 'Availability', towns: 'Towns', allowHeight: 'Allow missing clear height',
        allowMissing: 'Allow missing critical specs', leasedDeal: 'Transaction',
    };
    const dateLabels = {now: 'Immediate / Now', three: 'Within 3 Months', six: 'Within 6 Months', future: '2027+'};
    const inRange = (value, min, max, allowMissing = false) => {
        if (empty(min) && empty(max)) return true;
        if (empty(value)) return allowMissing;
        return (empty(min) || Number(value) >= Number(min)) && (empty(max) || Number(value) <= Number(max));
    };
    function withinDate(date, key, now) {
        if (!key) return true;
        if (!date) return false;
        if (key === 'future') return date >= '2027-01-01';
        const end = new Date(now);
        const months = {three: 3, six: 6}[key] || 0;
        if (months) {
            const day = end.getUTCDate();
            end.setUTCDate(1);
            end.setUTCMonth(end.getUTCMonth() + months);
            const last = new Date(Date.UTC(end.getUTCFullYear(), end.getUTCMonth() + 1, 0)).getUTCDate();
            end.setUTCDate(Math.min(day, last));
        }
        return date <= end.toISOString().slice(0, 10);
    }
    const searchText = new WeakMap();
    function matchesSearch(row, terms) {
        if (!terms.length) return true;
        if (!searchText.has(row)) {
            searchText.set(row, [row.name, row.addressStreet, row.addressCity, row.addressState, row.addressPostalCode,
                row.eliCounty, row.description].filter(Boolean).join(' ').toLowerCase());
        }
        return terms.every(term => searchText.get(row).includes(term));
    }

    function filtered(rows, filter, query, tab, now = new Date()) {
        const terms = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
        return rows.filter(row => {
            if (!matchesTab(row, tab)) return false;
            if (tab === 'leased' && filter.leasedDeal && filter.leasedDeal !== 'both' &&
                row.eliOffering !== (filter.leasedDeal === 'sale' ? 'Sale' : 'Lease')) return false;
            if (!matchesSearch(row, terms)) return false;
            return (row.eliOffering === 'Sale' || inRange(leaseRate(row), filter.rentMin, filter.rentMax)) &&
                (row.eliOffering === 'Lease' || inRange(salePrice(row), filter.priceMin, filter.priceMax)) &&
                withinDate(row.eliAvailableOn, filter.date, now) &&
                inRange(row.eliAvailableSf, filter.sfMin, filter.sfMax, filter.allowMissing) &&
                inRange(row.officeSf, filter.officeMin, filter.officeMax) &&
                inRange(row.warehouseSf, filter.warehouseMin, filter.warehouseMax) &&
                inRange(row.eliClearHeight, filter.height, null, filter.allowHeight || filter.allowMissing) &&
                inRange(row.eliDocks, filter.docks, null, filter.allowMissing) &&
                inRange(row.eliDriveIns, filter.doors, null, filter.allowMissing) &&
                (!filter.towns?.length || filter.towns.includes(row.addressCity));
        });
    }
    return {empty, size, salePrice, leaseRate, location, tabs, labels, dateLabels, filtered};
});
