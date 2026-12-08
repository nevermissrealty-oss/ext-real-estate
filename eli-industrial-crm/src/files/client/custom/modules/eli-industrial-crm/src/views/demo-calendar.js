define('eli-industrial-crm:views/demo-calendar', ['crm:views/calendar/calendar'], Calendar => {
    return class extends Calendar {
        data() {
            const data = super.data();
            return {...data, todayLabelShort: data.todayLabel};
        }

        fillColor(event) {
            if (event.scope === 'Meeting' && /^Showing\s+[—–-]\s/u.test(event.title || '')) {
                event.originalColor = '#245782';
            }
            super.fillColor(event);
        }

        fetchEvents(from, to, callback) {
            super.fetchEvents(from, to, events => {
                callback(events);
                if (!this.el?.isConnected) return;
                let guide = this.el.querySelector('.eli-calendar-guide');
                if (!guide) {
                    guide = document.createElement('p');
                    guide.className = 'eli-calendar-guide';
                    guide.setAttribute('role', 'status');
                    this.el.prepend(guide);
                }
                const hasRecords = events.some(event => event.recordId && event.display !== 'inverse-background');
                guide.textContent = hasRecords ? 'Showings are marked in blue. ' : 'No CRM events in this date range. ';
                if (this.getAcl().checkScope('Meeting', 'create')) {
                    const record = document.createElement('a');
                    record.href = '#EliWorkspace/showing';
                    record.textContent = 'Record a showing';
                    guide.append(record, '. No invitation is sent.');
                }
            });
        }

        createEvent(values = {}) {
            const query = values.dateStart ? '/start=' + encodeURIComponent(values.dateStart) : '';
            this.getRouter().navigate('#EliWorkspace/showing' + query, {trigger: true});
        }
    };
});
