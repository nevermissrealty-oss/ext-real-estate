// End-to-end Hark checks for the disposable loopback fixture.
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-hark-screens') + '/';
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
const {user} = await api('App/user');
const owned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const tag = 'FAKE Hark ' + Date.now().toString(36);
const street = Date.now() + ' FAKE Test Court';
const company = await api('Account', {...owned, name: tag + ' Company'});
const contact = await api('Contact', {...owned, lastName: tag + ' Contact', accountId: company.id});
const property = await api('RealEstateProperty', {...owned, name: tag + ' Property', accountId: company.id,
    addressStreet: street, addressCity: 'Edison', addressState: 'NJ', status: 'Available',
    type: 'Warehouse', eliOffering: 'Lease', eliAvailableSf: 66000});
const requirement = await api('RealEstateRequest', {...owned, name: tag + ' Requirement', eliCompanyId: company.id,
    contactId: contact.id, propertyType: 'Warehouse', eliTransaction: 'Lease', eliTowns: 'All', eliMinSf: 10000});
const reload = '[data-action="fullRefresh"]';
const bodyContains = text => `document.body.innerText.includes(${q(text)})`;
const heading = `[...document.querySelectorAll(${q(reload)})].find(x => x.textContent.includes(${q(property.name)}))`;
const failures = [];
const capabilityProbes = new Set(['/api/v1/EliSpreadsheetImport', '/api/v1/EliLoopNet/access']);
await cdp('Network.enable');
socket.addEventListener('message', event => {
    const {method, params} = JSON.parse(event.data);
    if (method === 'Network.responseReceived' && params.response.status >= 400 && params.response.url.startsWith(url + 'api/')) {
        const path = new URL(params.response.url).pathname;
        if (params.response.status !== 403 || !capabilityProbes.has(path)) failures.push(`${params.response.status} ${path}`);
    }
});
await open('#RealEstateProperty/view/' + property.id);
await expect(bodyContains(street));
await expect(`Boolean(${heading})`);
await evaluate(`window.harkErrors = []; window.harkObserver = new MutationObserver(() => {
    for (const el of document.querySelectorAll('.notify-bar, .notification, .toast, .alert-danger')) {
        if (el.matches('.alert-danger,.error,.bg-danger') || el.querySelector('.alert-danger,.error,.bg-danger')) {
            if (el.innerText) window.harkErrors.push(el.innerText);
        }
    }
}); window.harkObserver.observe(document.body,{subtree:true,childList:true}); true`);
for (let i = 0; i < 3; i++) {
    await evaluate(`(${heading}).click()`);
    await expect(bodyContains(street));
    await new Promise(resolve => setTimeout(resolve, 500));
}
assert.deepEqual(await evaluate('window.harkErrors'), []);
assert.deepEqual(failures, [], 'Heading refresh produces no failed API calls');

await open('#EliWorkspace/matchProperty/id=' + property.id);
await expect(bodyContains(requirement.name));
for (const label of ['Matches', 'Near misses', 'Excluded']) await expect(bodyContains(label));
const card = `[...document.querySelectorAll('.eli-match-header')].find(x => x.innerText.includes(${q(requirement.name)}))`;
const create = `[...(${card}).querySelectorAll('button')].find(x => x.textContent.trim() === 'Create opportunity')`;
await evaluate(`(${create}).click()`);
await expect(bodyContains('New opportunity'));
await expect(`[...document.querySelectorAll('form dd')].some(x => x.textContent === ${q(property.name)})`);
await expect(`[...document.querySelectorAll('form dd')].some(x => x.textContent === ${q(requirement.name)})`);
await click('Cancel', 'form button');
assert.equal(await evaluate("!!document.querySelector('form dd')"), false, 'Cancel dismisses prefilled conversion');
await evaluate(`(${create}).click()`);
await expect(bodyContains('New opportunity'));
await click('Save opportunity', 'form button');
await expect(bodyContains('Open opportunity'));
const deal = await evaluate(`[...document.querySelectorAll('a')].find(x => x.textContent === 'Open opportunity').hash.split('/').pop()`);
await open('#EliWorkspace/matchProperty/id=' + property.id);
await expect(bodyContains(requirement.name));
await evaluate(`(${create}).click()`);
await expect(bodyContains('This opportunity already exists.'));
assert.equal(await evaluate(`[...document.querySelectorAll('a')].find(x => x.textContent === 'Open opportunity').hash.split('/').pop()`), deal);
await open('#EliWorkspace/match/id=' + requirement.id);
await expect(bodyContains(property.name));
console.log('Heading refresh, both matcher routes, prefill, cancel, conversion and duplicate replay passed.');

await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
for (const [scope, id] of [['Opportunity', deal], ['Contact', contact.id], ['Account', company.id]]) {
    await open(`#${scope}/view/${id}`);
    await expect(`document.querySelector('.eli-connected-records section:first-child .panel-title')?.textContent === 'Properties'`);
    await expect(`!!document.querySelector(${q('.eli-connected-records a[href="#RealEstateProperty/view/' + property.id + '"]')})`);
    if (scope === 'Opportunity') {
        await expect(`document.querySelector('.eli-connected-records section:nth-child(2) .panel-title')?.textContent === 'Requirements'`);
        await expect(`!!document.querySelector(${q('.eli-connected-records section:nth-child(2) a[href="#RealEstateRequest/view/' + requirement.id + '"]')})`);
    }
    assert.equal(await evaluate('innerWidth'), 390);
    assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'), scope + ' horizontal overflow');
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(out + scope + '-390.png', Buffer.from(data, 'base64'));
    console.log(scope + ' Properties-first screenshot at 390px');
}
socket.close();
