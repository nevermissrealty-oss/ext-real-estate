define('eli-industrial-crm:views/today', ['views/dashlets/abstract/base'], Dashlet => {
    function dateKey(date) {
        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    }

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    return class extends Dashlet {
        template = 'eli-industrial-crm:today';

        afterRender() {
            super.afterRender();
            this.load(this.el.querySelector('.eli-today-queue'));
        }

        async load(queue) {
            const now = new Date();
            const start = new Date(now.getFullYear(), now.getMonth(), now.getDate());
            const tomorrow = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1);
            try {
                const result = await Espo.Ajax.getRequest('EliWorkspace/today', {
                    day: dateKey(start), start: start.toISOString(), end: tomorrow.toISOString(),
                });
                queue.replaceChildren();
                const date = new Intl.DateTimeFormat('en-US', {weekday: 'long', month: 'long', day: 'numeric'}).format(now);
                const header = element('header', null, 'eli-today-heading');
                const intro = element('div');
                intro.append(element('p', 'Today / Broker workspace', 'eli-eyebrow'),
                    element('h2', 'Today'), element('p', `${date} · Your industrial brokerage work`));
                header.append(intro);
                if (this.getAcl().checkScope('Meeting', 'create')) {
                    const showing = element('a', 'Record showing', 'btn btn-primary');
                    showing.href = '#EliWorkspace/showing';
                    header.append(showing);
                }
                queue.append(header);
                const groups = [
                    ['Due or overdue tasks', result.tasks, '#Task/view/', 'No assigned tasks are due today or overdue.'],
                    ['Drafts awaiting approval', result.drafts, '#EliWorkspace/draft/id=', 'No drafts waiting for your review.'],
                    ['New matches today', result.matches, '#EliWorkspace/match/id=', 'No matches on properties or requirements added today.'],
                    ['Showings today', result.showings, '#Meeting/view/', 'No showings scheduled today.'],
                ];
                const metrics = element('div', null, 'eli-today-metrics');
                const sections = element('div', null, 'eli-today-sections');
                queue.append(metrics, sections);
                for (const [index, [label, records, route, emptyText]] of groups.entries()) {
                    const metric = element('a');
                    metric.href = ['#Task', '#EliWorkspace/queue', '#EliWorkspace/match', '#Calendar'][index];
                    const count = route === '#EliWorkspace/match/id=' ? records.reduce((sum, record) => sum + record.total, 0) : records.length;
                    const shortLabel = ['Tasks due', 'Drafts to review', 'New matches', 'Showings today'][index];
                    metric.setAttribute('aria-label', `${label}: ${count}`);
                    metric.append(element('span', shortLabel), element('strong', String(count)));
                    metrics.append(metric);

                    const section = element('section', null, 'eli-surface eli-today-section');
                    section.append(element('h3', label));
                    sections.append(section);
                    if (!records.length) {
                        section.append(element('p', emptyText, 'text-muted'));
                    }
                    for (const record of records) {
                        const row = document.createElement('p');
                        const link = document.createElement('a');
                        link.href = route + record.id;
                        link.textContent = record.name;
                        row.append(link);
                        if (record.total) row.append(` · ${record.total} matches`);
                        if (record.start) {
                            const time = new Date(record.start.replace(' ', 'T') + 'Z');
                            row.append(` · ${time.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'})}`);
                        }
                        if (route === '#Task/view/' && this.getAcl().checkScope('Task', 'edit')) {
                            const snooze = record.due.length === 10 ? {dateEndDate: dateKey(tomorrow)} : {
                                dateEnd: new Date(tomorrow.getFullYear(), tomorrow.getMonth(), tomorrow.getDate(), 17)
                                    .toISOString().slice(0, 19).replace('T', ' '),
                            };
                            for (const [text, payload] of [['Done', {status: 'Completed'}], ['Snooze to tomorrow', snooze]]) {
                                const button = document.createElement('button');
                                button.type = 'button';
                                button.className = 'btn btn-default btn-xs';
                                button.textContent = text;
                                button.onclick = async () => {
                                    for (const control of row.querySelectorAll('button')) control.disabled = true;
                                    try {
                                        await Espo.Ajax.putRequest('Task/' + record.id, payload);
                                        await this.load(queue);
                                    } catch {
                                        row.append(' Could not update this task. Open the task to review it.');
                                        for (const control of row.querySelectorAll('button')) control.disabled = false;
                                    }
                                };
                                row.append(' ', button);
                            }
                        }
                        section.append(row);
                    }
                }
            } catch {
                queue.textContent = 'Today’s queue is unavailable. Open Tasks, Showings, or the Approval Queue to continue.';
            }
        }
    };
});
