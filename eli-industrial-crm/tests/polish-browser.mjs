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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-polish') + '/';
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
const adminPassword = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(adminPassword);
const old = await api('App/user');
const owned = {assignedUserId: old.user.id, teamsIds: [old.user.defaultTeamId]};
await api('EliWorkspace/seed', {}, 'admin', adminPassword);
const run = Date.now().toString(36);
const title = 'FAKE Toolbar ' + run;
const located = await api('RealEstateProperty', {...owned, name: title, type: 'Warehouse', addressCity: 'Edison',
    status: 'Available', eliOffering: 'Lease', eliAvailableSf: 66360, eliAskingRent: 14, eliRentBasis: 'USD/SF/year',
    eliLatitude: 40.4321, eliLongitude: -74.3344});
await api('RealEstateProperty', {...owned, name: title + ' Unpinned', type: 'Warehouse', addressCity: 'Edison',
    status: 'Available', eliOffering: 'Lease', eliAvailableSf: 66360});
const requirement = await api('RealEstateRequest', {...owned, name: title, eliTransaction: 'Lease', eliTowns: 'Edison'});
const email = `warehouse-operations-long-address-${run}@example.invalid`;
await api('Contact', {...owned, lastName: 'FAKE Viewport ' + run, emailAddress: email});
const taskName = 'FAKE Team due ' + run;
const dueTask = await api('Task', {...owned, name: taskName, status: 'Not Started', dateEndDate: '2020-01-01'});
const timedTask = await api('Task', {...owned, name: 'FAKE Timed due ' + run, status: 'Started', dateEnd: '2020-01-01 12:00:00'});
const futureTask = await api('Task', {...owned, name: 'FAKE Future ' + run, status: 'Not Started', dateEndDate: '2099-01-01'});
const completedTask = await api('Task', {...owned, name: 'FAKE Completed ' + run, status: 'Completed', dateEndDate: '2020-01-01'});
const {user: admin} = await api('App/user', undefined, 'admin', adminPassword);
const otherTask = await api('Task', {...owned, assignedUserId: admin.id, name: 'FAKE Other user ' + run,
    status: 'Not Started', dateEndDate: '2020-01-01'}, 'admin', adminPassword);
const snap = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
const has = text => `document.querySelector('#main')?.innerText.includes(${q(text)})`;
await cdp('Storage.clearDataForOrigin', {origin: new URL(url).origin, storageTypes: 'all'});
const dueList = await api('Task?primaryFilter=eliMyDue&maxSize=200');
const dueIds = new Set(dueList.list.map(row => row.id));
assert.ok(dueIds.has(dueTask.id) && dueIds.has(timedTask.id));
assert.ok([futureTask, completedTask, otherTask].every(task => !dueIds.has(task.id)));
await open('#Home/dashboard');
const dueTile = '.eli-today-metrics a[href="#Task/list/primaryFilter=eliMyDue"]';
await expect(exists(dueTile));
await evaluate(`document.querySelector(${q(dueTile)}).click()`);
await expect("location.hash === '#Task/list/primaryFilter=eliMyDue'");
await expect(`${has('My tasks due or overdue')} && ${has(taskName)}`);
assert.ok(await evaluate(`${has(timedTask.name)} && !${has(futureTask.name)} && !${has(completedTask.name)} && !${has(otherTask.name)}`));
console.log('PASS: Home due tile opens the native Tasks list, filtered by due date, status, and signed-in user.');
for (const [size, width, height] of [['desktop', 1440, 900], ['390px', 390, 844]]) {
    await cdp('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
    for (const scope of ['RealEstateRequest', 'RealEstateProperty']) {
        await open('#' + scope + '/create');
        await expect(exists('#main [data-action=save]'));
        await evaluate("document.querySelector('#main [data-action=save]').click()");
        await expect("!!document.querySelector('#main .has-error, #main .validation-message')");
        await snap('required-' + scope + '-' + size);
    }
    await open('#EliAssistant');
    await expect(exists('button[aria-label=Ask]'));
    await snap('ask-' + size);
    await open('#EliWorkspace/match/id=' + requirement.id);
    await expect(has('66,360 SF available'));
    await snap('matcher-' + size);
    await open('#EliReports');
    await expect(exists('[data-workspace-panel=reports] input[type=search]'));
    await type('[data-workspace-panel=reports] input[type=search]', title);
    await expect(`[...document.querySelectorAll('[data-workspace-panel=reports] select option')].some(o => o.value === ${q(located.id)})`);
    await evaluate(`[...document.querySelectorAll('[data-workspace-panel=reports] select')].find(select =>
        [...select.options].some(option => option.value === ${q(located.id)})).value = ${q(located.id)}`);
    await click('Preview report');
    await expect(has('66,360 SF'));
    await expect(has('$14.00/SF/yr'));
    await snap('reports-' + size);
    await open('#RealEstateProperty');
    await expect(exists('.ei-row'));
    const stats = await evaluate(`(() => {
        const list = document.querySelector('.ei-rows').getBoundingClientRect();
        return [...document.querySelectorAll('.ei-row')].filter(row => {
            const r = row.getBoundingClientRect(); return r.top >= list.top && r.bottom <= Math.min(innerHeight, list.bottom);
        }).length;
    })()`);
    console.log(size + ' unfiltered fully visible Properties rows: ' + stats);
    await snap('properties-' + size);
    await type('.ei-search', title);
    await expect("document.querySelectorAll('.ei-row').length === 2");
    assert.equal(await evaluate("[...document.querySelectorAll('.ei-row')].filter(r => r.innerText.includes('Place pin')).length"), 1);
    assert.ok(await evaluate("[...document.querySelectorAll('.ei-row')].every(row => row.scrollWidth <= row.clientWidth + 1)"));
    await snap('pin-actions-' + size);
    await open('#Contact');
    await expect(exists('#main input.text-filter'));
    await type('input.text-filter', 'FAKE Viewport ' + run);
    await evaluate("document.querySelector('input.text-filter').focus()");
    await cdp('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
    await cdp('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
    const emailLink = `document.querySelector('#main [title=${q(email)}]')`;
    await expect(`!!${emailLink}`);
    assert.equal(await evaluate(`getComputedStyle(${emailLink}).whiteSpace`), 'nowrap');
    await snap('contacts-' + size);
    await type('input.text-filter', 'nonexistent-query-' + run);
    await evaluate("document.querySelector('input.text-filter').focus()");
    await cdp('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
    await cdp('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
    await expect(has('No results for this query'));
    await snap('no-results-' + size);
}

await cdp('Storage.clearDataForOrigin', {origin: new URL(url).origin, storageTypes: 'all'});
username = 'admin';
password = adminPassword;
for (const [size, width, height] of [['desktop', 1440, 900], ['390px', 390, 844]]) {
    await cdp('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
    await open('#Opportunity');
    await expect(exists('.ep-columns'));
    assert.equal(await evaluate("document.querySelector('.ep-board')?.innerText.includes('Amount not entered')"), false);
    await snap('pipeline-' + size);
    await open('#Home/dashboard');
    await expect(`${has('My tasks due')} && ${has('Team overdue')} && ${has(taskName)}`);
    const row = `[...document.querySelectorAll('.eli-today-section p')].find(row => row.textContent.includes(${q(taskName)}))`;
    if (size === 'desktop') {
        const badge = await evaluate("parseInt(document.querySelector('.eli-home-alert-badge').textContent, 10)");
        await evaluate(`(${row}).querySelector('button').click()`);
        await expect(`parseInt(document.querySelector('.eli-home-alert-badge').textContent, 10) === ${badge - 1}`);
        await open('#Home/dashboard');
    }
    await expect(`(${row})?.textContent.includes('Acknowledged by')`);
    await evaluate(`(${row}).scrollIntoView({block:'center'})`);
    await snap('home-alerts-' + size);
}
console.log('PASS: required fields, wording, matcher SF, report search/units, Properties, Contacts, pipeline and Home at both viewports.');
socket.close();
