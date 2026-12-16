define('eli-industrial-crm:views/account-login', ['eli-industrial-crm:views/google-login'], Login => {
    const route = 'EliAccountRequest';
    const post = (path, body) => Espo.Ajax.postRequest(route + path, body);
    const explanation = xhr => xhr?.getResponseHeader?.('X-Status-Reason') || 'Could not complete the request. Try again.';

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(label, action, type = 'button', primary = false) {
        const btn = element('button', label, 'btn btn-' + (primary ? 'primary' : 'default'));
        btn.type = type;
        if (action) btn.onclick = action;
        return btn;
    }

    async function solve(challenge) {
        if (!crypto.subtle) throw new Error('Use the HTTPS CRM site to request access.');
        const encoder = new TextEncoder();
        // Batch work without holding the browser's UI thread in a synchronous loop.
        for (let start = 0; start < 2_000_000; start += 128) {
            const results = await Promise.all(Array.from({length: 128}, async (_, i) => {
                const n = start + i;
                const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', encoder.encode(challenge + ':' + n)));
                return hash[0] === 0 && hash[1] === 0 ? n : null;
            }));
            const answer = results.find(result => result !== null);
            if (answer !== undefined) return String(answer);
        }
        throw new Error('Could not complete the request check. Try again.');
    }

    return class extends Login {
        template = 'eli-industrial-crm:account-login';

        afterRender() {
            super.afterRender();
            this.form = this.element.querySelector('#login-form');
            this.panel = this.element.querySelector('[data-access-panel]');
            this.error = this.form.querySelector('[data-login-error]');
            this.form.querySelector('.eli-google-recovery')?.remove();
            if (!this.handler) {
                // Password is the only active sign-in in the current operator configuration.
                this.googleNotice.remove();
            } else {
                this.submitElement.classList.replace('btn-default', 'btn-primary');
                this.signInElement?.classList.replace('btn-primary', 'btn-default');
            }
            this.form.querySelector('[data-access-open]').onclick = () => this.openRequest();
            this.form.querySelector('[data-forgot-open]').onclick = () => this.openForgot();
            const toggle = this.form.querySelector('[data-action=toggleShowPassword]');
            new MutationObserver(() => {
                const visible = this.passwordElement.type === 'text';
                toggle.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
                toggle.setAttribute('aria-pressed', String(visible));
            }).observe(this.passwordElement, {attributeFilter: ['type']});
            const match = /^#verify-account\/([a-f0-9]{64})$/.exec(location.hash);
            if (match) this.openVerification(match[1]);
        }

        onWrongCredentials() {
            if (this.googleAttempt) return super.onWrongCredentials();
            Espo.Ui.notify(false);
            this.error.textContent = 'Sign-in failed. Check your username and password or contact Joseph for access.';
            this.error.hidden = false;
        }

        onError() {
            if (this.googleAttempt) return super.onError();
            Espo.Ui.notify(false);
            this.error.textContent = 'Sign-in is temporarily unavailable. Try again or contact Joseph.';
            this.error.hidden = false;
        }

        showAccess(title) {
            this.form.hidden = true;
            this.panel.hidden = false;
            const heading = element('h2', title);
            heading.setAttribute('tabindex', '-1');
            this.panel.replaceChildren(heading);
            heading.focus();
        }

        returnLink() {
            return button('Back to sign in', () => {
                this.panel.replaceChildren();
                this.panel.hidden = true;
                this.form.hidden = false;
                this.usernameElement.focus();
            });
        }

        async openRequest() {
            this.showAccess('Request access');
            const loading = element('p', 'Checking availability…');
            this.panel.append(loading, this.returnLink());
            try {
                if (!(await Espo.Ajax.getRequest(route)).available) {
                    loading.textContent = 'Online requests are unavailable. Contact Joseph for access.';
                    return;
                }
            } catch {
                loading.textContent = 'Online requests are unavailable. Contact Joseph for access.';
                return;
            }
            if (this.panel.hidden) return;
            const form = element('form');
            form.setAttribute('aria-label', 'Create account request');
            const intro = element('p', 'Verify your email first. CRM access starts only after administrator approval.');
            const fields = [
                ['fullName','Full name','text','name',100,true],
                ['email','Email','email','email',254,true],
                ['company','Company or role','text','organization',150,true],
                ['username','Username (optional, defaults to your email)','text','username',50,false],
                ['password','Password (at least 12 characters)','password','new-password',72,true],
                ['note','Note (optional)','textarea','off',1000,false],
            ];
            for (const [name, label, type, autocomplete, length, required] of fields) {
                const wrap = element('label', label);
                const input = element(type === 'textarea' ? 'textarea' : 'input', null, 'form-control');
                if (type !== 'textarea') input.type = type;
                input.name = name;
                input.autocomplete = autocomplete;
                input.maxLength = length;
                input.required = required;
                if (type === 'password') input.minLength = 12;
                wrap.append(input);
                form.append(wrap);
            }
            const notice = element('p', '', 'eli-auth-message');
            notice.setAttribute('role','status');
            notice.hidden = true;
            const submit = button('Submit request', null, 'submit', true);
            form.append(notice, submit);
            this.panel.replaceChildren(this.panel.firstChild, intro, form, this.returnLink());
            form.onsubmit = async event => {
                event.preventDefault();
                if (submit.disabled) return;
                submit.disabled = true;
                notice.hidden = false;
                notice.textContent = 'Checking and submitting your request…';
                try {
                    const {challenge} = await post('/challenge', {});
                    const answer = await solve(challenge);
                    if (!form.isConnected) return;
                    const input = Object.fromEntries(new FormData(form));
                    await post('', {...input, challenge, answer});
                    this.showAccess('Check your email');
                    this.panel.append(element('p', 'If your request is eligible, you’ll receive a verification link. After verification, an administrator must approve access.'), this.returnLink());
                } catch (e) {
                    notice.textContent = e instanceof Error ? e.message : explanation(e);
                } finally {
                    form.elements.password.value = '';
                    submit.disabled = false;
                }
            };
        }


        openForgot() {
            this.showAccess('Forgot password');
            const intro = element('p', 'Enter your username and email. If they match an account, we will email you a link to set a new password.');
            const form = element('form');
            form.setAttribute('aria-label', 'Forgot password');
            const fields = [
                ['userName','Username','text','username',255,true],
                ['emailAddress','Email','email','email',254,true],
            ];
            for (const [name, label, type, autocomplete, length, required] of fields) {
                const wrap = element('label', label);
                const input = element('input', null, 'form-control');
                input.type = type;
                input.name = name;
                input.autocomplete = autocomplete;
                input.maxLength = length;
                input.required = required;
                if (name === 'userName') input.value = this.usernameElement.value || '';
                wrap.append(input);
                form.append(wrap);
            }
            const notice = element('p', '', 'eli-auth-message');
            notice.setAttribute('role','status');
            notice.hidden = true;
            const submit = button('Email me a reset link', null, 'submit', true);
            form.append(notice, submit);
            this.panel.append(intro, form, this.returnLink());
            form.onsubmit = async event => {
                event.preventDefault();
                if (submit.disabled) return;
                submit.disabled = true;
                notice.hidden = false;
                notice.textContent = 'Sending…';
                try {
                    const input = Object.fromEntries(new FormData(form));
                    await Espo.Ajax.postRequest('User/passwordChangeRequest', input);
                    this.showAccess('Check your email');
                    this.panel.append(element('p', 'If the username and email match an account, a password reset link is on its way. The link expires in 3 hours.'), this.returnLink());
                } catch (e) {
                    notice.textContent = 'Could not send the reset email. Try again, or contact Joseph.';
                    submit.disabled = false;
                }
            };
        }

        openVerification(token) {
            this.showAccess('Verify email');
            const notice = element('p', 'Confirm that you requested access to the CRM.');
            notice.setAttribute('role', 'status');
            const verify = button('Verify email', async () => {
                verify.disabled = true;
                history.replaceState(null, '', location.pathname + location.search);
                try {
                    await post('/verify', {token});
                    this.showAccess('Pending administrator approval');
                    this.panel.append(element('p', 'Your email is verified. You’ll be able to sign in after Joseph approves the request.'), this.returnLink());
                } catch (e) {
                    notice.textContent = explanation(e);
                }
            }, 'button', true);
            this.panel.append(notice, verify, this.returnLink());
        }
    };
});
