define('eli-industrial-crm:views/contact-detail', ['crm:views/contact/record/detail', 'eli-industrial-crm:views/record-showings'],
    (Detail, showings) => class extends Detail {
        afterRender() {
            super.afterRender();
            showings(this);
        }
    });
