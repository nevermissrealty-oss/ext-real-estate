define('eli-industrial-crm:views/linked-note-stream', ['views/stream/panel'], Panel => class extends Panel {
    afterRender() {
        super.afterRender();
        const textarea = this.el.querySelector('textarea[data-name=post]');
        if (!this.getAcl().checkScope('EliNote', 'read') ||
            !this.getAcl().checkField('EliNote', 'body', 'read')) return;

        this.el.querySelector('.eli-linked-stream-notes')?.remove();
        const section = document.createElement('section');
        section.className = 'eli-linked-stream-notes margin-bottom';
        const scope = this.model.entityType;
        const opposite = scope === 'Contact' ? 'RealEstateProperty' : 'Contact';
        const relatedField = scope === 'Contact' ? 'contact' : 'property';
        if (textarea && this.getAcl().checkScope('EliNote', 'create') && this.getAcl().checkScope(opposite, 'read')) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-default';
            button.textContent = scope === 'Contact' ? 'Link property and post note' : 'Link contact and post note';
            button.onclick = async () => {
                const draft = textarea.value;
                const modal = await this.createView('eliLinkedNoteModal', 'views/modals/edit', {
                    scope: 'EliNote', layoutName: 'detail', fullFormDisabled: true,
                    attributes: {[relatedField + 'Id']: this.model.id, [relatedField + 'Name']: this.model.get('name'),
                        name: draft.trim().split(/\r?\n/)[0].slice(0, 120), body: draft},
                });
                this.listenToOnce(modal, 'after:save', () => {
                    if (textarea.value === draft && !(this.seed.get('attachmentsIds') || []).length) this.setPostText(null);
                    this.loadLinkedNotes(section, results);
                    this.collection.fetchNew();
                    this.model.trigger('update-related:eliWorkingNotes');
                });
                await modal.render();
            };
            section.append(button);
        }
        const results = document.createElement('div');
        section.append(results);
        if (textarea) (textarea.closest('.textarea-container') ?? textarea).after(section);
        else this.el.prepend(section);
        this.loadLinkedNotes(section, results);
    }

    async loadLinkedNotes(section, results) {
        try {
            const {list} = await Espo.Ajax.getRequest(`${this.model.entityType}/${this.model.id}/eliWorkingNotes`,
                {select: 'name,body', maxSize: 10, orderBy: 'name', order: 'asc'},
                {error: xhr => { xhr.errorIsHandled = true; }});
            if (!section.isConnected) return;
            results.replaceChildren();
            if (!list.length) return;
            const title = document.createElement('h4');
            title.textContent = 'Working notes';
            results.append(title);
            for (const note of list) {
                const entry = document.createElement('article');
                const link = document.createElement('a');
                link.href = '#EliNote/view/' + encodeURIComponent(note.id);
                link.textContent = note.name;
                const body = document.createElement('p');
                body.style.whiteSpace = 'pre-wrap';
                body.textContent = note.body;
                entry.append(link, body);
                results.append(entry);
            }
        } catch {
            if (section.isConnected) results.textContent = 'Working notes could not be loaded.';
        }
    }
});
