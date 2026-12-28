define('eli-industrial-crm:views/fields/requirement-contact', ['views/fields/link'], Link => class extends Link {
    getCreateAttributesProvider() {
        const defaults = super.getCreateAttributesProvider();
        return async () => {
            const attributes = await defaults();
            const id = this.model.get('eliCompanyId');
            const acl = this.getAcl();
            if (!id || !acl.checkField('RealEstateRequest', 'eliCompany', 'read') ||
                !acl.checkScope('Account', 'read') || !acl.checkField('Contact', 'account', 'edit')) return attributes;
            try {
                const company = await Espo.Ajax.getRequest(`Account/${encodeURIComponent(id)}`, {},
                    {error: xhr => { xhr.errorIsHandled = true; }});
                return {...attributes, accountId: company.id, accountName: company.name};
            } catch {
                return attributes;
            }
        };
    }

    afterRender() {
        super.afterRender();
        if (!this.isEditMode()) return;

        const help = document.createElement('p');
        help.className = 'text-muted small';
        help.textContent = 'Contact search includes all Contacts you can access.';
        this.el.append(help);
    }
});
