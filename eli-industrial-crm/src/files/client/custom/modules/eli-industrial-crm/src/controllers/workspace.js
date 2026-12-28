define('eli-industrial-crm:controllers/workspace', ['controller'], Controller => {
    const matchPanel = {EliReports: 'reports', EliShowings: 'showings', EliAssistActionPage: 'actionConversation'};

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

        actionMatchProperty(options) {
            this.showWorkspace('propertyMatcher', options.id);
        }

        actionShowing(options) {
            this.showWorkspace('showing', options.id, options.start, options.source);
        }

        actionQueue() {
            this.showWorkspace('queue');
        }

        actionIntake() {
            this.showWorkspace('intake');
        }

        actionInquiry() {
            this.showWorkspace('inquiry');
        }

        showWorkspace(panel, recordId, showingStart, showingSource) {
            this.main('eli-industrial-crm:views/workspace', {
                assistant: ['EliAssistant', 'EliAssistActionPage'].includes(this.name),
                actionPage: this.name === 'EliAssistActionPage',
                panel,
                recordId,
                showingStart,
                showingSource,
            }, view => view.render());
        }
    };
});
