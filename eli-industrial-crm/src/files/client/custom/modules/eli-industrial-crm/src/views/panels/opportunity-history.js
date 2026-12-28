define('eli-industrial-crm:views/panels/opportunity-history',
    ['eli-industrial-crm:views/panels/quick-log-history'], History => class extends History {
    afterRender() {
        super.afterRender();
        if (!this.getAcl().checkField('Opportunity', 'eliStage')) return;
        const detail = document.createElement('section');
        const title = document.createElement('h4');
        title.textContent = 'Stage moves';
        const rows = document.createElement('ul');
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'btn btn-default';
        more.textContent = 'Load older stage history';
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        detail.append(title, status, rows, more);
        this.el.prepend(detail);
        let offset = 0;
        const label = value => this.getLanguage().translateOption(value, 'eliStage', 'Opportunity');
        const stages = this.getMetadata().get('entityDefs.Opportunity.fields.eliStage.options') || [];
        const load = async () => {
            more.hidden = true;
            status.textContent = 'Loading stage history…';
            try {
                const {list} = await Espo.Ajax.getRequest(`Opportunity/${encodeURIComponent(this.model.id)}/stream`,
                    {offset, maxSize: 50}, {error: xhr => { xhr.errorIsHandled = true; }});
                if (!detail.isConnected) return;
                offset += list.length;
                for (const note of list) {
                    if (note.type !== 'Update') continue;
                    const data = note.data || {};
                    const normalize = value => ({'Closed Won': 'Closed/Won', 'Closed Lost': 'Lost'}[value] || value);
                    const before = normalize(data.attributes?.was?.eliStage ?? data.attributes?.was?.stage);
                    const after = normalize(data.attributes?.became?.eliStage ?? data.attributes?.became?.stage ??
                        (data.statusField === 'eliStage' ? data.statusValue : null) ?? data.value);
                    if (!stages.includes(after) || after === before) continue;
                    const item = document.createElement('li');
                    const date = this.getDateTime().toDisplay(note.createdAt);
                    item.textContent = `${date}: ${before ? label(before) + ' → ' : 'Moved to '}${label(after)}`;
                    rows.append(item);
                }
                status.textContent = rows.childElementCount ? '' : 'No stage moves on this page.';
                more.hidden = list.length < 50;
            } catch {
                status.textContent = 'Stage history could not be loaded.';
                more.hidden = false;
            }
        };
        more.onclick = load;
        load();
    }
});
