define('eli-industrial-crm:handlers/select-showings', [], () => class {
    async getFilters() {
        return {advanced: {showings: {type: 'or', value: [
            {type: 'isTrue', attribute: 'eliShowing'},
            {type: 'equals', attribute: 'eliMeetingType', value: 'Site Tour'},
        ]}}};
    }
});
