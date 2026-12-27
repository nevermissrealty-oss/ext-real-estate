define('eli-industrial-crm:views/company-detail',
    ['views/record/detail', 'eli-industrial-crm:views/connected-properties'],
    (Detail, properties) => class extends Detail {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate:properties', () => properties(this));
        }

        afterRender() {
            super.afterRender();
            properties(this);
        }
    });
