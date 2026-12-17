define('eli-industrial-crm:views/industrial-detail', ['views/record/detail'], Detail => {
    const numbers = new Intl.NumberFormat('en-US');
    const dollars = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});

    return class extends Detail {
        setup() {
            super.setup();
            if (this.model.entityType === 'RealEstateRequest') {
                this.addButton({name: 'runMatcher', text: 'Run matcher', style: 'primary'});
            } else if (this.getAcl().checkScope('Meeting', 'create')) {
                this.addButton({name: 'recordShowing', text: 'Record showing'});
            }
            this.listenTo(this.model, 'change', () => this.renderMetrics());
        }

        afterRender() {
            super.afterRender();
            this.renderMetrics();
            this.missingObserver?.disconnect();
            if (this.model.entityType === 'RealEstateProperty') {
                const grid = this.el?.querySelector('.record-grid');
                if (grid) {
                    const labelMissing = () => {
                        for (const item of grid.querySelectorAll('.field > .none-value')) {
                            if (item.textContent !== 'Missing') item.textContent = 'Missing';
                        }
                    };
                    labelMissing();
                    this.missingObserver = new MutationObserver(labelMissing);
                    this.missingObserver.observe(grid, {childList: true, subtree: true});
                }
            }
        }

        remove() {
            this.missingObserver?.disconnect();
            return super.remove();
        }

        renderMetrics() {
            const grid = this.el?.querySelector('.record-grid');
            if (!grid) return;
            const type = this.model.entityType;
            const value = name => this.model.get(name);
            const read = names => names.every(name => this.getAcl().checkField(type, name, 'read'));
            const unit = (name, suffix = '') => {
                const amount = value(name);
                return amount == null ? 'Missing' : numbers.format(amount) + suffix;
            };
            const min = value('eliMinSf');
            const max = value('eliMaxSf');
            const range = min != null && max != null ? `${numbers.format(min)}–${numbers.format(max)} SF` :
                min != null ? `From ${unit('eliMinSf', ' SF')}` : max != null ? `Up to ${unit('eliMaxSf', ' SF')}` : 'Missing';
            const sale = value('eliOffering') === 'Sale';
            const price = sale ? (value('eliSaleTotal') ?? value('eliSalePerSf')) : value('eliAskingRent');
            const basis = sale ? (value('eliSaleTotal') == null ? '/SF' : ' total') :
                ({'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'}[value('eliRentBasis')] ?? ' · basis missing');
            const tiles = type === 'RealEstateProperty' ? [
                ['Available area', unit('eliAvailableSf', ' SF'), ['eliAvailableSf']],
                ['Clear height', unit('eliClearHeight', ' ft'), ['eliClearHeight']],
                ['Loading', `${unit('eliDocks', ' docks')} / ${unit('eliDriveIns', ' drive-ins')}`, ['eliDocks', 'eliDriveIns']],
                [sale ? 'Asking price' : 'Asking rent', price == null ? 'Missing' : dollars.format(price) + basis,
                    sale ? ['eliOffering', 'eliSaleTotal', 'eliSalePerSf'] : ['eliOffering', 'eliAskingRent', 'eliRentBasis']],
            ] : [
                ['Transaction', value('eliTransaction') || 'Missing', ['eliTransaction']],
                ['Required area', range, ['eliMinSf', 'eliMaxSf']],
                ['Clear height', unit('eliClearHeight', ' ft'), ['eliClearHeight']],
                ['Docks', unit('eliDocks'), ['eliDocks']],
            ];
            this.el.querySelector('.eli-record-metrics')?.remove();
            const metrics = document.createElement('dl');
            metrics.className = 'eli-record-metrics';
            for (const [label, detail, fields] of tiles) {
                if (!read(fields)) continue;
                const tile = document.createElement('div');
                const title = document.createElement('dt');
                title.textContent = label;
                const amount = document.createElement('dd');
                amount.textContent = detail;
                tile.append(title, amount);
                metrics.append(tile);
            }
            if (metrics.children.length) grid.before(metrics);
        }

        actionRunMatcher() {
            this.getRouter().navigate('#EliWorkspace/match/id=' + this.model.id, {trigger: true});
        }

        actionRecordShowing() {
            this.getRouter().navigate('#EliWorkspace/showing/id=' + this.model.id, {trigger: true});
        }
    };
});
