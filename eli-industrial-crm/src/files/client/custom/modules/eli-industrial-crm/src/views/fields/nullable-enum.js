define('eli-industrial-crm:views/fields/nullable-enum', ['views/fields/enum'], Enum => {
    return class extends Enum {
        fetchEmptyValueAsNull = true;
    };
});
