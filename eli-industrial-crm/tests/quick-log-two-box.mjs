// End-to-end Quick Log checks for the disposable loopback fixture.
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-quicklog-screens') + '/';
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
const firstText = 'just called the listing broker richard about 1289 Rahway Ave, Avenel, NJ for joseph harari and he said the amount of sq ft available is only 10,000 sqft';
const secondText = 'broker Mr Richard 440 Richardson client Mr Peter pros: loading is excellent; cons: office is small; follow up Friday';
const log = (operation, data) => api('EliWorkspace/quick-log-language-' + operation, data);
async function seed(scope, values, query) {
    const found = await api(scope + '?textFilter=' + encodeURIComponent(query));
    const existing = found.list.find(row => scope === 'RealEstateProperty' ? row.addressStreet === values.addressStreet :
        scope === 'Contact' ? row.firstName === values.firstName && row.lastName === values.lastName : row.name === values.name);
    return existing || await api(scope, {...owned, ...values});
}
const firm = await seed('Account', {name: 'FAKE Richard Realty'}, 'FAKE Richard Realty');
const richard = await seed('Contact', {firstName: 'Richard', lastName: 'FAKE Listing Broker', accountId: firm.id}, 'Richard FAKE Listing Broker');
for (let i = 1; i < 12; i++) await seed('Contact', {firstName: 'Richard', lastName: 'FAKE Candidate ' + i}, 'Richard FAKE Candidate ' + i);
const joseph = await seed('Contact', {firstName: 'Joseph', lastName: 'Harari'}, 'Joseph Harari');
const peter = await seed('Contact', {firstName: 'Peter', lastName: 'FAKE Client'}, 'Peter FAKE Client');
const property = await seed('RealEstateProperty', {name: 'FAKE Rahway Property', addressStreet: '1289 Rahway Avenue',
    addressCity: 'Avenel', addressState: 'NJ', eliOffering: 'Lease', eliAvailableSf: 25000}, '1289');
const second = await seed('RealEstateProperty', {name: 'FAKE Richardson Property', addressStreet: '440 Richardson Avenue',
    addressCity: 'Elizabeth', addressState: 'NJ', eliOffering: 'Lease'}, '440');
const today = '2026-12-26';
const f = await log('preview', {original: firstText, today});
assert.equal(f.links.property.selected, property.id);
assert.equal(f.links.client.selected, joseph.id);
assert.equal(f.links.contact.choices.length, 12);
assert.equal(f.links.contact.selected, '');
assert.equal(f.facts.availableSf, 10000);
assert.equal(f.model, 'local');
const basePayload = {key: f.key, proof: f.proof, unresolved: f.unresolved, original: firstText, date: today,
    type: 'Call', notes: firstText, clientId: joseph.id, propertyId: property.id};
const rejected = await fetch(url + 'api/v1/EliWorkspace/quick-log-language-save', {method: 'POST',
    headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'), 'Content-Type': 'application/json'},
    body: JSON.stringify(basePayload)});
assert.equal(rejected.status, 400, 'Server blocks an unresolved listing broker');
const unknownText = 'Called broker Izar Unlisted about 9999 Absent Rd for client Vela Unlisted';
const noMatch = await log('preview', {today, original: unknownText});
assert.equal(noMatch.links.contact.state, 'none');
assert.equal(noMatch.links.client.state, 'none');
assert.equal(noMatch.links.property.state, 'none');
const created = await log('save', {
    key: noMatch.key, proof: noMatch.proof, unresolved: noMatch.unresolved,
    original: unknownText, date: today, type: 'Call', notes: unknownText, noLink: ['property'],
    newContact: {firstName: 'Izar', lastName: 'Unlisted', role: 'Broker'},
    newClient: {firstName: 'Vela', lastName: 'Unlisted', role: 'Prospect'},
});
assert.ok(created.contactId && created.clientId && created.contactId !== created.clientId);
await log('undo', {id: created.id, revision: created.revision});


await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false});
await open('#EliQuickLog');
const phrase = '.ql-language-source';
await expect(exists(phrase));
const elapsed = Date.now();
await type(phrase, firstText);
await click('Review activity');
await expect(exists('.ql-language-preview'));
assert.ok(Date.now() - elapsed < 10000, 'Case one review under ten seconds in the fixture');
const fieldValue = selector => evaluate('document.querySelector(' + q(selector) + ')?.value');
const broker = 'select[data-kind="contact"]';
const client = 'select[data-kind="client"]';
const propertySelect = 'select[data-kind="property"]';
assert.equal(await fieldValue(broker), '');
assert.equal(await fieldValue(client), joseph.id);
assert.equal(await fieldValue(propertySelect), property.id);
assert.equal(await evaluate("document.querySelector('.ql-language-preview button[type=submit]').disabled"), true);
await expect("document.querySelector('.ql-language-preview').innerText.includes('25,000 → 10,000')");
await expect("[...document.querySelectorAll('.ql-effect-toggle')].find(x => x.textContent.includes('available SF')).querySelector('input').checked === false");
const screenshot = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
await evaluate('window.scrollTo(0, 0)');
await screenshot('desktop-review');
const logCount = () => api('EliQuickActivity?maxSize=1').then(result => result.total);
const beforeCancel = await logCount();
await click('Cancel');
assert.equal(await logCount(), beforeCancel);
assert.equal(await fieldValue(phrase), firstText);
assert.equal((await api('RealEstateProperty/' + property.id)).eliAvailableSf, 25000);
await type(phrase, secondText);
await click('Review activity');
await expect("document.querySelector('.ql-language-preview')?.innerText.includes('Pros (dated note)')");
assert.equal(await fieldValue(propertySelect), second.id);
assert.equal(await fieldValue(client), '');
await type(broker, richard.id);
await type(client, peter.id);
await expect("[...document.querySelectorAll('.ql-review-destinations li')].some(x => x.textContent.includes('Peter'))");
await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
await evaluate("window.scrollTo(0, 0)");
await screenshot('phone-input');
await evaluate("document.querySelector('.ql-language-preview h3').scrollIntoView()");
assert.equal(await evaluate('innerWidth'), 390);
assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'));
await screenshot('phone-review');
await evaluate("document.querySelectorAll('.ql-language-preview textarea')[1].scrollIntoView()");
await screenshot('phone-dated-notes');
await expect("!document.querySelector('.ql-language-preview button[type=submit]').disabled");
await click('Save activity', '.ql-language-preview button');
await expect(exists('.ql-language-success a[href^="#EliQuickActivity/view/"]'));
const activityId = await evaluate("document.querySelector('.ql-language-success a[href^=\"#EliQuickActivity/view/\"]').hash.split('/').pop()");
const saved = await api('EliQuickActivity/' + activityId);
assert.equal(saved.contactId, richard.id);
assert.equal(saved.clientId, peter.id);
assert.equal(saved.propertyId, second.id);
assert.match(saved.notes, /\d{4}-\d{2}-\d{2} · Pros: loading is excellent/);
assert.match(saved.notes, /\d{4}-\d{2}-\d{2} · Cons: office is small/);
const stream = await api('Contact/' + peter.id + '/stream');
assert.ok(stream.list.some(entry => entry.relatedId === activityId));
const logLink = await api('Contact/' + richard.id + '/eliQuickActivities');
assert.ok(logLink.list.some(entry => entry.id === activityId));

const untouched = await log('save', {...basePayload, contactId: richard.id});
assert.equal((await api('RealEstateProperty/' + property.id)).eliAvailableSf, 25000);
assert.equal(untouched.clientId, joseph.id);
await log('undo', {id: untouched.id, revision: untouched.revision});
const fresh = await log('preview', {original: firstText, today});
const changed = await log('save', {...basePayload, key: fresh.key, proof: fresh.proof, unresolved: fresh.unresolved,
    contactId: richard.id, availableSfChange: {value: '10000', current: 25000}});
assert.equal((await api('RealEstateProperty/' + property.id)).eliAvailableSf, 10000);
await log('undo', {id: changed.id, revision: changed.revision});
assert.equal((await api('RealEstateProperty/' + property.id)).eliAvailableSf, 25000);
let intercept;
const failed = new Promise(resolve => {
    intercept = async event => {
        const {method, params} = JSON.parse(event.data);
        if (method !== 'Fetch.requestPaused') return;
        await cdp('Fetch.failRequest', {requestId: params.requestId, errorReason: 'Failed'});
        resolve();
    };
});
socket.addEventListener('message', intercept);
await cdp('Fetch.enable', {patterns: [{urlPattern: '*quick-log-language-preview'}]});
await type(phrase, firstText);
await click('Review activity');
await failed;
await expect("document.querySelector('.ql-language-status').innerText.includes('Your text is still here')");
assert.equal(await fieldValue(phrase), firstText);
await cdp('Fetch.disable');
socket.removeEventListener('message', intercept);
await click('Retry review');
await expect(exists('.ql-language-preview'));
await type(phrase, unknownText);
assert.equal(await evaluate("Boolean(document.querySelector('.ql-language-preview'))"), false, 'Editing the source discards the old plan');
await click('Review activity');
await expect("document.querySelector('.ql-language-preview')?.innerText.includes('No matching record')");
await expect("document.querySelector('.ql-language-preview').innerText.includes('Create client')");
assert.equal(await evaluate("document.querySelector('.ql-language-preview button[type=submit]').disabled"), true);
await click('Cancel');
console.log('PASS: 390px request failure preserves the source, Retry works, editing clears the old plan, no-match offers explicit create.');
console.log('PASS: both cases as Eli, 12-way ambiguity, no-match, cancel, dated notes, cross-show, unchecked SF, explicit SF and Undo.');
socket.close();
