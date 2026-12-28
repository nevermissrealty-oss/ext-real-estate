define('eli-industrial-crm:views/fields/deal-type', ['eli-industrial-crm:views/fields/nullable-enum'],
    Enum => class extends Enum {
        setup() {
            super.setup();
            if (!this.model.isNew() && !this.model.get(this.name)) return;
            this.setRequired();
            if (!this.model.isNew()) this.params.options = this.params.options.filter(Boolean);
        }
    });
