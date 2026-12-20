define('eli-industrial-crm:views/demo-activity-detail',
    ['crm:views/meeting/detail', 'eli-industrial-crm:views/meeting-properties', 'eli-industrial-crm:views/meeting-field-notes'],
    (Detail, meetingProperties, meetingNotes) => {
    return class extends Detail {
        afterRender() {
            super.afterRender();
            if (this.model.entityType !== 'Meeting') return;
            this.stopMeetingNotes?.();
            this.el.querySelector('.eli-meeting-properties')?.remove();
            this.el.querySelector('.eli-meeting-notes')?.remove();
            const region = document.createElement('section');
            region.className = 'eli-meeting-properties panel panel-default panel-body';
            (this.el.querySelector('.record-grid') || this.el).append(region);
            meetingProperties(region, this.model.id);
            const notes = document.createElement('section');
            notes.className = 'eli-meeting-notes panel panel-default panel-body';
            region.after(notes);
            this.stopMeetingNotes = meetingNotes(notes, this.model.id, region);
        }

        onRemove() {
            this.stopMeetingNotes?.();
            super.onRemove();
        }

        controlSendInvitationsButton() {
            this.hideHeaderActionItem('sendInvitations');
        }

        controlSendCancellationButton() {
            this.hideHeaderActionItem('sendCancellation');
        }
    };
});
