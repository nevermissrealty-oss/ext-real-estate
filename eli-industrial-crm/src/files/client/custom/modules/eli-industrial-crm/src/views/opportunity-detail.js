define('eli-industrial-crm:views/opportunity-detail',
    ['views/record/detail', 'eli-industrial-crm:views/connected-properties', 'eli-industrial-crm:views/record-email-link'], (Detail, properties, emailLink) => class extends Detail {
    afterRender() {
        super.afterRender();
        this.renderStages();
        properties(this);
        emailLink(this);
    }

    renderStages() {
        if (!this.el || this.mode !== this.MODE_DETAIL) return;
        this.el.querySelector('.eli-opportunity-stage-container')?.remove();
        const pipeline = this.model.get('eliPipeline');
        const stages = this.getMetadata().get('clientDefs.Opportunity.eliPipelines')?.[pipeline] || [];
        const current = this.model.get('eliStage');
        const transitions = this.getMetadata().get('clientDefs.Opportunity.eliStageTransitions')?.[pipeline] || {};
        const canEdit = this.getAcl().checkModel(this.model, 'edit') && this.getAcl().checkField('Opportunity', 'eliStage', 'edit');
        const canMove = stage => canEdit && stages.includes(current) && !!transitions[current]?.includes(stage);
        const container = document.createElement('section');
        container.className = 'eli-opportunity-stage-container';
        const status = document.createElement('p');
        status.className = 'eli-opportunity-stage-status';
        status.setAttribute('role', 'status');
        const group = document.createElement('div');
        group.className = 'eli-opportunity-stages';
        group.setAttribute('aria-label', 'Opportunity stage');
        const requirementId = this.getAcl().checkField('Opportunity', 'request', 'read') &&
            this.getAcl().checkScope('RealEstateRequest', 'read') ? this.model.get('requestId') : null;
        const showMatches = current === 'Property matching' && requirementId &&
            this.getAcl().checkScope('RealEstateProperty', 'read');
        if (!stages.includes(current)) status.textContent = 'This opportunity is pending a reviewed stage mapping.';
        for (const stage of stages) {
            const control = document.createElement('button');
            control.type = 'button';
            control.className = 'btn ' + (stage === this.model.get('eliStage') ? 'btn-primary' : 'btn-default');
            control.dataset.stage = stage;
            control.textContent = this.getLanguage().translateOption(stage, 'eliStage', 'Opportunity');
            control.setAttribute('aria-pressed', String(stage === this.model.get('eliStage')));
            if (stage === current && showMatches) {
                control.onclick = () => this.el.querySelector('.eli-opportunity-matches').scrollIntoView({block: 'nearest'});
                group.append(control);
                continue;
            }
            control.disabled = !canMove(stage);
            control.onclick = async () => {
                for (const button of group.querySelectorAll('button')) {
                    button.disabled = true;
                    const active = button.dataset.stage === stage;
                    button.className = 'btn ' + (active ? 'btn-primary' : 'btn-default');
                    button.setAttribute('aria-pressed', String(active));
                }
                status.textContent = 'Saving stage…';
                try {
                    await this.model.save({eliStage: stage}, {patch: true, wait: true});
                    this.model.set('eliStage', stage);
                    this.renderStages();
                    const message = this.el.querySelector('.eli-opportunity-stage-status');
                    if (message) message.textContent = 'Stage saved: ' + control.textContent + '.';
                } catch {
                    this.renderStages();
                    const fail = this.el.querySelector('.eli-opportunity-stage-status');
                    if (fail) fail.textContent = 'Stage could not be saved. Refresh the record and try again.';
                    for (const button of group.querySelectorAll('button')) button.disabled = !canMove(button.dataset.stage);
                }
            };
            group.append(control);
        }
        container.append(status, group);
        if (this.getAcl().checkScope('Meeting', 'create')) {
            const showing = document.createElement('a');
            showing.className = 'btn btn-default';
            showing.href = '#EliWorkspace/showing/id=' + encodeURIComponent(this.model.id) + '&source=Opportunity';
            showing.textContent = 'Record showing';
            container.append(showing);
        }
        if (requirementId) {
            const run = document.createElement('a');
            run.className = 'btn btn-default';
            run.href = '#EliWorkspace/match/id=' + encodeURIComponent(requirementId);
            run.textContent = 'Run matcher';
            container.append(run);
        }
        if (showMatches) this.renderMatches(container, requirementId);
        const grid = this.el.querySelector('.record-grid');
        if (grid) grid.before(container);
    }

    renderMatches(container, requirementId) {
        const panel = document.createElement('section');
        panel.className = 'panel panel-default eli-opportunity-matches';
        const body = document.createElement('div');
        body.className = 'panel-body';
        const title = document.createElement('h4');
        title.textContent = 'Matched properties';
        const output = document.createElement('div');
        output.setAttribute('role', 'status');
        output.textContent = 'Loading matcher results…';
        body.append(title, output);
        panel.append(body);
        container.append(panel);
        Espo.Ajax.getRequest('EliWorkspace/matches', {id: requirementId}, {
            timeout: 12000, error: xhr => { xhr.errorIsHandled = true; },
        }).then(({matches, missingCriteria}) => {
            if (!panel.isConnected) return;
            if (!matches.length) {
                output.textContent = missingCriteria.join(' ') || 'No properties currently meet the requirement.';
                return;
            }
            const list = document.createElement('ol');
            for (const row of matches.slice(0, 3)) {
                const result = document.createElement('li');
                const link = document.createElement('a');
                link.textContent = row.name;
                link.href = '#RealEstateProperty/view/' + encodeURIComponent(row.id);
                result.append(link, ' — ' + row.passed.join(' · '));
                list.append(result);
            }
            output.replaceChildren(`Showing ${list.childElementCount} of ${matches.length} eligible properties.`, list);
        }).catch(() => { if (panel.isConnected) output.textContent = 'Matches could not be loaded. Try Run matcher.'; });
    }
});
