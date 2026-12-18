// Connect to a disposable Chromium profile using a loopback debugging port.
const password = process.env.ELI_APPROVER_PASSWORD;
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-embarrassing-ui') + '/';
mkdirSync(out, {recursive: true});
const q = JSON.stringify;
const exists = selector => `!!document.querySelector(${q(selector)})`;
const api = async (route, body) => {
    const endpoint = url + 'api/v1/' + route;
    const response = await fetch(endpoint, {method: body ? 'POST' : 'GET', body: JSON.stringify(body),
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'), 'Content-Type': 'application/json'}});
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
            form.querySelector('input:not([type=password])').value = 'eli.fixture';
            pass.value = ${JSON.stringify(password)};
            form.querySelector('button[type=submit], input[type=submit]').click();
        })()`);
        await expect(exists('#navbar'));
        await evaluate('location.hash = ' + q(hash));
    }
    await expect('location.hash === ' + q(hash));
}
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const {user} = await api('App/user');
const owned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const run = Date.now().toString().slice(-6);
const requirement = await api('RealEstateRequest', {...owned, name: 'FAKE Review Inventory ' + run, type: 'Rent', eliTransaction: 'Lease',
    eliMinSf: 55000, eliMaxSf: 75000, eliClearHeight: 24, eliTowns: 'Edison'});
const make = (name, values) => api('RealEstateProperty', {...owned, name, status: 'Available',
    type: 'Warehouse', eliOffering: 'Lease', addressCity: 'Edison', ...values});
const latitude = 40.7832;
const longitude = -74.2893;
const fails = await make('FAKE Wide Warehouse ' + run, {eliAvailableSf: 150000, eliClearHeight: 30, eliLatitude: latitude, eliLongitude: longitude});
const passes = await make('FAKE Fitting Warehouse ' + run, {eliAvailableSf: 65000, eliClearHeight: 30});
const blanks = await make('FAKE Incomplete Warehouse ' + run, {eliAvailableSf: 65000});
assert.equal(fails.eliLatitude, latitude);
assert.equal(fails.eliLongitude, longitude);
let checked = 0;
for (const [property, outcome, evidence] of [[fails, 'Fails', /150000 SF.*55000 to 75000 SF/],
    [passes, 'Passes', /65000 SF.*55000 to 75000 SF/], [blanks, 'Cannot pass', /Clear height: Missing/i]]) {
    const {answer} = await api('EliWorkspace/assistant-ai', {
        question: `Why didn't ${property.name} match ${requirement.name}?`,
    });
    assert.match(answer.verdict, new RegExp('^' + outcome));
    const row = answer.matches[0] || answer.rejected[0];
    assert.equal(row.id, property.id);
    assert.match([...row.passed, ...row.failed, ...row.missing].join('\n'), evidence);
    checked += 3;
}
const task = await api('Task', {...owned, name: 'FAKE Alert needs review ' + run, status: 'Not Started', dateEndDate: '2020-01-01'});
const snap = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
const has = text => `document.querySelector('#main')?.innerText.includes(${q(text)})`;
const click = label => evaluate(`[...document.querySelectorAll('#main button')].find(b => b.textContent.trim() === ${q(label)}).click()`);
const speech = async supported => {
    const implementation = supported ? 'class { start() {} stop() { this.onend?.(); } }' : 'undefined';
    const source = `Object.defineProperty(window, 'SpeechRecognition', {value: ${implementation}, configurable: true});
        Object.defineProperty(window, 'webkitSpeechRecognition', {value: undefined, configurable: true});`;
    await open('#Task');
    await evaluate(`void (() => {${source}})()`);
    await evaluate("location.hash = '#EliQuickLog'");
    const mic = `[...document.querySelectorAll('.ql-language button')].find(b => b.textContent.includes('Dictate'))`;
    await expect(`(${mic})?.disabled === ${!supported} && !document.querySelector('.ql-language form').hidden`);
    if (!supported) await expect(has('Dictation needs'));
};
let afterCount;
for (const [label, width, height] of [['desktop', 1440, 900], ['390px', 390, 844]]) {
    await cdp('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
    await open('#RealEstateProperty/view/' + fails.id);
    await expect(has('Record Info'));
    await click('Record Info');
    await expect("!document.querySelector('[data-eli-section=\"Record Info\"] .panel-body')?.hidden");
    assert.equal(await evaluate(`document.querySelector('#main').innerText.includes('${latitude}') || document.querySelector('#main').innerText.includes('${longitude}')`), false);
    await evaluate(`document.querySelector('[data-eli-section="Record Info"]').scrollIntoView({block: 'center', behavior: 'instant'})`);
    await snap('coordinates-hidden-' + label);
    await click('Map');
    await expect(has('On map'));
    await expect(`(() => {
        const map = document.querySelector('.eli-detail-map .leaflet-container');
        const pin = map?.querySelector('.leaflet-marker-icon');
        if (!pin) return false;
        const a = map.getBoundingClientRect(), b = pin.getBoundingClientRect();
        return Math.abs(a.x + a.width/2 - b.x - b.width/2) < 10 &&
            Math.abs(a.y + a.height/2 - b.y - b.height/2) < 10;
    })()`);
    await evaluate(`document.querySelector('.eli-detail-map').scrollIntoView({block: 'center', behavior: 'instant'})`);
    await snap('map-centered-' + label);
    await open('#RealEstateProperty/view/' + blanks.id);
    await expect(has('Record Info'));
    await click('Map');
    await expect(has('Not on map yet'));
    assert.equal(await evaluate("!!document.querySelector('.eli-detail-map .leaflet-marker-icon')"), false);
    await evaluate(`document.querySelector('.eli-detail-map').scrollIntoView({block: 'center', behavior: 'instant'})`);
    await snap('map-unlocated-' + label);
    await open('#EliAssistant');
    await expect(exists('.eli-assist-prompt'));
    await evaluate(`(() => {
        document.querySelector('.eli-assist-prompt').value = ${q(`Why didn't ${fails.name} match ${requirement.name}?`)};
        document.querySelector('.eli-assist-send').click();
    })()`);
    await expect(has('Fails:'));
    await snap('matcher-verdict-' + label);
    await speech(true);
    await snap('mic-supported-' + label);
    await speech(false);
    await snap('mic-unsupported-' + label);
    await open('#Home/dashboard');
    await expect(has(task.name));
    const row = `[...document.querySelectorAll('.eli-today-section p')].find(p => p.textContent.includes(${q(task.name)}))`;
    if (label === 'desktop') {
        await expect(exists('.eli-home-alert-badge'));
        const current = await evaluate("parseInt(document.querySelector('.eli-home-alert-badge').textContent, 10)");
        assert.equal(current, 1, "Start with a fresh synthetic fixture for the alert count.");
        afterCount = current - 1;
        await snap('alert-before-desktop');
        await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: false});
        await snap('alert-before-390px');
        await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 900, deviceScaleFactor: 1, mobile: false});
        await evaluate(`(${row}).querySelector('button').click()`);
        await expect(has(afterCount + ' new task alert'));
        await open('#Home/dashboard');
    }
    await expect(has(afterCount + ' new task alert'));
    await expect(`(${row})?.textContent.includes('Acknowledged by')`);
    await snap('alert-acknowledged-' + label);
    checked += 7;
}
assert.equal((await api('Task/' + task.id)).status, 'Not Started');
console.log(`PASS: ${checked + 1} grouped diagnostic and viewport checks.`);
socket.close();
