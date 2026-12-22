define('eli-industrial-crm:views/fields/requirement-contact', ['views/fields/link'], Link => class extends Link {
    afterRender() {
        super.afterRender();
        if (!this.isEditMode()) return;

        const help = document.createElement('p');
        help.className = 'text-muted small';
        help.textContent = 'Contact search includes all Contacts you can access.';
        this.el.append(help);
    }
});
