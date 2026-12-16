define('eli-industrial-crm:views/quick-log-requirement', [], () => (select, parent = select.parentElement) => {
    const label = document.createElement('label');
    label.textContent = 'Search other Requirements';
    const input = document.createElement('input');
    input.className = 'form-control';
    input.type = 'search';
    label.append(input);
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    const results = document.createElement('div');
    results.className = 'ql-results';
    parent.after(label, status, results);
    let generation = 0;
    let timer;
    input.addEventListener('input', () => {
        const turn = ++generation;
        clearTimeout(timer);
        results.replaceChildren();
        status.textContent = '';
        const query = input.value.trim();
        if (!query) return;
        timer = setTimeout(async () => {
            try {
                const rows = await Espo.Ajax.getRequest('EliWorkspace/quick-log-search', {kind: 'requirement', q: query});
                if (turn !== generation || !input.isConnected) return;
                status.textContent = rows.length ? 'Select a Requirement to link to this activity.' : 'No matching Requirement.';
                for (const row of rows) {
                    const button = document.createElement('button');
                    button.className = 'btn btn-default';
                    button.type = 'button';
                    button.textContent = row.name;
                    button.onclick = () => {
                        if (!Array.from(select.options).some(option => option.value === row.id)) {
                            select.add(new Option(row.name, row.id));
                        }
                        select.disabled = false;
                        select.value = row.id;
                        results.replaceChildren();
                        input.value = '';
                        status.textContent = 'Selected ' + row.name + '.';
                        select.focus();
                    };
                    results.append(button);
                }
            } catch {
                if (turn === generation) status.textContent = 'Requirement search is unavailable.';
            }
        }, 200);
    });
    return () => {
        clearTimeout(timer);
        generation++;
        input.value = '';
        status.textContent = '';
        results.replaceChildren();
    };
});
