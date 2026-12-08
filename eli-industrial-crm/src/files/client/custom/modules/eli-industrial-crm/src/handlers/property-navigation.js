define('eli-industrial-crm:handlers/property-navigation', [], () => {
    const pages = {RealEstateProperty: 'Properties', EliListing: 'Listings', EliLease: 'Leases'};

    return class {
        process(view) {
            view.on('after:render', () => {
                const anchor = view.el.querySelector('.search-container') ?? view.el.querySelector('.list-container');
                if (!anchor || view.el.querySelector('.eli-property-navigation')) return;

                const nav = document.createElement('nav');
                nav.className = 'eli-property-navigation';
                nav.setAttribute('aria-label', 'Property records');
                for (const [scope, title] of Object.entries(pages)) {
                    if (!view.getAcl().checkScope(scope, 'read')) continue;
                    const link = document.createElement('a');
                    link.href = `#${scope}`;
                    link.textContent = title;
                    if (scope === view.scope) link.setAttribute('aria-current', 'page');
                    nav.append(link);
                }
                anchor.before(nav);
                if (view.scope !== 'EliListing') return;

                const filters = document.createElement('nav');
                filters.className = 'eli-property-navigation eli-listing-navigation';
                filters.setAttribute('aria-label', 'Listing types');
                const active = view.options.params?.primaryFilter ?? '';
                for (const [filter, title] of [['', 'All listings'], ['sale', 'Sale'], ['lease', 'Lease']]) {
                    const link = document.createElement('a');
                    link.href = filter ? `#EliListing/list/primaryFilter=${filter}` : '#EliListing';
                    link.textContent = title;
                    if (filter === active) link.setAttribute('aria-current', 'page');
                    filters.append(link);
                }
                anchor.before(filters);
            });
        }
    };
});
