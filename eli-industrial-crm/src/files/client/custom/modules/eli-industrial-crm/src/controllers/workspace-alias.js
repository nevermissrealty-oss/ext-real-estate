define('eli-industrial-crm:controllers/workspace-alias', ['controller'], Controller => class extends Controller {
    actionIndex() {
        this.getRouter().navigate(this.name === 'Company' ? '#Account' : '#EliWorkspace', {trigger: true, replace: true});
    }
});
