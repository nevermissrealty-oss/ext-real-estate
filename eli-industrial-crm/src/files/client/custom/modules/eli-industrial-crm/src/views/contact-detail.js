define('eli-industrial-crm:views/contact-detail',
    ['crm:views/contact/record/detail', 'eli-industrial-crm:views/record-showings', 'eli-industrial-crm:views/connected-properties', 'eli-industrial-crm:views/record-email-link'],
    (Detail, showings, properties, emailLink) => class extends Detail {
        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate:properties', () => properties(this));
        }

        afterRender() {
            super.afterRender();
            properties(this);
            showings(this);
            emailLink(this);
        }
    });
