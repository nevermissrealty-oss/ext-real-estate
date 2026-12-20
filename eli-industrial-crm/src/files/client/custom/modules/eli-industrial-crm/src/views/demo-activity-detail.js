define('eli-industrial-crm:views/demo-activity-detail',
    ['crm:views/meeting/detail', 'eli-industrial-crm:views/meeting-properties'], (Detail, meetingProperties) => {
    return class extends Detail {
        afterRender() {
            super.afterRender();
            if (this.model.entityType !== 'Meeting') return;
            this.el.querySelector('.eli-meeting-properties')?.remove();
            const region = document.createElement('section');
            region.className = 'eli-meeting-properties panel panel-default panel-body';
            (this.el.querySelector('.record-grid') || this.el).append(region);
            meetingProperties(region, this.model.id);
        }

        controlSendInvitationsButton() {
            this.hideHeaderActionItem('sendInvitations');
        }

        controlSendCancellationButton() {
            this.hideHeaderActionItem('sendCancellation');
        }
    };
});
