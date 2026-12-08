define('eli-industrial-crm:views/industrial-list', ['views/list'], List => {
    return class extends List {
        searchView = 'eli-industrial-crm:views/industrial-search';
    };
});
