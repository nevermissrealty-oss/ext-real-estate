define('eli-industrial-crm:views/contact-detail', ['crm:views/contact/record/detail', 'eli-industrial-crm:views/record-showings'],
    (Detail, showings) => class extends Detail {
        afterRender() {
            super.afterRender();
            showings(this);
            const grid = this.el.querySelector('.record-grid');
            if (!grid || this.el.querySelector('[data-name=eliContactProperties]') ||
                !this.getAcl().checkScope('RealEstateProperty', 'read')) return;
            const panel = document.createElement('section');
            panel.className = 'panel panel-default headered';
            panel.dataset.name = 'eliContactProperties';
            const heading = document.createElement('div');
            heading.className = 'panel-heading';
            const title = document.createElement('h4');
            title.className = 'panel-title';
            title.textContent = 'Properties';
            const body = document.createElement('div');
            body.className = 'panel-body';
            body.textContent = 'Loading properties…';
            heading.append(title);
            panel.append(heading, body);
            grid.after(panel);
            Espo.Ajax.getRequest('EliWorkspace/contact-properties', {id: this.model.id}, {
                error: xhr => { xhr.errorIsHandled = true; },
            }).then(rows => {
                if (!panel.isConnected) return;
                if (!rows.length) {
                    body.textContent = 'No related properties.';
                    return;
                }
                const list = document.createElement('ul');
                for (const row of rows) {
                    const item = document.createElement('li');
                    const link = document.createElement('a');
                    link.href = '#RealEstateProperty/view/' + encodeURIComponent(row.id);
                    link.textContent = row.name;
                    item.append(link, ' · ' + row.links.join(', '));
                    list.append(item);
                }
                body.replaceChildren(list);
            }).catch(() => { if (panel.isConnected) body.textContent = 'Properties could not be loaded.'; });
        }
    });
