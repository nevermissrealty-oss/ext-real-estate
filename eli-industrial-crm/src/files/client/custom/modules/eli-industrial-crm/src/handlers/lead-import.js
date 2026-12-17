define('eli-industrial-crm:handlers/lead-import', [], () => class {
    process(view) {
        view.on('after:render', async () => {
            if (!view.getAcl().checkScope('Lead', 'create')) return;
            try {
                await Espo.Ajax.getRequest('EliSpreadsheetImport', {}, {error: xhr => { xhr.errorIsHandled = true; }});
                if (!view.el?.isConnected || view.el.querySelector('.eli-lead-import')) return;
                const anchor = view.el.querySelector('.page-header .button-container') ||
                    view.el.querySelector('.header-buttons-container') || view.el.querySelector('.search-container');
                if (!anchor) return;
                const link = document.createElement('a');
                link.className = 'btn btn-default eli-lead-import';
                link.href = '#EliSpreadsheetImport';
                link.textContent = 'Import';
                anchor.append(link);
            } catch (error) {
                if (error) error.errorIsHandled = true;
            }
        });
    }
});
