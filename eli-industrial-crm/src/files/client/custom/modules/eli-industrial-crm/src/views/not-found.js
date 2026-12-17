define('eli-industrial-crm:views/not-found', ['views/base'], BaseView => class extends BaseView {
    template = 'eli-industrial-crm:errors/not-found';

    afterRender() {
        this.el.querySelector('[data-action=back]').onclick = () => {
            if (window.history.length > 1) window.history.back();
            else window.location.hash = '#Home';
        };
    }
});
