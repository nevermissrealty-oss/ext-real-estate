define('eli-industrial-crm:controllers/opening', ['controllers/home'], Home => class extends Home {
    actionIndex() {
        if (this.name !== 'EliQuickLog' || !this.getAcl().checkScope('EliQuickActivity', 'create')) {
            super.actionIndex();
            return;
        }
        this.main('eli-industrial-crm:views/quick-log', {}, view => view.render());
    }

    actionDashboard() {
        super.actionIndex();
    }
});
