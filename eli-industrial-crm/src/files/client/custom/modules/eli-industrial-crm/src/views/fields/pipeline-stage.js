define('eli-industrial-crm:views/fields/pipeline-stage', ['views/fields/enum'], Enum => class extends Enum {
    setup() {
        super.setup();
        if (!this.isEditMode()) return;

        const transitions = this.getMetadata().get(`clientDefs.${this.model.entityType}.eliStageTransitions`);
        if (this.model.isNew() && this.model.entityType === 'Opportunity') {
            const pipelines = this.getMetadata().get('clientDefs.Opportunity.eliPipelines');
            const setStages = () => this.setOptionList(pipelines[this.model.get('eliPipeline')] || []);
            setStages();
            this.listenTo(this.model, 'change:eliPipeline', setStages);
            return;
        }
        const stage = this.model.isNew() ?
            this.getMetadata().get(`entityDefs.${this.model.entityType}.fields.${this.name}.default`) :
            this.model.get(this.name) || '';
        if (this.model.isNew()) this.model.set(this.name, stage, {silent: true});
        this.setOptionList([stage, ...(this.model.isNew() ? [] : transitions[stage] || [])]);
    }
});
