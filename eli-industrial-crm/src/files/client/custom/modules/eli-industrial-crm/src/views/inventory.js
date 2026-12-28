define('eli-industrial-crm:views/inventory', ['view', 'eli-industrial-crm:views/inventory-filters',
    'eli-industrial-crm:views/inventory-map', 'eli-industrial-crm:views/lease-expiration',
    'eli-industrial-crm:views/inventory-area', 'eli-industrial-crm:views/loopnet-client'],
    (View, rules, InventoryMap, LeaseExpiration, areas, loopnet) => {
    const money = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD', maximumFractionDigits: 2});
    const number = new Intl.NumberFormat('en-US');
    const numericAddress = new Intl.Collator(undefined, {numeric: true});
    const area = 'New Jersey Industrial Inventory';
    const asset = 'client/custom/modules/eli-industrial-crm/res/';
    const filterUnits = {rentMin: ' $/SF/yr NNN', rentMax: ' $/SF/yr NNN', priceMin: ' USD', priceMax: ' USD',
        sfMin: ' SF', sfMax: ' SF', officeMin: ' SF', officeMax: ' SF', warehouseMin: ' SF', warehouseMax: ' SF',
        height: ' ft', docks: ' docks', doors: ' doors'};

    function node(tag, text, className) {
        const element = document.createElement(tag);
        if (text != null) element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function button(text, action, className = '') {
        const element = node('button', text, 'ei-button ' + className);
        element.type = 'button';
        element.onclick = action;
        return element;
    }

    function address(row) {
        return [row.addressStreet, row.addressCity, row.addressState].filter(Boolean).join(', ') || row.name || 'Address missing';
    }

    function price(row) {
        const missing = row.eliCallBroker ? 'Call Broker' : 'Missing Price';
        if (row.eliOffering === 'Sale') {
            return rules.empty(rules.salePrice(row)) ? missing : money.format(row.eliSaleTotal) + ' total';
        }
        if (rules.empty(row.eliAskingRent) || !row.eliRentBasis) return missing;
        const basis = {'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'}[row.eliRentBasis] || '';
        return money.format(row.eliAskingRent) + basis + (row.eliLeaseTerms ? ' ' + row.eliLeaseTerms : '');
    }

    function spec(label, value, suffix) {
        return rules.empty(value) ? node('span', 'Missing ' + label, 'ei-missing') :
            node('span', number.format(value) + suffix);
    }

    function stats(row, compact = false) {
        const line = node('div', null, 'ei-specs');
        const specs = [
            ['Available SF', row.eliAvailableSf, compact ? ' SF' : ' SF Available'],
            ...[['Total Building SF', row.eliBuildingSf, ' SF Total'], ['Office SF', row.officeSf, ' SF Office'],
                ['Warehouse SF', row.warehouseSf, ' SF Warehouse']].filter(([, value]) => !rules.empty(value)),
            ['Clear height', row.eliClearHeight, '′ Clear'],
            ['Docks', row.eliDocks, ' Docks'],
            ['Drive-ins', row.eliDriveIns, ' DI'],
        ];
        const notEntered = [];
        for (const [label, value, suffix] of specs) {
            if (compact && rules.empty(value)) notEntered.push(label);
            else line.append(spec(label, value, suffix));
        }
        if (notEntered.length) {
            const missing = node('span', `${notEntered.length} specs not entered`, 'ei-missing');
            missing.title = notEntered.join(', ');
            missing.setAttribute('aria-label', missing.textContent + ': ' + missing.title);
            line.append(missing);
        }
        return line;
    }

    return class extends View {
        template = 'eli-industrial-crm:inventory';

        afterRender() {
            this.root = this.el.querySelector('.eli-inventory');
            this.root.replaceChildren(node('p', 'Loading Properties…'));
            this.storageKey = 'eli-inventory-search:' + this.getUser().id;
            this.filter = {};
            this.sort = 'size';
            this.query = '';
            this.tab = {forSale: 'sale', forLease: 'lease', leased: 'leased', all: 'all', unclassified: 'unclassified'}[this.options.primaryFilter] || 'lease';
            this.mobileMap = false;
            this.mapArea = null;
            let saved;
            try {
                saved = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
            } catch {
                saved = null;
            }
            if (saved && (Object.hasOwn(rules.tabs, saved.tab) || saved.tab === 'both')) {
                if (!this.options.primaryFilter) this.tab = saved.tab;
                this.filter = saved.filter || {};
                this.query = saved.query || '';
                this.sort = saved.sort || 'size';
            }
            try {
                const added = sessionStorage.getItem(this.storageKey + ':add');
                if (added) {
                    this.tab = added;
                    this.filter = {};
                    this.query = '';
                    sessionStorage.removeItem(this.storageKey + ':add');
                }
            } catch {
                // The inventory remains usable when storage is disabled.
            }
            Espo.Ajax.getRequest('EliWorkspace/inventory').then(result => {
                if (!this.root.isConnected) return;
                this.rows = result.properties;
                this.canCreate = result.canCreate;
                this.canGeocode = result.canGeocode;
                this.renderInventory();
            }).catch(() => {
                if (this.root.isConnected) this.root.replaceChildren(node('p', 'Properties could not be loaded. Refresh to try again.'));
            });
        }

        onRemove() {
            this.map?.remove();
        }

        breadcrumbs(filter = false) {
            const bar = node('nav', null, 'ei-breadcrumb');
            bar.setAttribute('aria-label', 'Breadcrumb');
            bar.append(filter ? button('Properties', () => this.renderInventory(), 'ei-bread-link') : node('span', 'Properties'),
                node('span', '›'), node('strong', filter ? 'Industrial Inventory' : area));
            if (filter) bar.append(node('span', '›'), node('span', 'Filter View', 'ei-filter-crumb'));
            return bar;
        }

        currentRows(tab = this.tab, filter = this.filter) {
            const base = rules.filtered(this.rows, filter, this.query, tab);
            return this.mapArea ? base.filter(row => rules.location(row) &&
                areas.contains(this.mapArea, [Number(row.eliLatitude), Number(row.eliLongitude)])) : base;
        }

        areaLabel(filter = this.filter) {
            return filter.towns?.length ? filter.towns.join(', ') : 'New Jersey';
        }

        renderInventory() {
            this.map?.remove();
            this.map = null;
            const breadcrumb = this.breadcrumbs();
            this.tabs = node('div', null, 'ei-tabs');
            this.tabs.setAttribute('aria-label', 'Inventory views');
            const panel = node('div', null, 'ei-inventory-panel');
            if (this.tab === 'leased') {
                this.root.replaceChildren(breadcrumb, this.tabs, panel);
                this.renderTabs();
                new LeaseExpiration(panel, count => {
                    this.leaseCount = count;
                    this.renderTabs();
                });
                return;
            }
            const toolbar = node('div', null, 'ei-toolbar');
            const search = node('input', null, 'ei-search');
            search.type = 'search';
            search.placeholder = 'Search address, city, ZIP, or keyword…';
            search.setAttribute('aria-label', 'Search properties');
            search.value = this.query;
            search.oninput = () => {
                this.query = search.value;
                this.updateInventory();
            };
            toolbar.append(search);
            if (this.canCreate) {
                toolbar.append(button('+ Add Property', () => {
                    const deal = this.tab === 'both' ? 'lease' : this.tab;
                    try {
                        sessionStorage.setItem(this.storageKey + ':add', deal);
                    } catch {
                        // The native form can still be opened without storage.
                    }
                    this.getRouter().navigate('#RealEstateProperty/addInventoryProperty/deal=' + deal, {trigger: true});
                }, 'ei-primary'));
            }
            if (this.canCreate) {
                Espo.Ajax.getRequest('EliSpreadsheetImport', {}, {error: xhr => { xhr.errorIsHandled = true; }}).then(() => {
                    if (!toolbar.isConnected) return;
                    const link = node('a', 'Import', 'ei-button');
                    link.href = '#EliSpreadsheetImport/spreadsheetImport/kind=properties';
                    toolbar.append(link);
                }).catch(() => {});
            }
            if (this.canGeocode) {
                const retry = button('Geocode missing', async () => {
                    if (!window.confirm('Look up addresses for properties without a map pin?')) return;
                    retry.disabled = true;
                    this.notice.textContent = 'Looking up missing coordinates…';
                    const totals = {located: 0, noMatch: 0, error: 0, incomplete: 0, skipped: 0};
                    try {
                        let after = '';
                        do {
                            const result = await Espo.Ajax.postRequest('EliPropertyGeocode', {after});
                            for (const key of Object.keys(totals)) totals[key] += result[key];
                            after = result.next;
                        } while (after && retry.isConnected);
                        if (!retry.isConnected) return;
                        this.notice.textContent = `${totals.located} located · ${totals.noMatch} no exact match · ${totals.error} errors · ${totals.incomplete} incomplete · ${totals.skipped} changed during lookup`;
                        const updated = await Espo.Ajax.getRequest('EliWorkspace/inventory');
                        if (!retry.isConnected) return;
                        this.rows = updated.properties;
                        this.updateInventory();
                    } catch {
                        if (retry.isConnected) this.notice.textContent = `Geocoding or map refresh stopped. ${totals.located} located · ${totals.noMatch} no exact match · ${totals.error} lookup errors so far. Refresh and retry.`;
                    } finally {
                        retry.disabled = false;
                    }
                });
                toolbar.append(retry);
            }
            const enrich = node('a', 'Fill missing info', 'ei-button');
            enrich.href = '#EliConnectors/loopnet';
            enrich.hidden = true;
            toolbar.prepend(enrich);
            loopnet.access().then(allowed => { if (allowed && enrich.isConnected) enrich.hidden = false; });
            toolbar.append(button('↓ Export', () => this.exportCsv()), button('Filters', () => this.renderFilters()));
            this.chips = node('div', null, 'ei-chips');
            toolbar.append(this.chips, button('Save Search', () => {
                try {
                    localStorage.setItem(this.storageKey, JSON.stringify({
                        tab: this.tab, filter: this.filter, query: this.query, sort: this.sort,
                    }));
                    this.notice.textContent = 'Search saved for this browser.';
                } catch {
                    this.notice.textContent = 'This browser does not allow saving searches.';
                }
            }));
            this.notice = node('p', null, 'ei-notice');
            this.notice.setAttribute('role', 'status');
            const split = node('div', null, 'ei-split');
            const inventory = node('section', null, 'ei-list');
            const listHeader = node('header', null, 'ei-list-header');
            this.count = node('strong');
            const sort = node('select', null, 'ei-sort');
            sort.setAttribute('aria-label', 'Sort properties');
            for (const [value, label] of [
                ['size', 'Available SF (High to Low)'], ['sizeAscending', 'Available SF (Low to High)'],
                ['address', 'Address (A–Z)'], ['price', 'Asking Price (Low to High)'],
            ]) {
                const option = node('option', label);
                option.value = value;
                sort.append(option);
            }
            sort.value = this.sort;
            sort.onchange = () => { this.sort = sort.value; this.updateInventory(false); };
            listHeader.append(this.count, sort);
            this.list = node('div', null, 'ei-rows');
            inventory.append(listHeader, this.list);
            const mapPanel = node('section', null, 'ei-map-panel');
            const areaControls = node('div', null, 'ei-map-area-controls');
            areaControls.setAttribute('aria-label', 'Draw a search area');
            areaControls.setAttribute('role', 'group');
            const surface = node('div', null, 'ei-map-surface');
            const mapTarget = node('div', null, 'ei-map');
            mapTarget.setAttribute('aria-label', 'Property map');
            const unavailable = node('p', 'Map tiles unavailable. Property pins are still shown.', 'ei-tile-warning');
            unavailable.hidden = true;
            const legend = node('div', null, 'ei-legend');
            for (const [kind, title] of [['lease', 'For Lease (Available)'], ['sale', 'For Sale'], ['leased', 'Leased'], ['mixed', 'Other']]) {
                legend.append(node('span', title, kind));
            }
            surface.append(mapTarget, unavailable, legend);
            mapPanel.append(areaControls, surface);
            split.append(inventory, mapPanel);
            const toggle = node('div', null, 'ei-mobile-toggle');
            const updateToggle = () => {
                split.dataset.mobileMap = String(this.mobileMap);
                for (const [index, control] of [...toggle.children].entries()) {
                    control.setAttribute('aria-pressed', String(index === Number(this.mobileMap)));
                }
                if (this.mobileMap && this.map && this.visible) {
                    this.map.resize();
                    this.map.render(this.visible, this.selected, !this.mapArea);
                    const selected = this.visible.find(row => row.id === this.selected);
                    if (selected) this.map.open(selected);
                }
            };
            toggle.append(button('List', () => { this.mobileMap = false; updateToggle(); }),
                button('Map', () => { this.mobileMap = true; updateToggle(); }));
            panel.append(toolbar, this.notice, toggle, split);
            this.root.replaceChildren(breadcrumb, this.tabs, panel);
            this.map = new InventoryMap(mapTarget, unavailable, row => this.select(row), row => this.popup(row));
            this.map.attachAreaSearch(areaControls, this.mapArea, shape => {
                this.mapArea = shape;
                this.updateInventory(false);
            });
            updateToggle();
            this.updateInventory();
        }

        renderTabs() {
            this.tabs.replaceChildren();
            for (const [key, label] of Object.entries(rules.tabs)) {
                const count = key === 'leased' ? (this.leaseCount ?? this.rows.filter(row => row.status === 'Leased').length) : this.currentRows(key).length;
                const tab = button(label + ' (' + count + ')', () => {
                    if (key === 'leased' || this.tab === 'leased') {
                        const filter = {leased: 'leased', sale: 'forSale', lease: 'forLease', all: 'all', unclassified: 'unclassified'}[key];
                        this.getRouter().navigate('#RealEstateProperty/list/primaryFilter=' + filter, {trigger: true});
                        return;
                    }
                    this.tab = key;
                    this.selected = null;
                    this.updateInventory();
                });
                tab.setAttribute('aria-pressed', String(key === this.tab));
                this.tabs.append(tab);
            }
        }

        updateInventory(fit = true) {
            this.renderTabs();
            this.chips.replaceChildren();
            if (this.tab === 'sale' || this.tab === 'lease') {
                this.chips.append(button('Transaction: ' + rules.tabs[this.tab] + ' ×', () => { this.tab = 'both'; this.updateInventory(); }, 'ei-chip'));
            }
            if (this.mapArea) {
                const chip = button(`${areas.labels[this.mapArea.kind]} map area ×`, () => this.map.clearAreaSearch(), 'ei-chip');
                chip.setAttribute('aria-label', 'Clear map area filter');
                this.chips.append(chip);
            }
            for (const [key, value] of Object.entries(this.filter)) {
                if ((key === 'leasedDeal' && this.tab !== 'leased') || rules.empty(value) || value === false || (Array.isArray(value) && !value.length)) continue;
                const formatted = key === 'date' ? rules.dateLabels[value] : Array.isArray(value) ? value.join(', ') :
                    value === true ? '' : key === 'leasedDeal' ? (rules.tabs[value] || 'Both') :
                        filterUnits[key] ? number.format(Number(value)) + filterUnits[key] : String(value);
                const chip = button(rules.labels[key] + (formatted ? ': ' + formatted : '') + ' ×', () => {
                    delete this.filter[key];
                    this.updateInventory();
                }, 'ei-chip');
                chip.setAttribute('aria-label', 'Remove ' + rules.labels[key] + ' filter');
                this.chips.append(chip);
            }

            this.visible = this.currentRows().sort((a, b) => {
                if (this.sort === 'address') return address(a).localeCompare(address(b));
                if (this.sort === 'price') {
                    const ask = r => r.eliOffering === 'Sale' ? rules.salePrice(r) : rules.leaseRate(r);
                    return (ask(a) ?? Infinity) - (ask(b) ?? Infinity) || address(a).localeCompare(address(b));
                }
                const left = rules.size(a), right = rules.size(b);
                if (left < 0 || right < 0) return right - left;
                return (this.sort === 'sizeAscending' ? left - right : right - left) || numericAddress.compare(address(a), address(b));
            });
            this.count.textContent = this.visible.length + ' Properties Found · ' + this.areaLabel() +
                (this.mapArea ? ' · inside map area' : '');
            if (!this.visible.some(row => row.id === this.selected)) this.selected = null;
            const pinned = this.visible.filter(rules.location);
            if (!this.selected && fit && pinned.length) this.selected = pinned[0].id;
            this.page = 0;
            this.renderRows();
            this.map.render(this.visible, this.selected, fit);
            const selected = this.visible.find(row => row.id === this.selected);
            if (selected && fit) this.map.open(selected);
            if (!selected) this.map.map.closePopup();
        }

        renderRows() {
            this.list.replaceChildren();
            if (!this.visible.length) this.list.append(node('p', 'No properties match the current filters.', 'ei-empty'));
            const size = 20;
            const start = (this.page || 0) * size;
            let pin = this.visible.slice(0, start).filter(rules.location).length;
            for (const row of this.visible.slice(start, start + size)) {
                const item = node('article', null, 'ei-row' + (row.id === this.selected ? ' selected' : ''));
                const photo = row.photoId ? '?entryPoint=image&size=small&id=' + encodeURIComponent(row.photoId) :
                    row.fixturePhoto ? asset + 'fixture-warehouse.png' : null;
                if (photo) {
                    const image = node('img', null, 'ei-photo');
                    image.src = this.getBasePath() + photo;
                    image.alt = row.photoId ? 'Property photo' : 'Synthetic warehouse photo';
                    item.append(image);
                } else {
                    item.append(node('span', 'No photo', 'ei-photo ei-no-photo'));
                }
                const body = node('div', null, 'ei-row-body');
                const locationLabel = address(row);
                const title = node('a', row.name || locationLabel, 'ei-row-title');
                title.href = '#RealEstateProperty/view/' + encodeURIComponent(row.id);
                if (row.name && row.name !== locationLabel) title.append(node('small', locationLabel, 'ei-row-address'));
                const pricing = node('div', null, 'ei-price');
                const amount = price(row);
                pricing.append(node('span', amount, amount === 'Missing Price' ? 'ei-amount ei-missing' : 'ei-amount'),
                    node('span', (row.eliOffering === 'Sale' ? 'Sale' :
                        row.eliOffering === 'Lease' ? 'Lease' : row.eliOffering || 'Deal type missing') +
                        ' — ' + (row.status || 'Status missing'), 'ei-deal'));
                const details = node('a', 'View details', 'ei-row-details');
                details.href = '#RealEstateProperty/view/' + row.id;
                pricing.append(details);
                body.append(title, stats(row, true), pricing);
                const location = rules.location(row) ?
                    button('Pin #' + ++pin, () => this.select(row), 'ei-location ei-row-pin') :
                    node('span', 'No map location yet', 'ei-location');
                if (row.eliGeocodeStatus && !rules.location(row)) {
                    location.title = 'Check the address or place the pin on the map.';
                }
                const acl = this.getAcl();
                if (!rules.location(row) && this.map.map && acl.checkScope('RealEstateProperty', 'edit') &&
                    acl.checkField('RealEstateProperty', 'eliLatitude', 'edit') &&
                    acl.checkField('RealEstateProperty', 'eliLongitude', 'edit')) {
                    pricing.append(button('Place pin', () => this.placePin(row)));
                }
                pricing.append(location);
                item.append(body);
                item.onclick = event => {
                    if (!event.target.closest('a, button')) this.select(row);
                };
                item.dataset.property = row.id;
                this.list.append(item);
            }
            if (this.visible.length > size) {
                const pages = node('div', null, 'eli-actions');
                const move = delta => {
                    this.page = (this.page || 0) + delta;
                    this.renderRows();
                    this.list.scrollTop = 0;
                    this.list.querySelector(delta > 0 ? '.ei-prev' : '.ei-next')?.focus();
                };
                const previous = button('Previous page', () => move(-1), 'ei-prev');
                const next = button('Next page', () => move(1), 'ei-next');
                previous.disabled = start === 0;
                next.disabled = start + size >= this.visible.length;
                pages.append(previous, node('span', `${start + 1}–${Math.min(start + size, this.visible.length)} of ${this.visible.length}`), next);
                this.list.append(pages);
            }
        }

        placePin(row) {
            const map = this.map.map;
            if (!map || !window.confirm('Place a manual pin for ' + address(row) + '? Select its exact location on the map.')) return;
            if (this.pendingPin) map.off('click', this.pendingPin);
            this.notice.textContent = 'Select the exact property location on the map.';
            this.pendingPin = async ({latlng}) => {
                this.pendingPin = null;
                if (!window.confirm('Save this map location for ' + address(row) + '?')) {
                    this.notice.textContent = 'Pin placement cancelled.';
                    return;
                }
                try {
                    await Espo.Ajax.putRequest('RealEstateProperty/' + encodeURIComponent(row.id),
                        {eliLatitude: latlng.lat, eliLongitude: latlng.lng});
                    const updated = await Espo.Ajax.getRequest('EliWorkspace/inventory');
                    if (!this.el?.isConnected) return;
                    this.rows = updated.properties;
                    this.selected = row.id;
                    this.updateInventory();
                    this.notice.textContent = 'Manual pin saved.';
                } catch {
                    this.notice.textContent = 'Could not save or refresh the pin. Reload the property to check its location.';
                }
            };
            map.once('click', this.pendingPin);
        }

        select(row) {
            this.selected = row.id;
            const page = Math.floor(this.visible.findIndex(item => item.id === row.id) / 20);
            if (page >= 0 && page !== this.page) {
                this.page = page;
                this.renderRows();
            }
            // Update the highlight in place so keyboard focus stays on the activating control.
            for (const item of this.list.children) item.classList.toggle('selected', item.dataset.property === row.id);
            [...this.list.children].find(item => item.dataset.property === row.id)?.scrollIntoView({block: 'nearest'});
            this.map.render(this.visible, row.id);
            this.map.open(row);
        }

        popup(row) {
            const box = node('div', null, 'ei-popup');
            const details = node('a', 'View Details →', 'ei-button ei-accent');
            details.href = '#RealEstateProperty/view/' + row.id;
            box.append(node('strong', address(row)), stats(row),
                node('p', 'Asking: ' + price(row) + '  ·  Status: ' + (row.status || '—')), details);
            return box;
        }

        exportCsv() {
            const quote = value => {
                let text = String(value ?? '');
                if (typeof value !== 'number' && /^\s*[=+@-]/.test(text)) text = "'" + text;
                return '"' + text.replaceAll('"', '""') + '"';
            };
            const columns = ['Property', 'Address', 'Town', 'ZIP', 'Available SF', 'Clear height', 'Loading docks',
                'Drive-in doors', 'Asking price', 'Deal type', 'Status', 'Availability date'];
            const rows = this.visible.map(row => [row.name, row.addressStreet, row.addressCity, row.addressPostalCode,
                row.eliAvailableSf, row.eliClearHeight, row.eliDocks, row.eliDriveIns, price(row), row.eliOffering, row.status, row.eliAvailableOn]);
            const url = URL.createObjectURL(new Blob([[columns, ...rows].map(row => row.map(quote).join(',')).join('\r\n')],
                {type: 'text/csv;charset=utf-8'}));
            const link = node('a');
            link.href = url;
            link.download = 'industrial-properties.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        }

        renderFilters() {
            this.map?.remove();
            this.map = null;
            const panel = node('section', null, 'ei-filter-panel');
            const top = node('header', null, 'ei-filter-top');
            const columns = node('div', null, 'ei-filter-columns');
            const footer = node('footer', null, 'ei-filter-footer');
            const hint = node('p');
            const total = node('span', null, 'ei-count-badge');
            let draft = {...this.filter};
            let activeTab = this.tab;
            const show = () => {
                this.filter = draft;
                this.tab = activeTab;
                this.selected = null;
                this.renderInventory();
            };
            const apply = button('', show, 'ei-accent');
            const done = button('', show, 'ei-accent');
            const update = () => {
                const count = this.currentRows(activeTab, draft).length;
                total.textContent = count + ' matching properties';
                apply.textContent = 'Apply Filters (' + count + ' Properties)';
                done.textContent = 'Show ' + count + ' Properties →';
                hint.textContent = 'Currently filtering ' + count + ' properties in ' + this.areaLabel(draft);
            };
            const reset = () => { draft = {}; activeTab = this.tab; fill(); };
            top.append(node('h2', 'Filter Properties — Industrial & Warehouse'), total, button('Reset All', reset), apply);
            footer.append(hint, button('Cancel', () => this.renderInventory()), button('Reset All Filters', reset), done);

            const group = (section, label) => {
                const field = node('fieldset');
                field.append(node('legend', label));
                section.append(field);
                return field;
            };
            const picks = (field, values, current, change) => {
                const list = node('div', null, 'ei-picks');
                for (const [value, label] of values) {
                    const control = button(label, () => {
                        change(value);
                        for (const item of list.children) item.setAttribute('aria-pressed', String(item === control));
                        update();
                    });
                    control.setAttribute('aria-pressed', String(value === current));
                    list.append(control);
                }
                field.append(list);
            };
            const range = (parent, min, max, shortcuts) => {
                const line = node('div', null, 'ei-range');
                const controls = [min, max].map((key, index) => {
                    const label = node('label', index ? 'Max' : 'Min');
                    const input = node('input');
                    input.type = 'number';
                    input.min = 0;
                    input.step = 'any';
                    input.value = draft[key] ?? '';
                    input.placeholder = index ? 'No max' : 'No min';
                    input.setAttribute('aria-label', rules.labels[key]);
                    input.oninput = () => { draft[key] = input.value === '' ? null : input.valueAsNumber; update(); };
                    label.append(input);
                    return [label, input];
                });
                line.append(controls[0][0], node('span', 'to'), controls[1][0]);
                parent.append(line);
                if (shortcuts) {
                    parent.append(node('p', 'Popular quick selections', 'ei-caption'));
                    const key = ([low, high]) => String(low ?? '') + ':' + String(high ?? '');
                    picks(parent, shortcuts.map(([label, low, high]) => [key([low, high]), label]), key([draft[min], draft[max]]),
                        value => {
                            const [low, high] = value.split(':');
                            draft[min] = low === '' ? null : Number(low);
                            draft[max] = high === '' ? null : Number(high);
                            controls[0][1].value = low;
                            controls[1][1].value = high;
                        });
                    for (const [, input] of controls) {
                        const updateRange = input.oninput;
                        input.oninput = () => {
                            updateRange();
                            for (const pick of parent.querySelectorAll('.ei-picks button')) pick.setAttribute('aria-pressed', 'false');
                        };
                    }
                }
            };
            const check = (field, label, checked, change) => {
                const box = node('input');
                box.type = 'checkbox';
                box.checked = checked;
                box.onchange = () => { change(box.checked); update(); };
                const wrapper = node('label', null, 'ei-check');
                wrapper.append(box, node('span', label));
                field.append(wrapper);
            };
            const minimum = (field, key, values, suffix = '+') => {
                picks(field, [[null, 'Any'], ...values.map(value => [value, value + suffix])], draft[key] ?? null,
                    value => { draft[key] = value; });
            };
            const fill = () => {
                columns.replaceChildren();
                const economics = node('section');
                economics.append(node('h3', 'Transaction & Economics'));
                picks(group(economics, 'Transaction Type'), [['lease', 'For Lease'], ['sale', 'For Sale'], ['both', 'Both'],
                    ['all', 'All'], ['unclassified', 'Unclassified']],
                    activeTab === 'leased' ? draft.leasedDeal || 'both' : activeTab, value => {
                        if (activeTab === 'leased') draft.leasedDeal = value;
                        else activeTab = value;
                    });
                range(group(economics, 'Lease Rate ($/SF NNN)'), 'rentMin', 'rentMax',
                    [['Any', null, null], ['Under $12', null, 11.99], ['$12–$16', 12, 16], ['$16–$20', 16, 20], ['$20+', 20, null]]);
                range(group(economics, 'Purchase Price (For Sale)'), 'priceMin', 'priceMax');
                picks(group(economics, 'Availability Date'), [[null, 'Any'], ...Object.entries(rules.dateLabels)], draft.date ?? null,
                    value => { draft.date = value; });

                const building = node('section');
                building.append(node('h3', 'Building Specs'));
                range(group(building, 'Building Size (Available SF)'), 'sfMin', 'sfMax',
                    [['10k–25k', 10000, 25000], ['25k–50k', 25000, 50000], ['50k–100k', 50000, 100000],
                        ['100k–250k', 100000, 250000], ['250k+', 250000, null]]);
                if (this.getAcl().checkField('RealEstateProperty', 'officeSf')) {
                    range(group(building, 'Office SF'), 'officeMin', 'officeMax');
                }
                if (this.getAcl().checkField('RealEstateProperty', 'warehouseSf')) {
                    range(group(building, 'Warehouse SF'), 'warehouseMin', 'warehouseMax');
                }
                const height = group(building, 'Clear Height (Ceiling)');
                minimum(height, 'height', [24, 28, 32, 36, 40], '′+');
                check(height, 'Allow missing clear height spec', !!draft.allowHeight, value => { draft.allowHeight = value; });
                minimum(group(building, 'Loading Docks (Min)'), 'docks', [2, 6, 10, 20, 30]);
                minimum(group(building, 'Drive-In Doors (Min)'), 'doors', [1, 2, 4]);

                const location = node('section');
                location.append(node('h3', 'Location & Data Completeness'));
                const towns = group(location, 'Towns');
                towns.classList.add('ei-town-list');
                for (const town of [...new Set(this.rows.map(row => row.addressCity).filter(Boolean))].sort()) {
                    check(towns, town, (draft.towns || []).includes(town), checked => {
                        const values = new Set(draft.towns || []);
                        if (checked) values.add(town); else values.delete(town);
                        draft.towns = [...values];
                    });
                }
                check(group(location, 'Data Completeness'), 'Show properties with missing critical specs (amber indicators)',
                    !!draft.allowMissing, value => { draft.allowMissing = value; });
                columns.append(economics, building, location);
                update();
            };
            panel.append(top, columns, footer);
            this.root.replaceChildren(this.breadcrumbs(true), panel);
            fill();
        }
    };
});
