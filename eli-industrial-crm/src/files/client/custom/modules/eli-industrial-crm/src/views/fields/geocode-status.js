define('eli-industrial-crm:views/fields/geocode-status', ['views/fields/varchar', 'eli-industrial-crm:views/inventory-filters'],
    (Field, rules) => class extends Field {
        data() {
            const data = super.data();
            if (/lookup unavailable/i.test(data.value || '')) data.value = 'Address lookup is temporarily unavailable. Try again.';
            if (/no exact .*address match/i.test(data.value || '')) data.value = 'No exact address match.';
            if (!data.value && this.mode === 'detail') {
                data.value = rules.location(this.model.attributes)
                    ? 'Located — existing coordinates, source and date not recorded'
                    : 'Missing — no map location yet';
                data.isNotEmpty = true;
            }
            return data;
        }
    });
