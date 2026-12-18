define('eli-industrial-crm:views/lease-expiration', [], () => {
    const buckets = {
        within8: 'Expiring within 8 months', within12: '8–12 months', over12: 'Over 12 months',
        expired: 'Expired', missingDate: 'Missing expiry date', missingEmail: 'Missing tenant email',
    };
    const api = 'EliLeaseExpiration';
    const missing = value => value == null || value === '' ? 'Missing' : value;
    const number = new Intl.NumberFormat('en-US');

    function node(tag, text, css) {
        const element = document.createElement(tag);
        if (text != null) element.textContent = text;
        if (css) element.className = css;
        return element;
    }

    function link(text, href) {
        const anchor = node('a', text);
        anchor.href = href;
        return anchor;
    }

    function button(text, action, css = '') {
        const control = node('button', text, 'ei-button ' + css);
        control.type = 'button';
        control.onclick = action;
        return control;
    }

    return class {
        constructor(root, updateCount) {
            this.root = root;
            this.updateCount = updateCount;
            this.bucket = '';
            this.root.classList.add('eli-lease-expiration');
            this.load();
        }

        async load(message) {
            try {
                this.data = await Espo.Ajax.getRequest(api);
                if (this.root.isConnected) {
                    this.draw(message);
                }
            } catch {
                this.root.replaceChildren(node('p', 'Lease expirations could not be loaded. Refresh to retry.'));
            }
        }

        draw(message) {
            const top = node('header');
            top.append(node('h2', 'Lease Expiration'), node('p', 'Leased properties by expiry date'));
            const controls = node('div', null, 'ele-controls');
            this.status = node('p', message);
            this.status.setAttribute('role', 'status');
            this.importPanel = node('section', null, 'ele-import');
            if (this.data.canRun) controls.append(button('Run expiry check now', event => this.run(event.currentTarget, async () => {
                const result = await this.post('run');
                if (!result.configured) {
                    this.status.textContent = 'Configure an active approver with a default team before running the check.';
                    return;
                }
                await this.load(`${result.created} drafts added · ${result.existing} already reviewed or queued · ${result.noRecipient} no recipient in the window. Nothing sent.`);
            }), 'ei-primary'));
            if (this.data.canImport) controls.append(button('Import lease expirations', () => this.showImport()));
            this.bucketBar = node('div', null, 'ele-controls');
            this.bucketBar.setAttribute('aria-label', 'Expiry buckets');
            const search = node('input', null, 'form-control');
            search.type = 'search';
            search.placeholder = 'Search properties, addresses, or tenants';
            search.setAttribute('aria-label', 'Search lease expirations');
            search.value = this.query || '';
            search.oninput = () => {
                this.query = search.value.trim().toLowerCase();
                this.renderRows();
            };
            this.records = node('div', null, 'ele-rows');
            this.root.replaceChildren(top, controls, this.status, this.importPanel, search, this.bucketBar, this.records);
            this.renderRows();
        }

        async run(control, action) {
            control.disabled = true;
            try {
                await action();
            } catch (error) {
                this.status.textContent = error?.getResponseHeader?.('X-Status-Reason') ||
                    'The request could not be completed. Review your selection and try again.';
            } finally {
                control.disabled = false;
            }
        }

        post(action, input = {}) {
            return Espo.Ajax.postRequest(api, {action, ...input});
        }

        renderRows() {
            this.bucketBar.replaceChildren();
            const terms = (this.query || '').split(/\s+/).filter(Boolean);
            const matches = this.data.rows.filter(row => {
                const text = [row.property, row.address, row.tenant, row.contact, row.email].join(' ').toLowerCase();
                return terms.every(term => text.includes(term));
            });
            const options = [['', 'All leased records', matches.length],
                ...Object.entries(buckets).map(([key, name]) => [key, name, matches.filter(row => row.buckets.includes(key)).length])];
            for (const [key, title, count] of options) {
                const control = button(title + ' (' + count + ')', () => {
                    this.bucket = key;
                    this.renderRows();
                });
                control.setAttribute('aria-pressed', String(key === this.bucket));
                this.bucketBar.append(control);
            }
            this.records.replaceChildren();
            const rows = matches.filter(row => !this.bucket || row.buckets.includes(this.bucket));
            this.updateCount(new Set(rows.map(row => row.propertyId)).size);
            if (!rows.length) this.records.append(node('p', 'No leased records in this bucket.'));
            for (const row of rows) {
                const record = node('article', null, 'ele-row');
                const heading = node('h3');
                heading.append(link(row.address || row.property, '#RealEstateProperty/view/' + encodeURIComponent(row.propertyId)));
                record.append(heading);
                const details = node('dl');
                const pairs = [
                    ['Tenant', missing(row.tenant)], ['Contact', missing(row.contact)], ['Tenant email', row.email || 'No tenant email'],
                    ['Expiry date', row.endsOn || 'Missing expiry'], ['Time remaining', missing(row.remaining)],
                    ['Property SF', row.propertySf == null ? 'Missing' : number.format(row.propertySf)],
                    ['Leased SF', row.leasedSf == null ? 'Missing' : number.format(row.leasedSf)],
                ];
                for (const [label, value] of pairs) {
                    const field = node('div');
                    field.append(node('dt', label), node('dd', value, /^(Missing|No tenant email)/.test(value) ? 'ei-missing' : ''));
                    details.append(field);
                }
                record.append(details);
                const actions = node('div', null, 'ele-controls');
                actions.append(row.leaseId ? link('Open Lease', '#EliLease/view/' + encodeURIComponent(row.leaseId)) :
                    link('Open Property to record a lease', '#RealEstateProperty/view/' + encodeURIComponent(row.propertyId)));
                actions.append(row.draftId ? link(row.draftStatus, '#EliWorkspace/draft/id=' + encodeURIComponent(row.draftId)) :
                    node('span', row.draftStatus));
                if (row.acknowledgement) {
                    actions.append(node('span', `Acknowledged by ${row.acknowledgement.who} · ${row.acknowledgement.when} UTC`));
                } else if (row.canAcknowledge) {
                    actions.append(button('Acknowledge', event => this.run(event.currentTarget, async () => {
                        await this.post('acknowledge', {id: row.leaseId});
                        await this.load('Lease alert acknowledged.');
                    })));
                }
                record.append(actions);
                this.records.append(record);
            }
        }

        showImport() {
            const panel = this.importPanel;
            const picker = node('input');
            picker.type = 'file';
            picker.accept = '.csv,.xlsx';
            const fileLabel = node('label', 'Synthetic lease spreadsheet (CSV or XLSX)');
            fileLabel.append(picker);
            const sheet = node('input');
            sheet.type = 'text';
            sheet.maxLength = 80;
            const sheetLabel = node('label', 'XLSX worksheet (optional)');
            sheetLabel.append(sheet);
            const result = node('div');
            const controls = node('div', null, 'ele-controls');
            controls.append(button('Preview spreadsheet', event => this.run(event.currentTarget, async () => {
                const file = picker.files[0];
                if (!file || file.size > 1048576 || !/\.(csv|xlsx)$/i.test(file.name)) {
                    this.status.textContent = 'Choose a CSV or XLSX no larger than 1 MB.';
                    return;
                }
                const data = file.name.toLowerCase().endsWith('.csv') ? {csv: await file.text()} :
                    {workbook: await this.base64(file), sheet: sheet.value.trim()};
                const preview = await this.post('preview', data);
                this.renderPreview(result, preview, data);
                this.status.textContent = 'Preview loaded. No records changed.';
            }), 'ei-primary'), button('Close import', () => panel.replaceChildren()));
            picker.onchange = sheet.oninput = () => result.replaceChildren();
            panel.replaceChildren(node('h3', 'Import lease expirations'),
                node('p', 'Use a manually exported synthetic spreadsheet. Review the mapping and results before confirming.'),
                fileLabel, sheetLabel, controls, result);
            for (const batch of this.data.batches) {
                const item = node('div', null, 'ele-controls');
                item.append(node('span', batch.name + (batch.createdAt ? ' · ' + batch.createdAt : '')),
                    button('Undo batch', event => this.run(event.currentTarget, async () => {
                        if (!window.confirm('Undo this synthetic lease import batch?')) return;
                        const undone = await this.post('undo', {batchId: batch.id, accept: true});
                        await this.load(`Batch undone. ${undone.deleted} batch records removed · ${undone.restored} leases restored.`);
                        this.showImport();
                    })));
                panel.append(item);
            }
        }

        renderPreview(result, preview, data) {
            result.replaceChildren(node('h4', 'Column mapping'));
            const fields = {address: 'Address', tenant: 'Tenant', contact: 'Contact name', email: 'Tenant email', expiry: 'Expiry date', squareFeet: 'Leased SF'};
            for (const [field, label] of Object.entries(fields)) result.append(node('div', `${label} → ${preview.mapping[field] || 'Missing column'}`));
            const countText = counts => `${counts.new} new · ${counts.updated} updated · ${counts.duplicate} duplicate · ${counts.error} error`;
            result.append(node('h4', countText(preview.counts)));
            const report = node('ul');
            for (const row of preview.rows) {
                report.append(node('li', `Row ${row.row} · ${row.outcome} · ${row.values.address || 'Missing address'} · ${row.values.tenant || 'Missing tenant'}` +
                    (row.flags.length ? ' · ' + row.flags.join('; ') : '')));
            }
            result.append(report);
            if (preview.counts.error) {
                const blob = new Blob([preview.rows.filter(row => row.outcome === 'error')
                    .map(row => `Row ${row.row}: ${row.flags.join('; ')}`).join('\n')], {type: 'text/plain'});
                result.append(button('Download error report', () => {
                    const url = URL.createObjectURL(blob);
                    const download = link('Download error report', url);
                    download.download = 'lease-expiration-errors.txt';
                    download.click();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                }));
            }
            if (preview.counts.new || preview.counts.updated) {
                result.append(button('Confirm synthetic import', event => this.run(event.currentTarget, async () => {
                    const applied = await this.post('apply', {...data, token: preview.token, accept: true});
                    await this.load('Batch applied. ' + countText(applied.counts));
                    this.showImport();
                }), 'ei-primary'));
            }
        }

        base64(file) {
            return new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result).split(',')[1]);
                reader.onerror = reject;
                reader.readAsDataURL(file);
            });
        }
    };
});
