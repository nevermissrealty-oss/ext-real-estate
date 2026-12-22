define('eli-industrial-crm:controllers/opening', ['controllers/home'], Home => class extends Home {
    actionIndex() {
        if (this.name === 'Home') {
            this.main('eli-industrial-crm:views/home', null);
            return;
        }
        if (this.name !== 'EliQuickLog') {
            super.actionIndex();
            return;
        }
        if (!this.getAcl().checkScope('EliQuickActivity', 'create')) {
            this.baseController.error403();
            return;
        }
        this.main('eli-industrial-crm:views/quick-log', {}, view => view.render());
    }

    actionDashboard() {
        if (this.name === 'Home') this.actionIndex();
        else super.actionIndex();
    }
});
