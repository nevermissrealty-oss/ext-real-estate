define('eli-industrial-crm:controllers/spreadsheet-import', ['controller'], Controller => class extends Controller {
    defaultAction = 'spreadsheetImport';

    actionSpreadsheetImport(options = {}) {
        this.main('eli-industrial-crm:views/spreadsheet-import', {kind: options.kind}, view => view.render());
    }
});
