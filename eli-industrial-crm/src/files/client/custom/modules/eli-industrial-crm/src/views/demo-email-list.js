define('eli-industrial-crm:views/demo-email-list', ['views/email/list'], EmailList => {
    return class extends EmailList {
        actionComposeEmail() {
            this.getRouter().navigate('#EliWorkspace/inquiry', {trigger: true});
        }
    };
});
