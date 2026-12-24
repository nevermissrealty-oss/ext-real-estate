define('eli-industrial-crm:views/fields/requirement-contact', ['views/fields/link'], Link => class extends Link {
    getCreateAttributes() {
        const attributes = super.getCreateAttributes();
        if (!this.model.get('eliCompanyId') || !this.getAcl().checkField('Contact', 'account', 'edit')) return attributes;
        return {...attributes, accountId: this.model.get('eliCompanyId'), accountName: this.model.get('eliCompanyName')};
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
