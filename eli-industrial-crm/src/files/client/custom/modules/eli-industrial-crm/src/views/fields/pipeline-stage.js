define('eli-industrial-crm:views/fields/pipeline-stage', ['views/fields/enum'], Enum => class extends Enum {
    setup() {
        super.setup();
        if (!this.isEditMode()) return;

        const pipelines = this.getMetadata().get('clientDefs.Opportunity.eliPipelines');
        const update = clear => {
            const stages = pipelines[this.model.get('eliPipeline')] || [];
            if (clear || !stages.includes(this.model.get(this.name))) this.model.set(this.name, '', {silent: true});
            this.setOptionList(['', ...stages]);
        };
        update(false);
        this.listenTo(this.model, 'change:eliPipeline', () => update(true));
    }

    fetch() {
        const result = super.fetch();
        return {...result, eliStagePipeline: this.model.get('eliPipeline')};
    }
});
