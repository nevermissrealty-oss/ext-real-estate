define('eli-industrial-crm:controllers/connectors', ['controller'], Controller => {
    return class extends Controller {
        defaultAction = 'settings';

        actionSettings() {
            if (this.getUser().isPortal()) return;
            this.main('eli-industrial-crm:views/connectors', {}, view => view.render());
        }

        actionIntake() {
            this.main('eli-industrial-crm:views/intake-settings', {}, view => view.render());
        }

        actionAutomations(options) {
            this.main('eli-industrial-crm:views/automations', {audit: options?.audit === '1'}, view => view.render());
        }

        actionEmail(options) {
            this.main('eli-industrial-crm:views/record-email', {scope: options?.scope, id: options?.id}, view => view.render());
        }

        actionLoopnet(options) {
            this.main('eli-industrial-crm:views/loopnet', {propertyId: options?.id, openRefresh: options?.refresh === '1'}, view => view.render());
        }
    };
});
