<main class="eli-spreadsheet-import">
    <h1>Import spreadsheet</h1>
    <p class="import-status" role="status" aria-live="polite"></p>
    <section class="import-upload panel panel-default" hidden>
        <div class="panel-body">
            <h2>Choose a file</h2>
            <p>Use one record type per file. Put column headings in the first row. The limit is 500 rows and 1 MB.</p>
            <label>Record type
                <select class="form-control import-kind">
                    <option value="contacts">Contacts</option><option value="companies">Companies</option><option value="leads">Leads</option>
                    <option value="properties">Properties</option><option value="requirements">Requirements</option>
                    <option value="listings">Listings</option><option value="opportunities">Opportunities</option>
                    <option value="tasks">Tasks</option><option value="notes">Notes</option>
                </select>
            </label>
            <label>Excel or CSV file <input class="form-control import-file" type="file" accept=".csv,.xlsx"></label>
            <label class="import-sheet-label" hidden>Worksheet name (optional)
                <input class="form-control import-sheet" placeholder="Leave blank to use the first sheet" maxlength="120">
            </label>
            <div><button type="button" class="btn btn-primary btn-lg import-preview">Preview spreadsheet</button></div>
        </div>
    </section>
    <section class="import-review"></section>
    <section class="import-result" aria-live="polite"></section>
    <section class="import-history"></section>
</main>
