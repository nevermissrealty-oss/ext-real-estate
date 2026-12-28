define('eli-industrial-crm:views/industrial-detail',
    ['views/record/detail', 'eli-industrial-crm:views/record-showings', 'eli-industrial-crm:views/record-email-link'], (Detail, showings, emailLink) => {
    const numbers = new Intl.NumberFormat('en-US');
    const dollars = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});

    return class extends Detail {
        setup() {
            super.setup();
            if (this.model.entityType === 'RealEstateRequest') {
                this.addButton({name: 'runMatcher', text: 'Run matcher', style: 'primary'});
            } else {
                this.addButton({name: 'downloadSpecSheet', text: 'PDF spec sheet'});
                this.addDropdownItem({name: 'runMatcher', text: 'Run matcher'});
                if (this.getAcl().checkScope('Opportunity', 'create')) {
                    this.addDropdownItem({name: 'createOpportunity', text: 'Create Opportunity'});
                }
            }
            this.listenTo(this.model, 'change', () => this.renderMetrics());
        }

        afterRender() {
            super.afterRender();
            if (this.model.entityType === 'RealEstateRequest') showings(this);
            if (this.model.entityType === 'RealEstateProperty') {
                this.el.classList.add('eli-property-report-controls');
                Espo.Ajax.getRequest('EliWorkspace/summary').then(summary => {
                    if (summary.canViewOperations) this.el?.classList.add('eli-operations-allowed');
                }).catch(() => {});
            }
            this.renderMetrics();
            if (this.model.entityType === 'RealEstateProperty') emailLink(this);
            this.missingObserver?.disconnect();
            if (this.model.entityType === 'RealEstateProperty') {
                const grid = this.el?.querySelector('.record-grid');
                if (grid) {
                    const labelMissing = () => {
                        for (const item of grid.querySelectorAll('.field > .none-value')) {
                            if (item.textContent !== '—') item.textContent = '—';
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
                return amount == null ? '—' : numbers.format(amount) + suffix;
            };
            const min = value('eliMinSf');
            const max = value('eliMaxSf');
            const range = min != null && max != null ? `${numbers.format(min)}–${numbers.format(max)} SF` :
                min != null ? `From ${unit('eliMinSf', ' SF')}` : max != null ? `Up to ${unit('eliMaxSf', ' SF')}` : '—';
            const sale = value('eliOffering') === 'Sale';
            const price = sale ? (value('eliSaleTotal') ?? value('eliSalePerSf')) : value('eliAskingRent');
            const basis = sale ? (value('eliSaleTotal') == null ? '/SF' : ' total') :
                ({'USD/SF/year': '/SF/yr', 'USD/month': '/mo', 'USD/year': '/yr'}[value('eliRentBasis')] ?? ' · basis missing');
            const tiles = type === 'RealEstateProperty' ? [
                ['Available area', unit('eliAvailableSf', ' SF'), ['eliAvailableSf']],
                ['Clear height', unit('eliClearHeight', ' ft'), ['eliClearHeight']],
                ['Loading', `${unit('eliDocks', ' docks')} / ${unit('eliDriveIns', ' drive-ins')}`, ['eliDocks', 'eliDriveIns']],
                [sale ? 'Asking price' : 'Asking rent', price == null ? '—' : dollars.format(price) + basis,
                    sale ? ['eliOffering', 'eliSaleTotal', 'eliSalePerSf'] : ['eliOffering', 'eliAskingRent', 'eliRentBasis']],
            ] : [
                ['Transaction', value('eliTransaction') || '—', ['eliTransaction']],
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
            const action = this.model.entityType === 'RealEstateProperty' ? 'matchProperty' : 'match';
            this.getRouter().navigate(`#EliWorkspace/${action}/id=${encodeURIComponent(this.model.id)}`, {trigger: true});
        }

        async actionCreateOpportunity() {
            const attributes = await Espo.Ajax.getRequest('EliWorkspace/create-defaults', {
                target: 'Opportunity', source: 'RealEstateProperty', id: this.model.id,
            });
            this.getRouter().dispatch('Opportunity', 'create', {
                attributes, returnUrl: '#RealEstateProperty/view/' + encodeURIComponent(this.model.id),
            });
        }

        async actionDownloadSpecSheet() {
            try {
                Espo.Ui.notify('Preparing PDF…');
                const {pdf} = await Espo.Ajax.getRequest('EliWorkspace/report-pdf', {kind: 'property', id: this.model.id});
                const bytes = Uint8Array.from(atob(pdf), character => character.charCodeAt(0));
                const url = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
                const link = document.createElement('a');
                link.href = url;
                link.download = 'property-spec-sheet.pdf';
                link.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
                Espo.Ui.notify('Property spec sheet download started.', 'success');
            } catch {
                Espo.Ui.notify('The spec sheet could not be prepared.', 'error');
            }
        }

    };
});
