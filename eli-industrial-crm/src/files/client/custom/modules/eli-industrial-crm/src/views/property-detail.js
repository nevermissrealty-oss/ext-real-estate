define('eli-industrial-crm:views/property-detail', ['views/detail', 'eli-industrial-crm:views/inventory-map',
    'eli-industrial-crm:views/loopnet-client', 'eli-industrial-crm:views/record-showings',
    'eli-industrial-crm:views/record-link-actions'], (Detail, InventoryMap, loopnet, showings, linkActions) => {
    const sections = [
        ['Overview', 'Overview'], ['People', 'People'], ['Specs', 'Industrial specifications'],
        ['Pricing', 'Pricing and terms'], ['Map', 'Geocoding'], ['Record Info', 'Record information'],
        ['Stream', 'stream'], ['Quick Log', 'eliQuickActivities'], ['Working notes', 'eliWorkingNotes'], ['Listings', 'eliListings'],
        ['Leases', 'eliLeases'], ['Opportunities', 'opportunities'], ['Showings', 'eliRecordShowings'], ['Documents', 'documents'],
        ['Activities', 'activities'], ['History', 'history'], ['Tasks', 'tasks'],
    ];
    const folded = new Set(['Map', 'Record Info', 'Stream', 'Listings', 'Leases', 'Documents', 'History', 'Tasks']);
    const emptyPanels = {
        'Quick Log': 'No activities logged yet.', Listings: 'No listings yet.', Leases: 'No leases yet.',
        Opportunities: 'No opportunities yet.', Documents: 'No documents yet.', Activities: 'No activities yet.',
        History: 'No activity history yet.', Tasks: 'No tasks yet.',
    };
    return class extends Detail {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate:contacts', () => {
                const body = this.el.querySelector('[data-eli-section="People"] > .panel-body');
                if (body) this.showPeople(body);
            });
        }
        afterRender() {
            super.afterRender();
            this.detailMap?.map.remove();
            this.detailMap = null;
            this.jumpObserver?.disconnect();
            if (this.jumpScroll) window.removeEventListener('scroll', this.jumpScroll);
            this.jumpScroll = () => this.updateJumpPosition();
            window.addEventListener('scroll', this.jumpScroll, {passive: true});
            this.jumpObserver = new MutationObserver(() => this.setupPropertySections());
            this.jumpObserver.observe(this.el, {childList: true, subtree: true});
            showings(this);
            this.setupPropertySections();
        }
        onRemove() {
            this.detailMap?.map.remove();
            this.detailMap = null;
            this.jumpObserver?.disconnect();
            if (this.jumpScroll) window.removeEventListener('scroll', this.jumpScroll);
            super.onRemove();
        }
        updateJumpPosition() {
            const metrics = this.el.querySelector('.eli-record-metrics');
            const nav = this.el.querySelector('.eli-property-jumps');
            const grid = this.el.querySelector('.record-grid');
            if (!metrics || !nav || !grid) return;
            const fixed = metrics.getBoundingClientRect().bottom < 0;
            const rect = grid.getBoundingClientRect();
            nav.classList.toggle('is-fixed', fixed);
            nav.style.left = fixed ? `${rect.left}px` : '';
            nav.style.width = fixed ? `${rect.width}px` : '';
        }
        setupPropertySections() {
            const metrics = this.el.querySelector('.eli-record-metrics');
            if (!metrics) return;
            if (!this.el.querySelector('.eli-property-jumps')) {
                const nav = document.createElement('nav');
                nav.className = 'eli-property-jumps';
                nav.setAttribute('aria-label', 'Property sections');
                for (const [name] of sections) {
                    const button = document.createElement('button');
                    button.type = 'button'; button.textContent = name;
                    button.addEventListener('click', () => {
                        const panel = this.el.querySelector(`[data-eli-section="${name}"]`);
                        if (!panel) { Espo.Ui.error(`${name} is not available for this record.`); return; }
                        panel.dataset.eliUserToggled = '1';
                        (this.propertySectionState ??= new Map()).set(name, true);
                        this.setSectionOpen(panel, true);
                        panel.scrollIntoView({behavior: 'smooth', block: 'start'});
                    });
                    nav.append(button);
                }
                const actions = document.createElement('div');
                actions.className = 'eli-enrichment-action';
                metrics.before(actions);
                loopnet.access().then(allowed => {
                    if (!actions.isConnected || !allowed) return;
                    const link = document.createElement('a');
                    link.className = 'btn btn-primary eli-fill-missing';
                    link.textContent = 'Fill missing info';
                    link.href = '#EliConnectors/loopnet/id=' + encodeURIComponent(this.model.id);
                    actions.append(link);
                });
                metrics.after(nav);
                this.updateJumpPosition();
            }
            for (const [name, key] of sections) {
                const panel = [...this.el.querySelectorAll('.panel.headered')].find(p =>
                    p.dataset.name === key || p.querySelector(':scope > .panel-heading .panel-title')?.textContent.trim() === key);
                if (!panel) continue;
                if (emptyPanels[name]) {
                    for (const empty of panel.querySelectorAll('.panel-body .no-data')) {
                        if (empty.textContent.trim() !== emptyPanels[name]) empty.textContent = emptyPanels[name];
                    }
                }
                if (panel.dataset.eliSection) {
                    if (folded.has(name) && !['Map', 'Record Info'].includes(name) && !panel.dataset.eliUserToggled && panel.querySelector(':scope > .panel-body')?.hidden &&
                        panel.querySelector('tbody tr[data-id], .stream-record')) this.setSectionOpen(panel, true);
                    continue;
                }
                panel.dataset.eliSection = name;
                const heading = panel.querySelector(':scope > .panel-heading');
                const body = panel.querySelector(':scope > .panel-body');
                if (!heading || !body) continue;
                const toggle = document.createElement('button');
                toggle.type = 'button'; toggle.className = 'eli-section-toggle';
                toggle.addEventListener('click', () => {
                    panel.dataset.eliUserToggled = '1';
                    (this.propertySectionState ??= new Map()).set(name, body.hidden);
                    this.setSectionOpen(panel, body.hidden);
                });
                heading.prepend(toggle);
                if (this.propertySectionState?.has(name)) panel.dataset.eliUserToggled = '1';
                this.setSectionOpen(panel, this.propertySectionState?.get(name) ?? !folded.has(name));
                if (['Overview', 'People', 'Specs', 'Pricing', 'Map', 'Record Info'].includes(name)) {
                    const blank = [...body.querySelectorAll('.cell[data-name]')].filter(cell => {
                        if (['eliBuildingSf', 'officeSf', 'warehouseSf'].includes(cell.dataset.name)) return false;
                        if (cell.dataset.name === 'address' && ['addressStreet', 'addressCity', 'addressState', 'addressPostalCode', 'addressCountry']
                            .some(part => this.model.get(part))) return false;
                        const value = this.model.get(cell.dataset.name);
                        return value == null || value === '' || (Array.isArray(value) && !value.length);
                    });
                    if (name === 'People') {
                        linkActions(this, body, 'contacts', 'Contact', true);
                        this.showPeople(body);
                    }
                    if (blank.length) {
                        blank.forEach(cell => cell.hidden = true);
                        const show = document.createElement('button'); show.type = 'button';
                        show.className = 'eli-show-missing'; show.textContent = 'Show missing fields';
                        show.addEventListener('click', () => {
                            const reveal = blank[0].hidden; blank.forEach(cell => cell.hidden = !reveal);
                            show.textContent = reveal ? 'Hide missing fields' : 'Show missing fields';
                        });
                        body.append(show);
                    }
                }
            }
        }
        async showPeople(body) {
            body.querySelector(':scope > .eli-property-people')?.remove();
            const area = document.createElement('div');
            area.className = 'eli-property-people';
            area.textContent = 'Loading linked people…';
            body.prepend(area);
            try {
                if (!this.getAcl().checkScope('Contact', 'read') || !this.getAcl().checkField('Contact', 'name')) {
                    area.textContent = 'Contacts are not available.';
                    return;
                }
                const [direct, related] = await Promise.all([
                    this.getAcl().checkField('RealEstateProperty', 'contacts') ?
                        Espo.Ajax.getRequest(`RealEstateProperty/${this.model.id}/contacts`, {select: 'name,title,phoneNumber', maxSize: 200}) :
                        {list: []},
                    Espo.Ajax.getRequest('EliWorkspace/property-people', {id: this.model.id}),
                ]);
                const contacts = new Map([...related, ...direct.list].map(contact => [contact.id, contact]));
                area.replaceChildren();
                if (!contacts.size) {
                    area.append(document.createTextNode('No contacts linked. '));
                    if (this.getAcl().checkModel(this.model, 'edit')) {
                        const link = document.createElement('a');
                        link.href = `#RealEstateProperty/edit/${this.model.id}`;
                        link.textContent = 'Link a contact'; area.append(link);
                    }
                }
                for (const contact of contacts.values()) {
                    const row = document.createElement('p');
                    const link = document.createElement('a'); link.href = `#Contact/view/${contact.id}`;
                    link.textContent = contact.name || 'Unnamed contact';
                    const role = (this.model.get('contactsColumns') || {})[contact.id]?.role;
                    row.append(link, document.createTextNode(` — ${role || contact.title || 'Role not entered'} — ${contact.phoneNumber || 'Phone not entered'}`));
                    area.append(row);
                }
                if (this.model.get('accountId') && this.getAcl().checkScope('Account', 'read')) {
                    try {
                        const account = await Espo.Ajax.getRequest(`Account/${this.model.get('accountId')}`);
                        const row = document.createElement('p');
                        const link = document.createElement('a'); link.href = `#Account/view/${account.id}`;
                        link.textContent = account.name || 'Company';
                        row.append(link, document.createTextNode(` — Company — ${account.phoneNumber || 'Phone not entered'}`));
                        area.prepend(row);
                    } catch (_) {
                        const row = document.createElement('p'); row.textContent = 'Company details could not be loaded.';
                        area.prepend(row);
                    }
                }
            } catch (_) {
                area.textContent = 'Linked contacts could not be loaded. Refresh the page to try again.';
            }
        }
        showPropertyMap(body) {
            const area = document.createElement('div');
            area.className = 'eli-detail-map';
            const status = document.createElement('p');
            status.setAttribute('role', 'status');
            const tiles = document.createElement('p');
            tiles.textContent = 'Map tiles are unavailable.';
            tiles.hidden = true;
            const target = document.createElement('div');
            target.style.height = '280px';
            body.prepend(area);
            area.append(status, tiles, target);
            const map = this.detailMap = new InventoryMap(target, tiles, () => {}, () => {
                const label = document.createElement('span');
                label.textContent = this.model.get('name');
                return label;
            });
            const draw = () => {
                const row = {...this.model.attributes, id: this.model.id};
                map.render([row], row.id);
                requestAnimationFrame(() => {
                    if (!target.isConnected || body.hidden) return;
                    map.map.invalidateSize({pan: false});
                    if (map.rows.length) map.map.setView(map.coords(row), 15, {animate: false});
                });
                status.textContent = map.rows.length ? 'On map' :
                    'Not on map yet. Check the address or place the pin manually.';
            };
            draw();
            const acl = this.getAcl();
            if (!acl.checkModel(this.model, 'edit') ||
                !['eliLatitude', 'eliLongitude'].every(field => acl.checkField('RealEstateProperty', field, 'edit'))) return;
            const control = (label, action) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-default';
                button.textContent = label;
                button.onclick = action;
                area.append(button);
                return button;
            };
            const run = async (button, work) => {
                button.disabled = true;
                try {
                    await work();
                    const row = await Espo.Ajax.getRequest('RealEstateProperty/' + encodeURIComponent(this.model.id));
                    if (!area.isConnected) return;
                    this.model.set(row);
                    draw();
                } catch {
                    status.textContent = 'Could not update the map. Reload and try again.';
                } finally {
                    button.disabled = false;
                }
            };
            const retry = control('Retry address lookup', () => run(retry, () =>
                Espo.Ajax.postRequest('EliPropertyGeocode', {propertyId: this.model.id}, {timeout: 12000})));
            const place = control('Place pin manually', () => {
                status.textContent = 'Select the exact location on the map.';
                place.disabled = true;
                map.map.once('click', ({latlng}) => {
                    place.disabled = false;
                    if (!window.confirm('Save this location as a manual pin?')) {
                        draw();
                        return;
                    }
                    run(place, () => Espo.Ajax.putRequest('RealEstateProperty/' + encodeURIComponent(this.model.id),
                        {eliLatitude: latlng.lat, eliLongitude: latlng.lng}));
                });
            });
        }

        setSectionOpen(panel, open) {
            const body = panel.querySelector(':scope > .panel-body');
            const button = panel.querySelector(':scope > .panel-heading > .eli-section-toggle');
            if (!body || !button) return;
            body.hidden = !open;
            if (open && panel.dataset.eliSection === 'Map' && !body.querySelector('.eli-detail-map')) {
                this.showPropertyMap(body);
            } else if (open && panel.dataset.eliSection === 'Map') {
                const map = this.detailMap;
                requestAnimationFrame(() => {
                    if (!map || !body.isConnected || body.hidden) return;
                    map.map.invalidateSize({pan: false});
                    if (map.rows.length) map.map.setView(map.coords(map.rows[0]), 15, {animate: false});
                });
            }
            button.textContent = open ? '▾' : '▸';
            button.setAttribute('aria-expanded', String(open));
            button.setAttribute('aria-label', `${open ? 'Collapse' : 'Expand'} ${panel.dataset.eliSection}`);
        }
    };
});
