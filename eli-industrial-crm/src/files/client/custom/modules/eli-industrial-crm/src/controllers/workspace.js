define('eli-industrial-crm:controllers/workspace', ['controller'], Controller => {
    const matchPanel = {EliReports: 'reports', EliShowings: 'showings'};

    return class extends Controller {
        defaultAction = 'workspace';

        actionWorkspace() {
            this.showWorkspace(matchPanel[this.name]);
        }

        actionDraft(options) {
            this.showWorkspace('queue', options.id);
        }

        actionShortlist(options) {
            this.showWorkspace('savedShortlist', options.id);
        }

        actionMatch(options) {
            this.showWorkspace('matcher', options.id);
        }

        actionShowing(options) {
            this.showWorkspace('showing', options.id, options.start);
        }

        actionQueue() {
            this.showWorkspace('queue');
        }

        actionInquiry() {
            this.showWorkspace('inquiry');
        }

        showWorkspace(panel, recordId, showingStart) {
            this.main('eli-industrial-crm:views/workspace', {
                assistant: this.name === 'EliAssistant',
                panel,
                recordId,
                showingStart,
            }, view => view.render());
        }
    };
});
