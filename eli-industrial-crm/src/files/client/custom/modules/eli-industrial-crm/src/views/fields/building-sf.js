define('eli-industrial-crm:views/fields/building-sf', ['eli-industrial-crm:views/fields/nullable-int'], Int => class extends Int {
    setup() {
        super.setup();
        if (this.isDetailMode() || this.isEditMode()) {
            this.listenTo(this.model, 'change:officeSf change:warehouseSf change:eliBuildingSf', () => this.showAreaWarning());
        }
    }

    afterRender() {
        super.afterRender();
        this.showAreaWarning();
    }

    showAreaWarning() {
        if (!this.el || (!this.isEditMode() && !this.isDetailMode())) return;
        this.el.querySelector('.eli-area-warning')?.remove();
        if (!['officeSf', 'warehouseSf', 'eliBuildingSf'].every(field => this.getAcl().checkField('RealEstateProperty', field))) return;

        const [office, warehouse, total] = ['officeSf', 'warehouseSf', 'eliBuildingSf'].map(field => this.model.get(field));
        if ([office, warehouse, total].some(value => value == null || value === '' || !Number.isFinite(Number(value)))) return;
        const sum = Number(office) + Number(warehouse);
        if (sum === Number(total)) return;

        const format = new Intl.NumberFormat();
        const warning = document.createElement('p');
        warning.className = 'text-warning eli-area-warning';
        warning.setAttribute('role', 'status');
        warning.textContent = `Office + Warehouse (${format.format(sum)} SF) does not equal Total Building SF (${format.format(total)} SF).`;
        this.el.append(warning);
    }
});
