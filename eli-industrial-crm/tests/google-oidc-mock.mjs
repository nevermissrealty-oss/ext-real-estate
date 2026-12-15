// Loopback-only synthetic provider. No credentials or keys are shared with Google.
import {createHash, generateKeyPairSync, randomUUID, sign} from 'node:crypto';
import {createServer} from 'node:http';

const {privateKey, publicKey} = generateKeyPairSync('rsa', {modulusLength: 2048});
const key = {...publicKey.export({format: 'jwk'}), kid: 'synthetic', alg: 'RS256', use: 'sig'};
const issuer = 'https://accounts.google.com';
const client = 'fixture-client.example.invalid';
const secret = 'synthetic-placeholder';
const cases = {
    eli: {email: 'eli@example.invalid', email_verified: true},
    joseph: {email: 'joseph@example.invalid', email_verified: true},
    unknown: {email: 'unknown@example.invalid', email_verified: true},
    unverified: {email: 'eli@example.invalid', email_verified: false},
    issuer: {email: 'eli@example.invalid', email_verified: true, iss: 'https://other.example.invalid'},
};
const codes = new Map();
let next = 'eli';

function json(res, status, body) {
    res.writeHead(status, {'Content-Type': 'application/json', 'Cache-Control': 'no-store'});
    res.end(JSON.stringify(body));
}

createServer(async (req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1:8409');
    if (url.pathname === '/jwks') return json(res, 200, {keys: [key]});
    if (url.pathname === '/fixture/identity' && req.method === 'POST' && Object.hasOwn(cases, url.searchParams.get('name'))) {
        next = url.searchParams.get('name');
        return json(res, 200, {});
    }
    if (url.pathname === '/authorize') {
        const p = url.searchParams;
        const redirect = new URL(p.get('redirect_uri'));
        if (p.get('client_id') !== client || p.get('response_type') !== 'code' ||
            p.get('scope') !== 'openid email profile' || p.get('code_challenge_method') !== 'S256' ||
            !p.get('code_challenge') || !p.get('state') || !p.get('nonce') ||
            redirect.origin !== 'http://127.0.0.1:8405' || redirect.pathname !== '/oauth-callback.php') {
            return json(res, 400, {error: 'invalid_request'});
        }
        const identity = p.get('fixture_identity') || next;
        next = 'eli';
        if (!Object.hasOwn(cases, identity)) return json(res, 400, {error: 'invalid_request'});
        const code = randomUUID();
        codes.set(code, {p, identity, time: Date.now()});
        redirect.searchParams.set('state', p.get('state'));
        redirect.searchParams.set('code', code);
        res.writeHead(302, {Location: redirect.href}).end();
        return;
    }
    if (url.pathname === '/token' && req.method === 'POST') {
        let body = '';
        for await (const chunk of req) body += chunk;
        const p = new URLSearchParams(body);
        const code = p.get('code');
        const grant = codes.get(code);
        codes.delete(code);
        const challenge = createHash('sha256').update(p.get('code_verifier') || '').digest('base64url');
        if (!grant || Date.now() - grant.time > 60_000 || challenge !== grant.p.get('code_challenge') ||
            p.get('grant_type') !== 'authorization_code' || p.get('client_id') !== client ||
            p.get('client_secret') !== secret || p.get('redirect_uri') !== grant.p.get('redirect_uri')) {
            return json(res, 400, {error: 'invalid_grant'});
        }
        const now = Math.floor(Date.now() / 1000);
        const payload = {iss: issuer, sub: 'fixture-' + grant.identity, aud: client, iat: now, exp: now + 60,
            nonce: grant.p.get('nonce'), ...cases[grant.identity]};
        const parts = [{alg: 'RS256', kid: key.kid}, payload]
            .map(data => Buffer.from(JSON.stringify(data)).toString('base64url')).join('.');
        const signature = sign('RSA-SHA256', Buffer.from(parts), privateKey).toString('base64url');
        return json(res, 200, {id_token: parts + '.' + signature, access_token: 'synthetic-unused'});
    }
    return json(res, 404, {error: 'not_found'});
}).listen(8409, '127.0.0.1');
