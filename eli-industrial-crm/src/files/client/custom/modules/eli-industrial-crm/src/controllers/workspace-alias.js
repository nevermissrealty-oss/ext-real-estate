define('eli-industrial-crm:controllers/workspace-alias', ['controller'], Controller => class extends Controller {
    actionIndex() {
        this.getRouter().navigate('#EliWorkspace', {trigger: true, replace: true});
    }
});
