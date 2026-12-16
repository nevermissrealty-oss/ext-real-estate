define('eli-industrial-crm:controllers/spreadsheet-import', ['controller'], Controller => class extends Controller {
    defaultAction = 'spreadsheetImport';

    actionSpreadsheetImport() {
        this.main('eli-industrial-crm:views/spreadsheet-import', {}, view => view.render());
    }
});
