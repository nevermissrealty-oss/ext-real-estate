// End-to-end record email checks for the disposable loopback fixture.
let username = 'eli.fixture';
let password = process.env.ELI_APPROVER_PASSWORD;
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8380);
if (!Number.isInteger(port) || port < 1024 || port > 65535) throw new Error('Invalid fixture HTTP port.');
const url = `http://127.0.0.1:${port}/`;
if (!password) throw new Error('Set ELI_APPROVER_PASSWORD for the synthetic approver.');
const debugPort = Number(process.env.ELI_CDP_PORT ?? 9339);
const target = await fetch(`http://127.0.0.1:${debugPort}/json/list`).then(r => r.json());
const socket = new WebSocket(target.find(tab => tab.type === 'page').webSocketDebuggerUrl);
await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve, {once: true});
    socket.addEventListener('error', reject, {once: true});
});
let id = 0;
const waiting = new Map();
socket.addEventListener('message', event => {
    const data = JSON.parse(event.data);
    if (!waiting.has(data.id)) return;
    const {resolve, reject} = waiting.get(data.id);
    waiting.delete(data.id);
    data.error ? reject(new Error(data.error.message)) : resolve(data.result);
});
function cdp(method, params = {}) {
    return new Promise((resolve, reject) => {
        const request = ++id;
        waiting.set(request, {resolve, reject});
        socket.send(JSON.stringify({id: request, method, params}));
    });
}
async function evaluate(expression) {
    const result = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description ?? expression);
    return result.result.value;
}
async function expect(expression) {
    for (let i = 0; i < 60; i++) {
        if (await evaluate(expression)) return;
        await new Promise(resolve => setTimeout(resolve, 500));
    }
    throw new Error(`Timed out: ${expression}; page: ${await evaluate('document.body?.innerText.slice(-900)')}`);
}
const {writeFileSync, mkdirSync} = await import('node:fs');
const assert = (await import('node:assert/strict')).default;
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-record-email-screens') + '/';
mkdirSync(out, {recursive: true});
const q = selector => JSON.stringify(selector);
const exists = selector => `!!document.querySelector(${q(selector)})`;
const type = (selector, value) => evaluate(`(() => { const node = document.querySelector(${q(selector)});
    node.value = ${q(value)}; node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', {bubbles: true})); })()`);
const click = (label, selector = 'button') => evaluate(`[...document.querySelectorAll(${q(selector)})]
    .find(node => node.textContent.trim() === ${q(label)}).click()`);
const api = async (route, body, account = username, secret = password) => {
    const endpoint = url + 'api/v1/' + route;
    const response = await fetch(endpoint, {method: body ? 'POST' : 'GET', body: JSON.stringify(body),
        headers: {'Espo-Authorization': Buffer.from(account + ':' + secret).toString('base64'), 'Content-Type': 'application/json'}});
    assert.equal(response.status, 200, route + ' ' + response.headers.get('X-Status-Reason'));
    return response.json();
};
async function open(hash) {
    const before = await evaluate('performance.timeOrigin');
    await cdp('Page.navigate', {url: url + '?qa=' + Date.now() + hash});
    await expect(`performance.timeOrigin !== ${before}`);
    await expect("document.querySelector('input[type=password]') || document.querySelector('#navbar')");
    if (await evaluate("!!document.querySelector('input[type=password]')")) {
        await evaluate(`(() => {
            const pass = document.querySelector('input[type=password]');
            const form = pass.closest('form');
            form.querySelector('input:not([type=password])').value = ${JSON.stringify(username)};
            pass.value = ${JSON.stringify(password)};
            form.querySelector('button[type=submit], input[type=submit]').click();
        })()`);
        await expect(exists('#navbar'));
        await evaluate('location.hash = ' + q(hash));
    }
    await expect('location.hash === ' + q(hash));
}
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const {execFileSync} = await import('node:child_process');
const {fileURLToPath} = await import('node:url');
const {user} = await api('App/user');
const owned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const token = Date.now();
const to = 'mail-recipient-' + token + '@example.invalid';
const contact = await api('Contact', {...owned, firstName: 'FAKE', lastName: 'Mail ' + token, emailAddress: to});
const property = await api('RealEstateProperty', {...owned, name: 'FAKE Mail ' + token,
    addressStreet: token + ' Mail Road', addressCity: 'Edison', addressState: 'NJ',
    type: 'Warehouse', eliOffering: 'Lease', status: 'Available'});
const opportunity = await api('Opportunity', {...owned, name: 'FAKE Mail ' + token,
    eliPipeline: 'Tenant & Buyer Representation', eliStage: 'New leads', propertyId: property.id, contactsIds: [contact.id]});
async function request(path, {body, expected = 200, actor = username, secret = password, origin = url} = {}) {
    const response = await fetch(origin + 'api/v1/' + path, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from(actor + ':' + secret).toString('base64'), 'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, path + ' ' + response.headers.get('X-Status-Reason'));
    return response.ok ? response.json() : null;
}
const path = (scope, id) => 'EliRecordMail/page?scope=' + scope + '&id=' + id;
const stage = (body, expected) => request('EliRecordMail/stage', {body, expected});
const simulate = (body, expected, origin) => request('EliRecordMail/simulate', {body, expected, origin});
const payload = {scope: 'Contact', id: contact.id, provider: 'gmail', recipient: to, subject: 'FAKE email draft',
    body: 'Synthetic property details.', requestKey: crypto.randomUUID(), attachments: [
        {name: 'details.txt', content: Buffer.from('FAKE attachment').toString('base64')},
    ]};
const draft = await stage(payload);
assert.equal(draft.status, 'Pending review');
assert.equal((await stage(payload)).id, draft.id);
await stage({...payload, body: 'Changed on retry'}, 409);
await stage({...payload, requestKey: crypto.randomUUID(), attachments: [{name: 'run.html', content: 'aGVsbG8='}]}, 400);
await stage({...payload, requestKey: crypto.randomUUID(), provider: 'send-email'}, 400);
await stage({...payload, requestKey: crypto.randomUUID(), from: 'not-eli@example.invalid'}, 400);
await simulate({id: draft.id, revision: draft.revision}, 409);
await request('EliRecordMail/send', {body: {id: draft.id}, expected: 404});
await request('EliRecordMail/access', {actor: 'broker.fixture', secret: process.env.ELI_BROKER_PASSWORD, expected: 403});
await request(path('Contact', contact.id), {actor: 'broker.fixture', secret: process.env.ELI_BROKER_PASSWORD, expected: 403});
await request('EliRecordMail/attachment?id=' + draft.id + '&index=0',
    {actor: 'broker.fixture', secret: process.env.ELI_BROKER_PASSWORD, expected: 403});
const file = await request('EliRecordMail/attachment?id=' + draft.id + '&index=0');
assert.equal(Buffer.from(file.content, 'base64').toString(), 'FAKE attachment');
const approval = await api('EliWorkspace/decision', {id: draft.id, revision: draft.revision, decision: 'Approve'});
assert.equal(approval.status, 'Approved (dry run)');
assert.equal((await request(path('Contact', contact.id))).timeline[0].status, 'Approved (dry run)');
await simulate({id: draft.id, revision: draft.revision + 1}, 409);
await simulate({id: draft.id, revision: draft.revision}, 403, 'http://127.0.0.1:8383/');
const receipt = await simulate({id: draft.id, revision: draft.revision});
assert.deepEqual(await simulate({id: draft.id, revision: draft.revision}), receipt);
const reply = await stage({...payload, requestKey: crypto.randomUUID(), replyTo: draft.id, subject: 'Re: FAKE email draft', attachments: []});
await stage({...payload, requestKey: crypto.randomUUID(), replyTo: draft.id, scope: 'Opportunity', id: opportunity.id}, 400);
const timeline = (await request(path('Contact', contact.id))).timeline;
assert.equal(timeline.find(row => row.id === reply.id).thread, timeline.find(row => row.id === draft.id).thread);
assert.match(timeline.find(row => row.id === draft.id).status, /no email sent/);
await request('EliWorkspace/decision', {body: {id: draft.id, revision: draft.revision, decision: 'Edit',
    subject: 'Cannot edit a delivered revision', body: 'FAKE'}, expected: 409});
const outlook = await stage({...payload, requestKey: crypto.randomUUID(), provider: 'outlook', scope: 'Opportunity', id: opportunity.id});
await api('EliWorkspace/decision', {id: outlook.id, revision: outlook.revision, decision: 'Approve'});
assert.equal((await simulate({id: outlook.id, revision: outlook.revision})).simulated, true);
await stage({...payload, requestKey: crypto.randomUUID(), provider: 'outlook', scope: 'RealEstateProperty', id: property.id});

const seed = status => execFileSync(process.env.ELI_TEST_PHP,
    [fileURLToPath(new URL('./record-mail-intake-seed.php', import.meta.url)), process.env.ELI_FIXTURE_SITE, property.id, status]);
seed('pending');
assert.deepEqual((await request(path('RealEstateProperty', property.id))).received, []);
seed('approved');
assert.equal((await request(path('RealEstateProperty', property.id))).received[0].subject, 'FAKE Allowlisted intake');
assert.equal((await request(path('Opportunity', opportunity.id))).received[0].subject, 'FAKE Allowlisted intake');
assert.equal((await request(path('Contact', contact.id))).received.length, 0);
const inbound = (await request(path('RealEstateProperty', property.id))).received[0];
const inboundReply = await stage({...payload, requestKey: crypto.randomUUID(), replyTo: inbound.replyKey,
    scope: 'RealEstateProperty', id: property.id, provider: 'outlook', recipient: inbound.from, attachments: []});
assert.equal((await request(path('RealEstateProperty', property.id))).timeline.find(row => row.id === inboundReply.id).thread, inbound.thread);
await stage({...payload, requestKey: crypto.randomUUID(), replyTo: inbound.replyKey,
    scope: 'RealEstateProperty', id: property.id, provider: 'outlook', recipient: to}, 400);
assert.equal((await request('Email?maxSize=1', {actor: 'admin', secret: process.env.ELI_FIXTURE_PASSWORD})).list.length, 0);
assert.ok((await request('EliWorkspace/queue')).every(item => item.status !== 'Sent'));
console.log('PASS: Gmail and Outlook draft simulation, approval, retries, attachments, thread ACL and allowlisted intake projection.');

const screenshot = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false});
for (const [scope, id] of [['Contact', contact.id], ['Opportunity', opportunity.id], ['RealEstateProperty', property.id]]) {
    await open('#' + scope + '/view/' + id);
    await expect(exists('.eli-record-email-shortcut a'));
    await click('Compose email', '.eli-record-email-shortcut a');
    await expect(exists('.eli-record-email form'));
}
await type('.eli-record-email form label:first-of-type select', 'outlook');
await type('.eli-record-email form input[type=email]', to);
await type('.eli-record-email form input[type=text]', 'FAKE browser compose');
await type('.eli-record-email form textarea', 'FAKE browser draft.');
await screenshot('eli-desktop-compose');
await click('Submit for approval', '.eli-record-email form button');
await expect(exists('[data-role=email-status] a'));
await click('Open Approval Queue draft', '[data-role=email-status] a');
await expect(exists('.eli-draft-card'));
await click('Approve dry run', '.eli-draft-card button');
await expect("document.querySelector('.eli-draft-card')?.innerText.includes('Approved (dry run)')");
await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
await screenshot('eli-390-approval');
await click('Open record email timeline', '.eli-draft-card a');
await expect(exists('.eli-mail-entry'));
assert.equal(await evaluate('innerWidth'), 390);
assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'));
await screenshot('eli-390-compose');
await evaluate("document.querySelector('.eli-mail-thread').scrollIntoView({block:'start'})");
await screenshot('eli-390-timeline');
console.log('PASS: Eli opened compose from Contact, Opportunity, and Property, submitted and approved a browser draft, and captured 390px evidence.');
socket.close();
