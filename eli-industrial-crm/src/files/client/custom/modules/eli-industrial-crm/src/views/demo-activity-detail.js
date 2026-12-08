define('eli-industrial-crm:views/demo-activity-detail', ['crm:views/meeting/detail'], Detail => {
    return class extends Detail {
        controlSendInvitationsButton() {
            this.hideHeaderActionItem('sendInvitations');
        }

        controlSendCancellationButton() {
            this.hideHeaderActionItem('sendCancellation');
        }
    };
});
