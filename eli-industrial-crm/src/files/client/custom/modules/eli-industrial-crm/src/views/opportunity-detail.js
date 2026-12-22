define('eli-industrial-crm:views/opportunity-detail', ['views/record/detail'], Detail => class extends Detail {
    setup() {
        super.setup();
        if (this.getAcl().checkScope('Meeting', 'create')) this.addButton({name: 'recordShowing', text: 'Record showing'});
    }

    actionRecordShowing() {
        this.getRouter().navigate('#EliWorkspace/showing/id=' + encodeURIComponent(this.model.id) + '&source=Opportunity', {trigger: true});
    }

    afterRender() {
        super.afterRender();
        this.renderStages();
    }

    renderStages() {
        if (!this.el || this.mode !== this.MODE_DETAIL) return;
        this.el.querySelector('.eli-opportunity-stage-container')?.remove();
        const pipeline = this.model.get('eliPipeline');
        const stages = this.getMetadata().get('clientDefs.Opportunity.eliPipelines')?.[pipeline] || [];
        const current = this.model.get('eliStage');
        const transitions = this.getMetadata().get('clientDefs.Opportunity.eliStageTransitions');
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
        if (!stages.includes(current)) status.textContent = 'This opportunity is pending a reviewed stage mapping.';
        for (const stage of stages) {
            const control = document.createElement('button');
            control.type = 'button';
            control.className = 'btn ' + (stage === this.model.get('eliStage') ? 'btn-primary' : 'btn-default');
            control.textContent = stage;
            control.setAttribute('aria-pressed', String(stage === this.model.get('eliStage')));
            control.disabled = !canMove(stage);
            control.onclick = async () => {
                for (const button of group.querySelectorAll('button')) button.disabled = true;
                status.textContent = 'Saving stage…';
                try {
                    await this.model.save({eliStage: stage}, {patch: true, wait: true});
                    this.renderStages();
                    const message = this.el.querySelector('.eli-opportunity-stage-status');
                    if (message) message.textContent = 'Stage saved: ' + stage + '.';
                } catch {
                    status.textContent = 'Stage could not be saved. Refresh the record and try again.';
                    for (const button of group.querySelectorAll('button')) button.disabled = !canMove(button.textContent);
                }
            };
            group.append(control);
        }
        container.append(status, group);
        const grid = this.el.querySelector('.record-grid');
        if (grid) grid.before(container);
    }
});
