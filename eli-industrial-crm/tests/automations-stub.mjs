// End-to-end Automations checks for the disposable loopback fixture.
let username = 'admin';
let password = process.env.ELI_FIXTURE_PASSWORD;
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-automations-screens') + '/';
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
    return response.ok ? response.json() : null;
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
const route = 'EliAutomations/';
async function request(path, {body, actor = 'admin', expected = 200, server = url, method} = {}) {
    const secret = actor === 'admin' ? process.env.ELI_FIXTURE_PASSWORD : process.env.ELI_APPROVER_PASSWORD;
    const response = await fetch(server + 'api/v1/' + path, {method: method || (body ? 'POST' : 'GET'),
        headers: {'Espo-Authorization': Buffer.from(actor + ':' + secret).toString('base64'),
            'Content-Type': 'application/json'}, body: body && JSON.stringify(body)});
    assert.equal(response.status, expected, path + ' ' + response.headers.get('X-Status-Reason'));
    return response.ok ? response.json() : null;
}
const get = (action, settings) => request(route + action, settings);
const post = (action, body, expected = 200) => request(route + action, {body, expected});
const page = await get('page');
assert.equal(page.engine, 'stubbed');
assert.equal(page.killSwitch, false);
assert.deepEqual(page.workflows.map(row => row.key), ['missing-specs', 'stale-opportunity', 'follow-up']);
assert.ok(page.workflows.every(row => !row.enabled && row.lastRunAt === null));
assert.deepEqual((await get('audit')).events, []);
const guest = await fetch(url + 'api/v1/EliAutomations/page');
assert.ok([401, 403].includes(guest.status), 'Guest cannot read the page');
for (const action of ['access', 'page', 'audit']) await get(action, {actor: 'eli.fixture', expected: 403});
await get('toggle', {actor: 'eli.fixture', expected: 403, body: {key: 'missing-specs', enabled: false}});
await get('kill', {actor: 'eli.fixture', expected: 403, body: {}});
assert.deepEqual((await get('audit')).events, [], 'Non-admin attempts do not write into the admin ledger');
const workflow = page.workflows[0];
await post('toggle', {key: workflow.key, enabled: true}, 409);
await post('toggle', {key: 'send-email', enabled: true}, 400);
await post('toggle', {key: workflow.key, enabled: true, confirmation: workflow.confirmation, action: 'send-sms'}, 400);
await post('run', {key: workflow.key}, 409);
assert.ok((await get('page')).workflows.every(row => !row.enabled && row.lastRunAt === null));
const refused = (await get('audit')).events;
assert.deepEqual(refused.map(row => row.event), ['refused', 'refused', 'refused', 'refused']);
assert.equal(new Set(refused.map(row => row.sequence)).size, 4);

await cdp('Network.enable');
const browserRequests = [];
socket.addEventListener('message', event => {
    const data = JSON.parse(event.data);
    if (data.method === 'Network.requestWillBeSent') browserRequests.push(data.params.request.url);
});
const screenshot = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false});
await open('#EliConnectors');
await expect("document.querySelector('[data-role=automations-link]')?.hidden === false");
await click('Automations', 'a');
await expect(exists('.automation-list'));
await screenshot('joseph-desktop');
const row = '[data-workflow="missing-specs"]';
await click('Turn on', row + ' button');
await expect(exists('.automation-confirm'));
assert.equal(await evaluate("document.querySelector('.automation-confirm dl').textContent.includes('08:00 America/New_York')"), true);
await click('Cancel', '.automation-confirm button');
assert.equal((await get('audit')).events.length, refused.length);
await click('Turn on', row + ' button');
await click('Confirm on', '.automation-confirm button');
await expect("document.querySelector('[data-workflow=missing-specs] .automation-state')?.textContent === 'On for planning'");
assert.equal((await get('page')).workflows[0].lastRunAt, null);
await click('Turn off', row + ' button');
await expect("document.querySelector('[data-workflow=missing-specs] .automation-state')?.textContent === 'Off'");
await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
await evaluate('window.scrollTo(0, 0)');
assert.equal(await evaluate('innerWidth'), 390);
assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'));
await screenshot('joseph-390');
await click('Turn on', row + ' button');
await evaluate("document.querySelector('.automation-confirm').scrollIntoView({block:'center'})");
await screenshot('confirmation-390');
await click('Confirm on', '.automation-confirm button');
await expect("document.querySelector('[data-workflow=missing-specs] .automation-state')?.textContent === 'On for planning'");
await click('Activate kill switch');
await expect("document.querySelector('.automation-safety').innerText.includes('Active.')");
const killed = await get('page');
assert.equal(killed.killSwitch, true);
await screenshot('killed-390');
assert.ok(killed.workflows.every(item => !item.enabled && item.lastRunAt === null));
await post('toggle', {key: workflow.key, enabled: true, confirmation: workflow.confirmation}, 409);
await click('View audit log', 'a');
await expect(exists('.automation-list article'));
await screenshot('audit-390');
const audit = (await get('audit')).events;
assert.deepEqual(audit.map(row => row.event), ['refused', 'kill', 'on', 'off', 'on', ...refused.map(row => row.event)]);
assert.deepEqual(audit.slice(-refused.length), refused, 'Earlier audit rows are unchanged');
await request(route + 'audit', {method: 'DELETE', expected: 404});
assert.ok(browserRequests.every(requestUrl => !requestUrl.includes('127.0.0.1:8080') && !requestUrl.includes('activepieces')));

await cdp('Network.clearBrowserCookies');
await cdp('Storage.clearDataForOrigin', {origin: new URL(url).origin, storageTypes: 'all'});
username = 'eli.fixture';
password = process.env.ELI_APPROVER_PASSWORD;
await open('#EliConnectors');
await expect(exists('[data-role=automations-link]'));
assert.equal(await evaluate("document.querySelector('[data-role=automations-link]').hidden"), true);
await open('#EliConnectors/automations');
await expect("document.querySelector('[data-role=automation-status]')?.textContent.startsWith('403')");
assert.equal(await evaluate("document.querySelector('[data-role=automation-content]').children.length"), 0);
await screenshot('eli-denied-390');
console.log('PASS: Joseph-only page/API, three OFF plans, exact confirmation, cancel, OFF, persistent kill, refused send/run, append-only history and 390px.');
socket.close();
