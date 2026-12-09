define('eli-industrial-crm:views/industrial-search', ['views/record/search'], Search => {
    return class extends Search {
        resetFilters() {
            this.presetName = this.options.primaryFiltersDisabled ? this.primary : null;
            this.bool = {};
            super.resetFilters();
        }

        async updateCollection() {
            this.collection.abortLastFetch();
            this.collection.where = this.searchManager.getWhere();
            this.collection.offset = 0;
            const list = this.el.closest('#main')?.querySelector('.list-container');
            list?.classList.add('eli-search-loading');
            list?.setAttribute('aria-busy', 'true');
            const request = this.collection.fetch({reset: true, maxSize: this.collection.maxSize});
            this.activeSearch = request;
            try {
                await request;
            } catch {
                // Espo's request handler reports actual failures; a newer search can abort this one.
            } finally {
                if (this.activeSearch === request) {
                    list?.classList.remove('eli-search-loading');
                    list?.removeAttribute('aria-busy');
                }
            }
        }

        afterRender() {
            super.afterRender();
            const input = this.el.querySelector('input.text-filter');
            if (!input) return;
            input.placeholder = this.scope === 'RealEstateProperty' ? 'Search property name or address' : 'Search requirements';
            input.setAttribute('aria-label', input.placeholder);

            const reset = document.createElement('button');
            reset.type = 'button';
            reset.className = 'btn btn-default eli-reset-search';
            reset.textContent = 'Reset';
            reset.addEventListener('click', () => this.resetFilters());
            const group = input.closest('.input-group');
            if (group) group.after(reset);
        }
    };
});
