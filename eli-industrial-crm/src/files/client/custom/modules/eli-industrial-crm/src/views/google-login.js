define('eli-industrial-crm:views/google-login', ['views/login'], Login => class extends Login {
    afterRender() {
        super.afterRender();

        const form = this.element.querySelector('#login-form');
        const recovery = document.createElement('p');
        recovery.className = 'eli-google-recovery text-muted';
        recovery.textContent = 'Password recovery access';
        this.usernameElement.closest('.cell').before(recovery);

        this.googleNotice = document.createElement('p');
        this.googleNotice.className = 'eli-google-notice';
        this.googleNotice.setAttribute('role', 'status');
        this.googleNotice.hidden = true;
        form.prepend(this.googleNotice);

        if (this.handler && this.method === 'Oidc') {
            this.showFallback();
            this.signInElement.textContent = 'Sign in with Google';
            this.signInElement.classList.replace('btn-default', 'btn-primary');
            this.signInElement.classList.add('eli-google-button');
            this.submitElement.classList.replace('btn-primary', 'btn-default');
        } else if (!this.handler) {
            Espo.Ajax.getRequest('EliGoogleSignIn').then(state => {
                if (!state.available) this.showGoogleNotice(state.reason);
            }).catch(() => this.showGoogleNotice('Google sign-in is unavailable.'));
        }
    }

    async signIn() {
        this.googleAttempt = this.method === 'Oidc';
        if (this.googleAttempt) this.googleNotice.hidden = true;
        try {
            await super.signIn();
        } finally {
            this.googleAttempt = false;
        }
    }

    onWrongCredentials() {
        if (!this.googleAttempt) return super.onWrongCredentials();
        Espo.Ui.notify(false);
        this.showGoogleNotice('Google sign-in denied. Use a verified Google account approved by your CRM administrator.');
    }

    onError() {
        if (!this.googleAttempt) return super.onError();
        Espo.Ui.notify(false);
        this.showGoogleNotice('Google sign-in could not be completed. Try again or use password recovery access.');
    }

    showGoogleNotice(text) {
        this.googleNotice.textContent = text;
        this.googleNotice.hidden = false;
    }
});
