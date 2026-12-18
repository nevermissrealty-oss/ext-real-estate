define('eli-industrial-crm:views/fields/contact-completeness', ['views/fields/varchar'], Varchar => {
    return class extends Varchar {
        data() {
            const data = super.data();
            if (!this.isReadMode()) return data;

            const scope = this.model.entityType;
            const checks = scope === 'Contact'
                ? [['phoneNumber', 'phoneNumber', 'Phone'], ['account', 'accountId', 'Company']]
                : [['phoneNumber', 'phoneNumber', 'Phone'], ['emailAddress', 'emailAddress', 'Email']];
            const visible = checks.filter(([field]) => this.getAcl().checkField(scope, field, 'read'));
            if (!visible.length) return data;
            const missing = visible.filter(([, attribute]) => !this.model.get(attribute)).map(([, , label]) => label);
            return {...data, isNotEmpty: true, value: missing.length ? `${missing.join(', ')} not provided` : 'Complete'};
        }
    };
});
