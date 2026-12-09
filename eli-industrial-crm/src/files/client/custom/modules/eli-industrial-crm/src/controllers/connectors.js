define('eli-industrial-crm:controllers/connectors', ['controller'], Controller => {
    return class extends Controller {
        defaultAction = 'settings';

        actionSettings() {
            if (this.getUser().isPortal()) return;
            this.main('eli-industrial-crm:views/connectors', {}, view => view.render());
        }
    };
});
