define('eli-industrial-crm:views/fields/geocode-source', ['views/fields/varchar'], Field => class extends Field {
    data() {
        const data = super.data();
        if (this.isReadMode() && /^US Census/.test(data.value || '')) data.value = 'Exact address match';
        return data;
    }
});
