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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-property-jumpbar') + '/';
mkdirSync(out, {recursive: true});
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const q = selector => JSON.stringify(selector);
const exists = selector => `!!document.querySelector(${q(selector)})`;
const type = (selector, value) => evaluate(`(() => { const node = document.querySelector(${q(selector)});
    node.value = ${q(value)}; node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', {bubbles: true})); })()`);
const click = (label, selector = 'button') => evaluate(`[...document.querySelectorAll(${q(selector)})]
    .find(node => node.textContent.trim() === ${q(label)}).click()`);
const api = async (route, body) => {
    const endpoint = url + 'api/v1/' + route;
    const response = await fetch(endpoint, {method: body ? 'POST' : 'GET', body: JSON.stringify(body),
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'), 'Content-Type': 'application/json'}});
    assert.equal(response.status, 200, route + ' ' + response.headers.get('X-Status-Reason'));
    return response.json();
};
const picks = async (scope, name) => (await api('EliWorkspace/choices?scope=' + scope)).find(record => record.name === name).id;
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
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture.');
const idInfo = await api('App/user');
const name = 'FAKE UI Refresh ' + Date.now();
const property = await api('RealEstateProperty', {name, addressStreet: name, addressCity: 'Eli Demo Town',
    type: 'Warehouse', status: 'Available', eliOffering: 'Lease', eliAvailableSf: 10000,
    assignedUserId: idInfo.user.id, teamsIds: [idInfo.user.defaultTeamId]});
await open('#EliReports');
await expect("[...document.querySelectorAll('select')].some(x => [...x.options].some(o=>o.value==='missing'))");
await evaluate("(()=>{let s=[...document.querySelectorAll('select')].find(x=>[...x.options].some(o=>o.value==='missing')); s.value='missing'; s.dispatchEvent(new Event('change',{bubbles:true}));})()");
await click('Preview report');
const row = `Array.from(document.querySelectorAll('.eli-report-preview tbody tr')).some(x => x.innerText.includes(${q(name)}) && /docks/i.test(x.innerText))`;
await expect(row);
const response = await fetch(url + 'api/v1/RealEstateProperty/' + property.id, {method: 'PUT',
    headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'), 'Content-Type': 'application/json'},
    body: JSON.stringify({eliDocks: 4})});
assert.equal(response.status, 200);
assert.equal(await evaluate(row), true, 'Displayed report stays at its last preview before refresh');
await click('Refresh report');
await expect(`!(${row}) && !!document.querySelector('.eli-report-preview tbody')`);
console.log('PASS: report refresh re-fetches current data after an external edit.');
socket.close();
