define('eli-industrial-crm:views/fields/match-count', ['views/fields/int'], Int => {
    const pending = new WeakMap();

    return class extends Int {
        afterRender() {
            super.afterRender();
            if (!['list', 'detail'].includes(this.mode)) return;

            const group = this.model.collection || this.model;
            const company = this.model.entityType === 'Account';
            if (!pending.has(group)) {
                const request = Espo.Ajax.getRequest(company ? 'EliWorkspace/company-counts' : 'EliWorkspace/match-counts', {}, {timeout: 12000});
                pending.set(group, request);
                const clear = () => pending.delete(group);
                request.then(clear, clear);
            }
            const container = this.el;
            pending.get(group).then(counts => {
                container.textContent = company ? counts[this.model.id]?.[this.name] ?? 'Restricted' :
                    counts[this.model.entityType]?.[this.model.id] ?? 0;
            }, () => {
                container.textContent = 'Unavailable';
            });
        }
    };
});
