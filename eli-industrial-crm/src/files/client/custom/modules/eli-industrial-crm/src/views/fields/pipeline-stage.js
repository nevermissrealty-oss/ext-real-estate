define('eli-industrial-crm:views/fields/pipeline-stage', ['views/fields/enum'], Enum => class extends Enum {
    setup() {
        super.setup();
        if (!this.isEditMode()) return;

        let transitions = this.getMetadata().get(`clientDefs.${this.model.entityType}.eliStageTransitions`);
        if (this.model.entityType === 'Opportunity') {
            transitions = transitions?.[this.model.get('eliPipeline')] || {};
        }
        if (this.model.isNew() && this.model.entityType === 'Opportunity') {
            const pipelines = this.getMetadata().get('clientDefs.Opportunity.eliPipelines');
            const setStages = () => {
                const pipeline = this.model.get('eliPipeline');
                const stages = pipelines[pipeline] || [];
                const current = this.model.get(this.name);
                if (stages.length && !stages.includes(current)) {
                    this.model.set(this.name, pipeline === 'Tenant & Buyer Representation' ? 'New leads' : stages[0]);
                }
                this.setOptionList(stages);
            };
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
