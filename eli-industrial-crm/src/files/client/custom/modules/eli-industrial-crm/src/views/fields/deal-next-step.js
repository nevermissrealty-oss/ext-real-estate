define('eli-industrial-crm:views/fields/deal-next-step', ['views/fields/varchar'], Varchar => {
    return class extends Varchar {
        data() {
            const data = super.data();
            if (!this.isReadMode()) return data;
            const close = this.model.get('closeDate');
            const open = !this.getMetadata().get('clientDefs.Opportunity.eliTerminalStages').includes(this.model.get('eliStage'));
            const overdue = open && close && close < this.getDateTime().getToday();
            const next = this.model.get(this.name) || 'Not entered';
            return {...data, isNotEmpty: true, value: overdue ? `Past close date · ${next}` : next,
                textClass: overdue ? 'eli-stale-deal' : data.textClass};
        }
    };
});
