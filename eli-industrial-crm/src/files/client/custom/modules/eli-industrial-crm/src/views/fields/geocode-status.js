define('eli-industrial-crm:views/fields/geocode-status', ['views/fields/varchar', 'eli-industrial-crm:views/inventory-filters'],
    (Field, rules) => class extends Field {
        data() {
            const data = super.data();
            if (!data.value && this.mode === 'detail') {
                data.value = rules.location(this.model.attributes)
                    ? 'Located — existing coordinates, source and date not recorded'
                    : 'Missing — no map location yet';
                data.isNotEmpty = true;
            }
            return data;
        }
    });
