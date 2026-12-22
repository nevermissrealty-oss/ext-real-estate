define('eli-industrial-crm:views/duplicate-warning', [], () => async request => {
    const confirmed = {};
    for (;;) {
        try {
            return await request(confirmed);
        } catch (xhr) {
            if (xhr?.getResponseHeader?.('X-Status-Reason') !== 'eli-duplicate') throw xhr;
            const {scope, list} = xhr.responseJSON ?? JSON.parse(xhr.responseText);
            if (confirmed[scope] || !list?.length) throw xhr;

            const dialog = document.createElement('dialog');
            dialog.style.cssText = 'padding: 20px; border: 1px solid #aaa; border-radius: 6px; max-width: 90vw;';
            const title = document.createElement('h4');
            title.textContent = 'Possible duplicate';
            const records = document.createElement('ul');
            for (const record of list) {
                const item = document.createElement('li');
                const link = document.createElement('a');
                link.textContent = record.name || 'Open existing record';
                link.href = '#' + encodeURIComponent(scope) + '/view/' + encodeURIComponent(record.id);
                link.addEventListener('click', () => dialog.close('cancel'));
                item.append(link);
                records.append(item);
            }
            const form = document.createElement('form');
            form.method = 'dialog';
            for (const [label, value, style] of [['Cancel', 'cancel', 'default'], ['Create anyway', 'create', 'primary']]) {
                const button = document.createElement('button');
                button.className = 'btn btn-' + style;
                button.value = value;
                button.textContent = label;
                form.append(button, ' ');
            }
            dialog.append(title, records, form);
            document.body.append(dialog);
            const decision = new Promise(resolve => dialog.addEventListener('close', () => resolve(dialog.returnValue), {once: true}));
            dialog.showModal();
            const action = await decision;
            dialog.remove();
            if (action !== 'create') return null;
            confirmed[scope] = true;
        }
    }
});
