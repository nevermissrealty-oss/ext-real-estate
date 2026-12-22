define('eli-industrial-crm:views/home', ['views/home'], Home => class extends Home {
    afterRender() {
        super.afterRender();
        this.loadIntakeLink(this.el.querySelector('.home-content'));
        this.loadListingRefresh(this.el.querySelector('.home-content'));
    }

    async loadIntakeLink(content) {
        try {
            const {pending} = await Espo.Ajax.getRequest('EliWorkspace/intake-count', {}, {
                error: xhr => { xhr.errorIsHandled = true; },
            });
            if (!content?.isConnected || !Number.isInteger(pending)) return;

            const link = document.createElement('a');
            link.className = 'btn btn-default';
            link.href = '#EliWorkspace/intake';
            link.textContent = `Email intake · ${pending} pending`;
            const actions = document.createElement('div');
            actions.className = 'margin-bottom';
            actions.append(link);
            content.before(actions);
        } catch {
            // The count endpoint denies non-approvers. The dashboard remains usable on failure.
        }
    }

    async loadListingRefresh(content) {
        try {
            const {pending} = await Espo.Ajax.getRequest('EliLoopNet/refresh-list', {}, {
                error: xhr => { xhr.errorIsHandled = true; },
            });
            if (!content?.isConnected || !pending?.length) return;
            const link = document.createElement('a');
            link.className = 'btn btn-default';
            link.href = '#EliConnectors/loopnet/refresh=1';
            link.textContent = `Listing refresh · ${pending.length} pending`;
            const actions = document.createElement('div');
            actions.className = 'margin-bottom';
            actions.append(link);
            content.before(actions);
        } catch {
            // Access follows the listing enrichment gate.
        }
    }
});
