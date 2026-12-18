define('eli-industrial-crm:views/demo-calendar', ['crm:views/calendar/calendar', 'moment'], (Calendar, moment) => {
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
            const includeTeam = !this.options.userId && !this.teamIdList?.length && this.enabledScopeList.includes('Meeting');
            const teamMeetings = includeTeam
                ? Espo.Ajax.getRequest('EliWorkspace/calendar-meetings', {from, to}, {
                    timeout: 8000, error: xhr => { xhr.errorIsHandled = true; },
                }).catch(() => null)
                : Promise.resolve([]);
            super.fetchEvents(from, to, async events => {
                const extra = await teamMeetings;
                const ids = new Set(events.map(event => event.id));
                if (extra?.length) events.push(...this.convertToFcEvents(extra).filter(event => !ids.has(event.id)));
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
                if (extra === null) guide.append('Team meetings could not be loaded. ');
                if (this.getAcl().checkScope('Meeting', 'create')) {
                    const record = document.createElement('a');
                    record.href = '#EliWorkspace/showing';
                    record.textContent = 'Record a showing';
                    const meeting = document.createElement('button');
                    meeting.type = 'button';
                    meeting.className = 'btn btn-default btn-xs';
                    meeting.textContent = 'Create Meeting';
                    meeting.onclick = () => this.createEvent();
                    guide.append(record, '. No invitation is sent. ', meeting);
                }
            });
        }

        createEvent(values = {}) {
            if (!values.allDay && values.dateStart) return super.createEvent(values);

            const zone = 'America/New_York';
            const day = values.dateStartDate || (this.mode === 'day' || this.mode === 'agendaDay' ? this.date : null) ||
                moment.tz(zone).format('YYYY-MM-DD');
            const start = moment.tz(`${day} 09:00`, 'YYYY-MM-DD HH:mm', zone).utc();
            const format = this.getDateTime().internalDateTimeFormat;
            return super.createEvent({
                dateStart: start.format(format),
                dateEnd: start.clone().add(1, 'hour').format(format),
            });
        }
    };
});
