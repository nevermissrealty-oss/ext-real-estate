define('eli-industrial-crm:views/contact-detail-side',
    ['views/record/detail-side', 'eli-industrial-crm:views/record-showings'], (Side, showings) => {
    function element(tag, text, css) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (css) node.className = css;
        return node;
    }

    return class extends Side {
        setup() {
            // Respect the Contact relationship layout when moving its panels to the rail.
            const type = this.options.type || this.mode;
            this.wait(new Promise(resolve => {
                this.getHelper().layoutManager.get('Contact', 'bottomPanels' + Espo.Utils.upperCaseFirst(type), resolve);
            }).then(layout => {
                this.relationshipLayout = layout || {};
                super.setup();
            }));
        }

        setupPanels() {
            super.setupPanels();
            const definitions = this.getMetadata().get('clientDefs.Contact.relationshipPanels') || {};
            for (const [name, label, index] of [
                ['opportunities', 'Opportunities', -4],
                ['requestsPrimary', 'Requirements', -3],
                ['eliQuickActivities', 'Quick-log activity', 20],
                ['targetLists', 'Target Lists', 21],
            ]) {
                const placement = this.relationshipLayout[name];
                const scope = this.model.defs.links[name]?.entity;
                if (!placement || placement.disabled || !scope || this.getMetadata().get(['scopes', scope, 'disabled']) ||
                    !this.getAcl().checkScope(scope, 'read') || !this.getAcl().checkField('Contact', name, 'read')) continue;
                const panel = {view: 'views/record/panels/relationship', ...definitions[name],
                    ...(typeof placement === 'object' ? placement : {}), name, index, label};
                delete panel.tabBreak;
                delete panel.tabLabel;
                if (name === 'opportunities' || name === 'requestsPrimary') {
                    panel.layout = [
                        {name: 'name', link: true, width: 70},
                        {name: name === 'opportunities' ? 'eliStage' : 'eliTransaction', width: 30},
                    ];
                }
                this.panelList.push(panel);
            }
            this.listenTo(this.model, 'change:phoneNumber change:phoneNumberData change:emailAddress change:accountId',
                () => this.renderCompleteness());
        }

        afterRender() {
            super.afterRender();
            const record = this.recordViewObject;
            if (!record || record.mode !== record.MODE_DETAIL || record.model.isNew()) return;
            showings(record, this.el);
            this.renderCompleteness();
        }

        renderCompleteness() {
            if (!this.el?.isConnected) return;
            this.el.querySelector('.eli-contact-completeness')?.remove();
            if (this.recordViewObject?.mode !== this.recordViewObject?.MODE_DETAIL) return;
            const fields = [
                ['phoneNumber', 'Phone', this.model.get('phoneNumber') ||
                    this.model.get('phoneNumberData')?.some(row => row.phoneNumber?.trim())],
                ['emailAddress', 'Email', this.model.get('emailAddress')],
                ['account', 'Company', this.model.get('accountId')],
            ].filter(([field]) => this.getAcl().checkField('Contact', field, 'read'));
            if (!fields.length) return;
            const panel = element('section', null, 'panel panel-default headered eli-contact-completeness');
            const heading = element('div', null, 'panel-heading');
            heading.append(element('h4', 'Contact Completeness', 'panel-title'));
            const body = element('div', null, 'panel-body');
            const count = fields.filter(([, , value]) => value).length;
            body.append(element('p', `${count} of ${fields.length} contact fields filled`));
            const list = element('ul', null, 'list-unstyled');
            for (const [field, label, value] of fields) {
                const missing = field === 'phoneNumber' && !value;
                const row = element('li', value ? `${label}: Entered` : `${label}: Not entered`, missing ? 'text-warning' : '');
                if (missing) {
                    const icon = element('span', null, 'fas fa-exclamation-triangle');
                    icon.setAttribute('aria-hidden', 'true');
                    row.prepend(icon, ' ');
                }
                list.append(row);
            }
            body.append(list);
            panel.append(heading, body);
            this.el.prepend(panel);
        }
    };
});
