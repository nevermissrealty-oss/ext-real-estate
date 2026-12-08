define('eli-industrial-crm:views/demo-activity-modal', ['crm:views/meeting/modals/detail'], Detail => {
    return class extends Detail {
        showActionItem(name) {
            if (name === 'sendInvitations' || name === 'sendCancellation') return;
            super.showActionItem(name);
        }
    };
});
