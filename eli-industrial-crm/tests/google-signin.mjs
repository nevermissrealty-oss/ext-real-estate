// Use the private fixture and the loopback Google mock. Never run this against a hosted CRM.
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

const local = 'http://127.0.0.1:8405/api/v1/';
const plain = 'http://127.0.0.1:8406/api/v1/';
const offline = 'http://127.0.0.1:8407/api/v1/';
async function request(base, path, headers = {}, expected = 200) {
    const response = await fetch(base + path, {headers});
    assert.equal(response.status, expected, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return response;
}
const basic = (user, password) => ({'Espo-Authorization': Buffer.from(user + ':' + password).toString('base64')});
const admin = basic('admin', process.env.ELI_FIXTURE_PASSWORD);
const eli = basic('eli.fixture', process.env.ELI_APPROVER_PASSWORD);
const total = async () => (await (await request(plain, 'User?maxSize=1', admin)).json()).total;
const users = await total();
const passwordAdmin = (await (await request(local, 'App/user', admin)).json()).user;
const passwordEli = (await (await request(plain, 'App/user', eli)).json()).user;
await request(local, 'App/user', eli, 401);
const publicStatus = (await (await request(local, 'EliGoogleSignIn')).json());
assert.deepEqual(publicStatus, {available: true, reason: null});
const adminStatus = await (await request(local, 'EliGoogleSignIn/admin', admin)).json();
assert.deepEqual(adminStatus, {available: true, configured: true, allowlistCount: 2, reason: null, fixture: true});
const plainStatus = await (await request(plain, 'EliGoogleSignIn')).json();
assert.equal(plainStatus.available, false);
assert.match(plainStatus.reason, /HTTPS/);
await request(plain, 'Oidc/authorizationData', {}, 403);
await request(plain, 'Oidc/authorizationData', {'X-Forwarded-Proto': 'https'}, 403);
await request(plain, 'App/user', basic('**oidc', randomUUID()), 401);
await request(offline, 'Oidc/authorizationData', {}, 403);
await request(offline, 'App/user', admin);
await request(local, 'App/user', basic('**oidc', randomUUID()), 401);

async function login(identity, expected) {
    const start = await request(local, 'Oidc/authorizationData');
    const cookie = start.headers.getSetCookie().map(value => value.split(';')[0]).join('; ');
    const auth = await start.json();
    assert.deepEqual(auth.scopes, ['openid', 'email', 'profile']);
    assert.equal(auth.codeChallengeMethod, 'S256');
    assert.equal(auth.redirectUri, 'http://127.0.0.1:8405/oauth-callback.php');
    const state = randomUUID();
    const nonce = randomUUID();
    const authorization = new URL(auth.endpoint);
    authorization.search = new URLSearchParams({client_id: auth.clientId, redirect_uri: auth.redirectUri,
        response_type: 'code', scope: auth.scopes.join(' '), state, nonce, code_challenge: auth.codeChallenge,
        code_challenge_method: auth.codeChallengeMethod, fixture_identity: identity});
    const issued = await fetch(authorization, {redirect: 'manual'});
    assert.equal(issued.status, 302);
    const callback = new URL(issued.headers.get('location'));
    assert.equal(callback.searchParams.get('state'), state);
    assert.equal((await fetch(callback)).status, 200);
    const response = await request(local, 'App/user', {
        ...basic('**oidc', callback.searchParams.get('code')),
        'Espo-Authorization-By-Token': 'false', 'Espo-Authorization-Create-Token-Secret': 'true',
        'X-Oidc-Authorization-Nonce': nonce, Cookie: cookie,
    }, expected ? 200 : 401);
    if (!expected) {
        const body = await response.text();
        assert.doesNotMatch(body, /token|example\.invalid/i);
        await request(local, 'App/user', {Cookie: cookie}, 401);
        return;
    }
    const data = await response.json();
    assert.equal(data.user.id, expected.id);
    assert.equal(data.user.type, expected.type);
    assert.ok(data.token);
    const session = {...basic(data.user.userName, data.token), 'Espo-Authorization-By-Token': 'true',
        Cookie: [cookie, ...response.headers.getSetCookie().map(value => value.split(';')[0])].join('; ')};
    if (identity === 'eli') await request(local, 'EliGoogleSignIn/admin', session, 403);
    else assert.equal((await (await request(local, 'EliGoogleSignIn/admin', session)).json()).allowlistCount, 2);
    const logout = await fetch(local + 'App/destroyAuthToken', {method: 'POST',
        headers: {...session, 'Content-Type': 'application/json'}, body: JSON.stringify({token: data.token})});
    assert.equal(logout.status, 200);
    assert.equal(logout.headers.get('X-Logout-Redirect-Url'), null);
    await request(local, 'App/user', session, 401);
}

await login('eli', passwordEli);
await login('joseph', passwordAdmin);
await login('unknown');
await login('unverified');
await login('issuer');
assert.equal(await total(), users, 'Neither allowed nor denied attempts may create users.');
console.log('Google native OIDC exchange, verified allowlist, existing user roles, no provisioning, HTTP gate and break-glass passed.');
