define('eli-industrial-crm:views/global-search', ['views/global-search/global-search'], Search => class extends Search {
    afterRender() {
        super.afterRender();
        const key = 'eli-global-search:' + this.getUser().id;
        const input = this.inputElement;
        try {
            input.value = sessionStorage.getItem(key) || '';
        } catch {
            return;
        }
        input.addEventListener('input', () => {
            try {
                if (input.value) sessionStorage.setItem(key, input.value);
                else sessionStorage.removeItem(key);
            } catch {
                // The input still works without browser storage.
            }
        });
    }
});
