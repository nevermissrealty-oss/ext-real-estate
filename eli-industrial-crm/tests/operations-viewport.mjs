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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-operations-viewport') + '/';
mkdirSync(out, {recursive: true});
const q = selector => JSON.stringify(selector);
const exists = selector => `!!document.querySelector(${q(selector)})`;
const type = (selector, value) => evaluate(`(() => { const node = document.querySelector(${q(selector)});
    node.value = ${q(value)}; node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', {bubbles: true})); })()`);
const click = (label, selector = 'button') => evaluate(`[...document.querySelectorAll(${q(selector)})]
    .find(node => node.textContent.trim() === ${q(label)}).click()`);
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
const token = process.env.ELI_TEST_SEARCH_TOKEN;
assert.match(token, /^SyntheticSearch\d+$/);
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const fixturePort = Number(process.env.ELI_TASK_SETUP_PORT);
assert.ok(fixturePort > 1024 && fixturePort < 65536);
const fixtureApi = async (path, body) => {
    const response = await fetch(`http://127.0.0.1:${fixturePort}/api/v1/${path}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'),
            'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, path);
    return response.json();
};
const {user} = await fixtureApi('App/user');
const taskName = 'Synthetic browser acknowledgement ' + Date.now();
await fixtureApi('Task', {name: taskName, assignedUserId: user.id, teamsIds: [user.defaultTeamId],
    status: 'Not Started', dateEndDate: '2020-01-02'});
const viewport = async (width, height) => {
    await cdp('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
};
const shot = async name => {
    const result = await cdp('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false});
    writeFileSync(out + name + '.png', Buffer.from(result.data, 'base64'));
};
const includes = text => `document.querySelector('#main')?.innerText.includes(${q(text)})`;
const setSearch = async (selector, value) => {
    await expect(exists(selector));
    await type(selector, value);
    await evaluate(`document.querySelector(${q(selector)}).focus()`);
    await cdp('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
    await cdp('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13});
};
for (const [label, width, height] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
    await viewport(width, height);
    await open('#RealEstateRequest');
    await expect(includes('Synthetic viewport requirement'));
    const metrics = await evaluate(`(() => {
        const rows = [...document.querySelectorAll('.list[data-scope="RealEstateRequest"] tbody tr[data-id]')];
        return {
            rendered: rows.length,
            visible: rows.filter(row => { const r = row.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }).length,
            wrap: rows.some(row => [...row.querySelectorAll('td')].some(cell => getComputedStyle(cell).whiteSpace !== 'nowrap')),
            overflow: document.documentElement.scrollWidth - innerWidth,
            tableOverflow: (() => {const list = document.querySelector('.list[data-scope="RealEstateRequest"]'); return list.scrollWidth - list.clientWidth;})(),
        };
    })()`);
    console.log(label, width, height, JSON.stringify(metrics));
    await shot('requirements-' + label);
    assert.equal(metrics.wrap, false);
    assert.ok(metrics.overflow <= 0 && metrics.tableOverflow <= 1);
    if (label === 'desktop') assert.ok(metrics.visible >= 11);
    await open('#EliReports');
    await expect(includes('Preview report'));
    await type('[data-workspace-panel=reports] select', 'missing');
    await click('Preview report');
    await expect(includes('Review before sharing'));
    await shot('reports-' + label);
    await open('#Home/dashboard');
    const taskRow = `[...document.querySelectorAll('.eli-today-section p')].find(row => row.textContent.includes(${q(taskName)}))`;
    await expect(`Boolean(${taskRow})`);
    if (label === 'desktop') {
        await evaluate(`(${taskRow}).querySelector('button').click()`);
        await expect(`(${taskRow})?.textContent.includes('Acknowledged by')`);
        await open('#Home/dashboard');
    }
    await expect(`(${taskRow})?.textContent.includes('Acknowledged by')`);
    await shot('home-acknowledged-' + label);
    await open('#RealEstateProperty');
    await expect("document.querySelector('.ei-tabs') || [...document.querySelectorAll('button')].some(b => b.textContent.startsWith('Lease Expiration'))");
    await evaluate("[...document.querySelectorAll('button')].find(b => b.textContent.startsWith('Lease Expiration')).click()");
    await expect("document.querySelector('.eli-lease-expiration')?.innerText.includes('Acknowledged by')");
    await shot('lease-acknowledged-' + label);
    await open('#Contact');
    await setSearch('input.text-filter', token);
    await expect(includes(token + ' Visible'));
    assert.equal(await evaluate(includes(token + ' (Example)')), false);
    assert.equal(await evaluate(includes(token + ' Registered')), false);
    await shot('native-contacts-' + label);
    if (label === 'mobile' && !await evaluate("!!document.querySelector('input.global-search-input')?.getClientRects().length")) {
        await evaluate("document.querySelector('[data-action=globalSearch], .global-search-button, [data-action=search]')?.click()");
    }
    await setSearch('input.global-search-input', token);
    await expect(`[...document.querySelectorAll('a')].some(a => a.textContent.includes(${q(token + ' Visible')}) && a.closest('.global-search-panel-container'))`);
    const searchPanel = await evaluate(`[...document.querySelectorAll('.global-search-panel-container')].map(el => el.innerText).join(' ')`);
    assert.ok(!searchPanel.includes(token + ' (Example)') && !searchPanel.includes(token + ' Registered'));
    await shot('global-search-' + label);
}
console.log('PASS: two real browser viewports.');
socket.close();
