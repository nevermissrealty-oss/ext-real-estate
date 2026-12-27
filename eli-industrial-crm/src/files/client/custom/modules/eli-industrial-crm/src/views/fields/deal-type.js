define('eli-industrial-crm:views/fields/deal-type', ['eli-industrial-crm:views/fields/nullable-enum'],
    Enum => class extends Enum {
        setupOptions() {
            super.setupOptions();
            if (!this.model.isNew() && this.model.get(this.name)) {
                this.params.options = this.params.options.filter(Boolean);
            }
        }
    });
