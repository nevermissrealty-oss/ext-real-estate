define('eli-industrial-crm:views/fields/nullable-float', ['views/fields/float'], Float => {
    return class extends Float {
        data() {
            const data = super.data();
            if (this.isReadMode() && this.model.get(this.name) == null) {
                return {...data, isNotEmpty: true, value: this.name.startsWith('eliCommission') ? 'Not entered' : 'Missing'};
            }
            return data;
        }
    };
});
