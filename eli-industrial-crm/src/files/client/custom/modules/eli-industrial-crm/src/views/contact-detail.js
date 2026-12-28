define('eli-industrial-crm:views/contact-detail',
    ['crm:views/contact/record/detail', 'eli-industrial-crm:views/connected-properties'],
    (Detail, properties) => class extends Detail {
        sideView = 'eli-industrial-crm:views/contact-detail-side';
        bottomView = 'eli-industrial-crm:views/contact-detail-bottom';

        setup() {
            super.setup();
            this.listenTo(this.model, 'after:relate:properties', () => this.renderProperties());
        }

        afterRender() {
            super.afterRender();
            if (this.mode !== this.MODE_DETAIL) return;
            this.el.classList.add('eli-contact-detail');
            this.renderProperties();
            const heading = this.el.querySelector('.record-grid > .left > .middle > .panel .panel-title');
            if (heading) heading.textContent = 'Contact Details';
        }

        renderProperties() {
            const middle = this.el.querySelector('.record-grid > .left > .middle');
            if (middle) properties(this, middle);
        }
    });
