define('eli-industrial-crm:controllers/account-requests', ['controller'], Controller => class extends Controller {
    defaultAction = 'review';

    actionReview() {
        if (!this.getUser().isAdmin()) {
            Espo.Ui.error('Administrator access required.');
            return;
        }
        this.main('eli-industrial-crm:views/account-requests', {}, view => view.render());
    }
});
