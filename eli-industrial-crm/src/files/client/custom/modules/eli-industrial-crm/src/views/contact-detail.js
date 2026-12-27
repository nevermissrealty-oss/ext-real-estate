define('eli-industrial-crm:views/contact-detail',
    ['crm:views/contact/record/detail', 'eli-industrial-crm:views/record-showings', 'eli-industrial-crm:views/connected-properties'],
    (Detail, showings, properties) => class extends Detail {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate:properties', () => properties(this));
        }

        afterRender() {
            super.afterRender();
            properties(this);
            showings(this);
        }
    });
