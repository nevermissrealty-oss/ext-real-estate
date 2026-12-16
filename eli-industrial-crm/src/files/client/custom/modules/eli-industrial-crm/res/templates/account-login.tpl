<div class="eli-login-shell">
    <main id="login" class="eli-login-card panel panel-default">
        <header class="eli-login-brand">
            <img src="{{logoSrc}}" alt="Bussel Realty" class="logo">
            <div>
                <h1>CRM</h1>
                <p>Private workspace for commercial real estate.</p>
            </div>
        </header>
        <div class="panel-body">
            <form id="login-form">
                <h2>Sign in</h2>
                <p class="eli-auth-message" data-login-error role="alert" hidden></p>
                <div class="form-group cell" data-name="username">
                    <label for="field-userName">Username</label>
                    <input class="form-control" id="field-userName" name="username" type="text"
                        autocomplete="username" autocapitalize="off" spellcheck="false" maxlength="255" required>
                </div>
                <div class="form-group cell" data-name="password">
                    <label for="field-password">Password</label>
                    <div class="eli-password-input" data-role="password-input-container">
                        <input class="form-control" id="field-password" name="password" type="password"
                            autocomplete="current-password" maxlength="255" required>
                        <button class="btn btn-link" type="button" data-action="toggleShowPassword"
                            aria-label="Show password" aria-pressed="false"><span class="far fa-eye" aria-hidden="true"></span></button>
                    </div>
                </div>
                {{#if anotherUser}}<div class="form-group cell"><label>Log in as</label><div>{{anotherUser}}</div></div>{{/if}}
                <div class="cell" data-name="submit">
                    <button class="btn btn-primary eli-login-primary" id="btn-login" type="submit">Sign in</button>
                </div>
                {{#if hasSignIn}}
                    <div class="cell" data-name="sign-in">
                        {{#if hasFallback}}<button class="btn btn-link" type="button" data-action="showFallback">Use password</button>{{/if}}
                        <button class="btn btn-default" id="sign-in" type="button">{{signInText}}</button>
                    </div>
                {{/if}}
                <div class="eli-login-actions">
                    <button class="btn btn-link" type="button" data-forgot-open>Forgot password?</button>
                    <button class="btn btn-link" type="button" data-access-open>Request access</button>
                </div>
            </form>
            <section data-access-panel aria-label="Request access" hidden></section>
        </div>
    </main>
</div>
<footer>{{{footer}}}</footer>
