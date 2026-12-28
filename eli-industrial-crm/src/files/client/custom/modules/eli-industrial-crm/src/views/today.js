define('eli-industrial-crm:views/today', ['views/dashlets/abstract/base'], Dashlet => {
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
            const now = this.getDateTime().getNowMoment();
            const timeZone = this.getDateTime().getTimeZone();
            const start = now.clone().startOf('day');
            const tomorrow = start.clone().add(1, 'day');
            try {
                const result = await Espo.Ajax.getRequest('EliWorkspace/today', {
                    day: start.format('YYYY-MM-DD'), start: start.toISOString(), end: tomorrow.toISOString(),
                });
                queue.replaceChildren();
                const date = new Intl.DateTimeFormat('en-US', {weekday: 'long', month: 'long', day: 'numeric', timeZone}).format(now.toDate());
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
                const pendingAlerts = [...result.tasks, ...result.teamTasks].filter(row => !row.acknowledgement).length;
                const badge = element(pendingAlerts ? 'a' : 'span', `${pendingAlerts} new task alert${pendingAlerts === 1 ? '' : 's'}`, 'btn btn-default eli-home-alert-badge');
                badge.classList.toggle('eli-home-alert-badge--pending', pendingAlerts > 0);
                badge.setAttribute('aria-label', `${pendingAlerts} unacknowledged task alerts`);
                if (pendingAlerts) badge.href = '#eli-home-task-alerts';
                badge.onclick = event => {
                    event.preventDefault();
                    const own = result.tasks.some(row => !row.acknowledgement);
                    queue.querySelector(own ? '#eli-home-task-alerts' : '#eli-home-team-alerts')
                        ?.scrollIntoView({block: 'start'});
                };
                header.append(badge);
                queue.append(header);
                const groups = [
                    ['My tasks due or overdue', result.tasks, '#Task/view/', 'No assigned tasks are due today or overdue.'],
                    ['Drafts awaiting approval', result.drafts, '#EliWorkspace/draft/id=', 'No drafts waiting for your review.'],
                    ['New matches today', result.matches, '#EliWorkspace/match/id=', 'No matches on properties or requirements added today.'],
                    ['Showings today', result.showings, '#Meeting/view/', 'No showings scheduled today.'],
                ];
                if (this.getUser().isAdmin()) {
                    groups.push(['Team overdue tasks', result.teamTasks, '#Task/view/', 'No overdue tasks for your teams.']);
                }
                const metrics = element('div', null, 'eli-today-metrics');
                const sections = element('div', null, 'eli-today-sections');
                queue.append(metrics, sections);
                for (const [index, [label, records, route, emptyText]] of groups.entries()) {
                    if (index < 4 || route === '#Task/view/') {
                        const metric = element('a');
                        metric.href = ['#Task/list/primaryFilter=eliMyDue', '#EliWorkspace/queue', '#EliWorkspace/match', '#Calendar',
                             '#eli-home-team-alerts'][index];
                         if (index === 4) {
                             metric.onclick = event => {
                                 event.preventDefault();
                                 queue.querySelector('#eli-home-team-alerts')?.scrollIntoView({block: 'start'});
                            };
                        }
                        const count = route === '#EliWorkspace/match/id=' ?
                            records.reduce((sum, record) => sum + record.total, 0) : records.length;
                        const shortLabel = ['My tasks due', 'Drafts to review', 'New matches', 'Showings today', 'Team overdue'][index];
                        metric.dataset.status = count ? ['attention', 'review', 'matches', 'showings', 'attention'][index] : 'empty';
                        metric.setAttribute('aria-label', `${label}: ${count}`);
                        metric.append(element('span', shortLabel), element('strong', String(count)));
                        metrics.append(metric);
                    }

                    const section = element('section', null, 'eli-surface eli-today-section');
                    if (index === 0) section.classList.add('eli-today-priority');
                    section.append(element('h3', label));
                    if (route === '#Task/view/') section.id = index === 0 ? 'eli-home-task-alerts' : 'eli-home-team-alerts';
                    if (index === 0 && records.some(record => record.overdue)) {
                        metrics.before(section);
                    } else {
                        sections.append(section);
                    }
                    if (!records.length) {
                        section.append(element('p', emptyText, 'text-muted'));
                    }
                    const ordered = route === '#Task/view/' ? [...records].sort((a, b) => Number(b.overdue) - Number(a.overdue)) : records;
                    for (const record of ordered) {
                        const row = document.createElement('p');
                        if (record.overdue) row.classList.add('eli-today-overdue');
                        const link = document.createElement('a');
                        link.href = route + record.id;
                        link.textContent = record.name;
                        row.append(link);
                        if (record.total) row.append(` · ${record.total} matches`);
                        if (record.start) {
                            const time = new Date(record.start.replace(' ', 'T') + 'Z');
                            row.append(` · ${time.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit', timeZone})}`);
                        }
                        if (record.assignee) row.append(' · ' + record.assignee);
                        if (record.due) {
                            row.append(' · ', element('span', record.overdue ? 'Overdue' : 'Due today',
                                record.overdue ? 'eli-home-due eli-home-due--overdue' : 'eli-home-due'), ` · ${record.due}`);
                            if (record.acknowledgement) {
                                row.append(element('span', ` · Acknowledged by ${record.acknowledgement.who} · ${record.acknowledgement.when} UTC`));
                            } else {
                                const acknowledge = element('button', 'Acknowledge', 'btn btn-default btn-xs');
                                acknowledge.type = 'button';
                                acknowledge.title = 'Mark the alert as seen. The task stays open.';
                                acknowledge.onclick = async () => {
                                    acknowledge.disabled = true;
                                    try {
                                        await Espo.Ajax.postRequest('EliWorkspace/acknowledge-task', {id: record.id});
                                        await this.load(queue);
                                    } catch {
                                        acknowledge.disabled = false;
                                        row.append(' Could not acknowledge this alert.');
                                    }
                                };
                                row.append(' ', acknowledge);
                            }
                        }
                        if (route === '#Task/view/' && record.editable) {
                            const snooze = record.due.length === 10 ? {dateEndDate: tomorrow.format('YYYY-MM-DD')} : {
                                dateEnd: tomorrow.clone().hour(17).utc().format('YYYY-MM-DD HH:mm:ss'),
                            };
                            for (const [text, payload] of [['Done', {status: 'Completed'}], ['Snooze to tomorrow', snooze]]) {
                                const button = document.createElement('button');
                                button.type = 'button';
                                button.className = text === 'Done' ? 'btn btn-primary btn-xs' : 'btn btn-default btn-xs';
                                if (text === 'Done') button.title = 'Complete this task.';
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
            } catch (error) {
                if (error?.status === 403) {
                    queue.textContent = 'Today’s alerts are unavailable for your role.';
                    return;
                }
                queue.textContent = 'Today’s queue is unavailable. Open Tasks, Showings, or the Approval Queue to continue.';
            }
        }
    };
});
