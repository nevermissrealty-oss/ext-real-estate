define('eli-industrial-crm:views/record-link-actions',
    ['helpers/record-modal', 'helpers/record/create-related', 'helpers/record/select-related'],
    (RecordModal, CreateRelated, SelectRelated) => (view, container, link, target, multiple = false, options = {}) => {
        const model = view.model;
        const acl = view.getAcl();
        if (container.querySelector(':scope > .eli-record-link-actions') ||
            !acl.checkModel(model, 'edit') || !acl.checkField(model.entityType, link, 'edit') ||
            !acl.checkScope(target, 'read') || !acl.checkField(target, 'name')) return;
        const controls = document.createElement('div');
        controls.className = 'btn-group eli-record-link-actions';
        controls.setAttribute('role', 'group');
        controls.setAttribute('aria-label', 'Link ' + view.translate(target, 'scopeNames'));
        const add = (label, action, primary = false) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.className = 'btn btn-sm btn-' + (primary ? 'primary' : 'default');
            button.onclick = async () => {
                button.disabled = true;
                try { await action(); }
                finally { button.disabled = false; }
            };
            controls.append(button);
        };
        const choose = async create => {
            if (create && options.createUrl) {
                view.getRouter().navigate(options.createUrl, {trigger: true});
                return;
            }
            if (multiple) {
                const helper = create ? new CreateRelated(view) : new SelectRelated(view);
                await helper.process(model, link);
                return;
            }
            const previous = model.get(link + 'Id');
            const previousType = link === 'parent' ? model.get('parentType') : null;
            if (previous && !window.confirm('Replace the current link?')) return;
            const save = async record => {
                if (model.get(link + 'Id') !== previous || previous === record.id ||
                    (link === 'parent' && model.get('parentType') !== previousType)) return;
                await model.save({[link + 'Id']: record.id, [link + 'Name']: record.get('name'),
                    ...(link === 'parent' ? {parentType: target} : {})}, {patch: true, wait: true});
                model.trigger('after:relate', link);
                if (view.el?.isConnected) await view.reRender();
            };
            if (create) {
                const attributes = target === 'Contact' && model.entityType === 'RealEstateRequest' &&
                    acl.checkField('Contact', 'account', 'edit') ?
                    {accountId: model.get('eliCompanyId'), accountName: model.get('eliCompanyName')} : {};
                await new RecordModal().showCreate(view, {entityType: target, attributes, fullFormDisabled: true, afterSave: save});
            } else {
                const modal = await view.createView('eliLinkExisting',
                    view.getMetadata().get(`clientDefs.${target}.modalViews.select`) || 'views/modals/select-records',
                    {entityType: target, createButton: false, multiple: false, onSelect: records => records[0] && save(records[0])});
                await modal.render();
            }
        };
        if (options.create !== false && acl.checkScope(target, 'create')) add('Add new', () => choose(true), true);
        if (options.select !== false) add('Link existing', () => choose(false));
        if (controls.childElementCount) container.append(controls);
    });
