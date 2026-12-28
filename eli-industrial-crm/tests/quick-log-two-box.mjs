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
    if (node.selectize) { node.selectize.setValue(${q(value)}); return; }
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
const joseph = await seed('Contact', {firstName: 'Joseph', lastName: 'Harari'}, 'Joseph Harari');
const today = '2026-12-26';
if (process.argv.includes('--add-new')) {
    await seed('Contact', {firstName: 'Richard', lastName: 'FAKE Other Broker'}, 'Richard FAKE Other Broker');
    await seed('Account', {name: 'FAKE Richard Storage'}, 'FAKE Richard Storage');
    const exact = await seed('Contact', {firstName: 'Amber', lastName: 'Testbroker'}, 'Amber Testbroker');
    const one = await seed('RealEstateProperty', {name: 'FAKE Civic One', addressStreet: '6732 North Aster Road',
        addressCity: 'Edison', addressState: 'NJ', eliOffering: 'Lease'}, '6732');
    const twins = [];
    for (const [addressStreet, addressCity] of [['6741 West Aster Road', 'Edison'], ['6741 Aster Street', 'Newark']]) {
        twins.push(await seed('RealEstateProperty', {name: 'FAKE ' + addressStreet, addressStreet, addressCity,
            addressState: 'NJ', eliOffering: 'Lease'}, '6741'));
    }
    const sentence = (person, street, clientName = 'Joseph Harari') => `broker ${person} about ${street} for client ${clientName}`;
    const preview = original => log('preview', {original, today});
    const fullText = sentence('Amber Testbroker', '6732 North Aster Road, Edison, NJ');
    const full = await preview(fullText);
    assert.equal(full.links.contact.selected, exact.id);
    assert.equal(full.links.property.selected, one.id);
    assert.equal(full.links.client.selected, joseph.id);
    assert.deepEqual(full.unresolved, []);
    const company = await preview(sentence('Amber Testbroker', '6732 Aster', 'Joseph Harari at FAKE Richard Realty'));
    assert.equal(company.links.company.selected, firm.id);
    assert.equal(company.links.client.selected, joseph.id);
    const ambiguousCompany = await preview(sentence('Amber Testbroker', '6732 Aster', 'Joseph Harari at FAKE Richard'));
    assert.equal(ambiguousCompany.links.company.state, 'ambiguous');
    assert.equal(ambiguousCompany.links.company.selected, '');
    assert.equal((await preview(sentence('Amber Testbroker', '6732 Aster'))).links.property.selected, one.id);
    assert.equal((await preview(sentence('Amber Testbroker', '6741 West Aster Road, Edison, NJ')))
        .links.property.selected, twins[0].id);
    const ambiguous = await preview(sentence('Richard', '6741 Aster'));
    for (const kind of ['contact', 'property']) {
        assert.equal(ambiguous.links[kind].state, 'ambiguous');
        assert.equal(ambiguous.links[kind].selected, '');
    }
    assert.deepEqual(ambiguous.links.property.choices.map(row => row.id).sort(), twins.map(row => row.id).sort());
    console.log('PASS: exact person, client, company and property; unique abbreviated street; ambiguous street, first name and company.');

    const unknownText = sentence('Bram Testbroker', '6749 Zephyr Road, Edison, NJ', 'Briar Testclient at Cedar Labs');
    const unknown = await preview(unknownText);
    for (const kind of ['contact', 'client', 'company', 'property']) assert.equal(unknown.links[kind].state, 'none');
    assert.equal(unknown.facts.client, 'Briar Testclient');
    assert.equal(unknown.facts.clientCompany, 'Cedar Labs');
    const viewport = async (width, mobile) => {
        await cdp('Emulation.setDeviceMetricsOverride', {width, height: 1000, deviceScaleFactor: 1, mobile});
        assert.equal(await evaluate('innerWidth'), width);
    };
    const screenshot = async (name, selector) => {
        const block = selector === '.ql-language-preview' ? 'start' : 'center';
        await evaluate(`document.querySelector(${q(selector)}).scrollIntoView({block: ${q(block)}}); document.fonts.ready.then(() => true)`);
        const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
        writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
    };
    const review = async text => {
        await expect(exists('.ql-language-source'));
        await type('.ql-language-source', text);
        await click('Review activity');
        await expect(exists('.ql-language-preview'));
    };
    await open('#EliQuickLog');
    await viewport(1440, false);
    await review(fullText);
    for (const kind of ['contact', 'property', 'client']) {
        assert.equal(await evaluate(`document.querySelector('[data-link-kind=${kind}] .ql-link-actions') === null`), true);
    }
    await click('Cancel', '.ql-language-preview button');
    await review(unknownText);
    for (const [kind, label] of Object.entries({contact: 'Person', client: 'Client', company: 'Company', property: 'Property'})) {
        const area = `.ql-link-actions`;
        await expect(`document.querySelector('[data-link-kind=${kind}] ${area}')?.innerText.includes('${label} not found')`);
        assert.deepEqual(await evaluate(`[...document.querySelectorAll('[data-link-kind=${kind}] ${area} button')].map(x=>x.textContent)`),
            ['Add new', 'Link existing']);
    }
    await screenshot('box-2-desktop', '.ql-language-preview');
    await viewport(390, true);
    assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'));
    await screenshot('box-2-390px', '.ql-language-preview');
    const counts = async () => Promise.all(['Contact', 'Account', 'RealEstateProperty', 'EliQuickActivity', 'Task', 'Opportunity', 'RealEstateRequest']
        .map(scope => api(scope + '?maxSize=1').then(result => result.total)));
    const before = await counts();
    for (const kind of ['contact', 'client', 'company', 'property']) await click('Add new', `[data-link-kind=${kind}] button`);
    assert.equal(await evaluate(`document.querySelector('[data-link-kind=contact] fieldset select').value`), 'Broker');
    assert.equal(await evaluate(`[...document.querySelectorAll('[data-link-kind=client] fieldset input')].some(x=>x.value==='Cedar Labs')`), true);
    assert.equal(await evaluate(`[...document.querySelectorAll('[data-link-kind=property] fieldset input')].some(x=>x.value==='NJ')`), true);
    await click('Cancel', '.ql-language-preview button');
    assert.deepEqual(await counts(), before);
    console.log('PASS: all four not-found actions, prefilled drafts, and cancel leaves all seven counts unchanged: ' + JSON.stringify(before));

    const deal = await api('Opportunity', {...owned, name: 'FAKE Dec28 Add New Opportunity', accountId: firm.id});
    await open('#Opportunity/view/' + deal.id);
    const panel = '[data-name=eliConnectedProperties]';
    await expect(exists(panel + ' .eli-record-link-actions'));
    await screenshot('opportunity-properties-390px', panel);
    await viewport(1440, false);
    await screenshot('opportunity-properties-desktop', panel);
    await click('Add new', panel + ' button');
    await expect(exists('.modal .cell[data-name=eliOffering] select'));
    await expect(`document.querySelector('.modal .cell[data-name=eliOffering] .required-sign')?.getClientRects().length > 0`);
    await type('.modal .cell[data-name=name] input', 'FAKE Dec28 Modal Property ' + Date.now());
    await type('.modal .cell[data-name=eliOffering] select', 'Lease');
    await expect(`document.querySelector('.modal .cell[data-name=eliOffering] select').value === 'Lease'`);
    await click('Save', '.modal button');
    const created = `document.querySelector('${panel}')?.innerText.includes('FAKE Dec28 Modal Property')`;
    try {
        await expect(created);
    } catch (error) {
        const feedback = await evaluate(`[...document.querySelectorAll('.modal .validation-message, .modal .has-error, .notification')]
            .map(node => node.innerText).filter(Boolean).join(' | ')`);
        throw new Error(feedback || error.message);
    }
    const linked = await api('Opportunity/' + deal.id);
    assert.ok(linked.propertyId);
    assert.match((await api('RealEstateProperty/' + linked.propertyId)).name, /^FAKE Dec28 Modal Property/);
    console.log('PASS: Opportunity Properties Add new creates and links a Property.');
    socket.close();
    process.exit(0);
}
for (let i = 1; i < 12; i++) await seed('Contact', {firstName: 'Richard', lastName: 'FAKE Candidate ' + i}, 'Richard FAKE Candidate ' + i);
const peter = await seed('Contact', {firstName: 'Peter', lastName: 'FAKE Client'}, 'Peter FAKE Client');
const property = await seed('RealEstateProperty', {name: 'FAKE Rahway Property', addressStreet: '1289 Rahway Avenue',
    addressCity: 'Avenel', addressState: 'NJ', eliOffering: 'Lease', eliAvailableSf: 25000}, '1289');
const second = await seed('RealEstateProperty', {name: 'FAKE Richardson Property', addressStreet: '440 Richardson Avenue',
    addressCity: 'Elizabeth', addressState: 'NJ', eliOffering: 'Lease'}, '440');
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
await expect("document.querySelector('[data-link-kind=client] .ql-link-actions')?.innerText.includes('Client not found')");
await expect("document.querySelector('[data-link-kind=client] .ql-link-actions').innerText.includes('Add new')");
assert.equal(await evaluate("document.querySelector('.ql-language-preview button[type=submit]').disabled"), true);
await click('Cancel');
console.log('PASS: 390px request failure preserves the source, Retry works, editing clears the old plan, no-match offers explicit create.');
console.log('PASS: both cases as Eli, 12-way ambiguity, no-match, cancel, dated notes, cross-show, unchecked SF, explicit SF and Undo.');
socket.close();
