define('eli-industrial-crm:views/fields/nullable-int', ['views/fields/int'], Int => {
    return class extends Int {
        data() {
            const data = super.data();
            if (this.isReadMode() && this.model.get(this.name) == null) {
                return {...data, isNotEmpty: true, value: 'Missing'};
            }
            return data;
        }
    };
});
