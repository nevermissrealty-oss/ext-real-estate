// Connect to a disposable Chromium profile using a loopback debugging port.
let username = 'eli.fixture';
let password = process.env.ELI_APPROVER_PASSWORD;
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8315);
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-blockers') + '/';
mkdirSync(out, {recursive: true});
const q = selector => JSON.stringify(selector);
const exists = selector => `!!document.querySelector(${q(selector)})`;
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
const adminPassword = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(adminPassword);
const shot = async label => {
    const result = await cdp('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false});
    writeFileSync(out + label + '.png', Buffer.from(result.data, 'base64'));
};
await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 900, deviceScaleFactor: 1, mobile: false});
await cdp('Storage.clearDataForOrigin', {origin: new URL(url).origin, storageTypes: 'all'});
const {user: eli} = await api('App/user');
const {user: admin} = await api('App/user', undefined, 'admin', adminPassword);
let checks = 0;
for (const [label, offset] of [['past', -1], ['current', 0], ['future', 1]]) {
    const now = new Date();
    const date = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset, 15)).toISOString().slice(0, 10);
    const name = 'FAKE Calendar ' + label + ' team meeting';
    const meeting = await api('Meeting', {
        name, status: offset < 0 ? 'Held' : 'Planned',
        dateStart: date + ' 16:00:00', dateEnd: date + ' 17:00:00',
        assignedUserId: admin.id, teamsIds: [eli.defaultTeamId],
    }, 'admin', adminPassword);
    const query = new URLSearchParams({from: date + ' 00:00:00', to: date + ' 23:59:59'});
    const native = await api('Activities?scopeList=Meeting&' + query);
    assert.ok(!native.some(row => row.id === meeting.id), 'Personal calendar omits a team meeting owned by another user.');
    assert.equal((await api('Meeting/' + meeting.id)).id, meeting.id);
    const extra = await api('EliWorkspace/calendar-meetings?' + query);
    assert.ok(extra.some(row => row.id === meeting.id));
    checks += 3;
    for (const [view, mode] of [['month', 'month'], ['week', 'agendaWeek'], ['day', 'agendaDay']]) {
        await open('#Calendar/show/mode=' + mode + '&date=' + date);
        await expect(`[...document.querySelectorAll('.fc-event')].some(event => event.innerText.includes(${q(name)}))`);
        await shot('calendar-' + label + '-' + view);
        checks++;
    }
}
await cdp('Storage.clearDataForOrigin', {origin: new URL(url).origin, storageTypes: 'all'});
username = 'admin';
password = adminPassword;
for (const [route, kind] of [['Lead', 'leads'], ['Contact', 'contacts'], ['RealEstateProperty', 'properties']]) {
    await open('#' + route);
    const action = `#main a[href="#EliSpreadsheetImport/spreadsheetImport/kind=${kind}"]`;
    await expect(exists(action));
    await evaluate(`document.querySelector(${q(action)}).click()`);
    await expect(`document.querySelector('.import-kind')?.value === ${q(kind)} && !document.querySelector('.import-upload').hidden`);
    await shot('import-' + kind);
    checks++;
}
console.log(`PASS: ${checks} Calendar and importer checks.`);
socket.close();
