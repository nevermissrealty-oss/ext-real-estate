// End-to-end Contact layout checks for the disposable loopback fixture.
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
const out = (process.env.ELI_SCREENSHOT_DIR ?? '/tmp/eli-contact-layout') + '/';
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
const tag = 'FAKE Contact Layout ' + Date.now().toString(36);
const company = await api('Account', {...owned, name: tag + ' Company'});
const contact = await api('Contact', {...owned, firstName: 'FAKE', lastName: tag + ' Contact',
    accountId: company.id, emailAddress: 'layout-' + Date.now() + '@example.invalid', title: 'Operations Manager'});
const property = await api('RealEstateProperty', {...owned, name: tag + ' Warehouse', type: 'Warehouse',
    addressStreet: Date.now() + ' FAKE Test Court', addressCity: 'Edison', addressState: 'NJ', status: 'Available',
    eliOffering: 'Lease', eliAvailableSf: 66000, eliAskingRent: 14, eliRentBasis: 'USD/SF/year'});
const requirement = await api('RealEstateRequest', {...owned, name: tag + ' Requirement',
    eliTransaction: 'Lease', eliTowns: 'Edison', contactId: contact.id});
const opportunity = await api('Opportunity', {...owned, name: tag + ' Opportunity', propertyId: property.id,
    requestId: requirement.id, contactsIds: [contact.id], accountId: company.id, eliStage: 'New leads',
    eliPipeline: 'Tenant & Buyer Representation', closeDate: '2027-03-01'});
const note = await api('EliNote', {...owned, name: tag + ' Note', body: 'FAKE wants warehouse space near the highway.',
    contactId: contact.id, propertyId: property.id});
const start = Date.now() + 86400000;
const showing = await api('EliWorkspace/showing', {propertyId: property.id, requirementId: requirement.id,
    opportunityId: opportunity.id, contactId: contact.id, name: tag + ' Showing', feedback: 'FAKE showing feedback.',
    start: new Date(start).toISOString(), end: new Date(start + 3600000).toISOString()});
const route = '#Contact/view/' + contact.id;
const selectors = {
    properties: '.eli-contact-detail .record-grid > .left .eli-connected-records',
    details: '.eli-contact-detail .record-grid > .left .middle',
    notes: '.eli-contact-detail .record-grid > .left .bottom > .panel[data-name=eliWorkingNotes]',
    stream: '.eli-contact-detail .record-grid > .left .bottom > .panel[data-name=stream]',
    completeness: '.eli-contact-detail .record-grid > .side .eli-contact-completeness',
    showings: '.eli-contact-detail .record-grid > .side [data-name=eliRecordShowings]',
    opportunities: '.eli-contact-detail .record-grid > .side > .panel[data-name=opportunities]',
    requirements: '.eli-contact-detail .record-grid > .side > .panel[data-name=requestsPrimary]',
};
const panelLink = (section, hash) => selectors[section] + ' a[href="' + hash + '"]';
async function ready() {
    for (const selector of Object.values(selectors)) await expect(exists(selector));
    for (const [section, scope, id] of [
        ['properties', 'RealEstateProperty', property.id], ['notes', 'EliNote', note.id],
        ['showings', 'Meeting', showing.showingId], ['opportunities', 'Opportunity', opportunity.id],
        ['requirements', 'RealEstateRequest', requirement.id],
    ]) await expect(exists(panelLink(section, '#' + scope + '/view/' + id)));
    await expect('document.querySelector(' + q(panelLink('properties', '#RealEstateProperty/view/' + property.id)) +
        ').textContent.includes("66,000 SF available")');
    await expect('document.querySelector(' + q(selectors.properties + ' .eli-contact-property-count') + ').textContent === "1"');
    await expect('document.querySelector(' + q(selectors.details) + ').textContent.includes("Contact Details")');
    await expect('document.querySelector(' + q(selectors.completeness) + ').textContent.includes("Phone: Not entered")');
}
const positions = () => evaluate('Object.fromEntries(Object.entries(' + q(selectors) + ').map(([key, selector]) => { ' +
    'const rect = document.querySelector(selector).getBoundingClientRect(); return [key, {x: rect.x, y: rect.y}]; }))');
const ordered = (p, keys) => assert.ok(keys.every((key, index) => index === 0 || p[key].y > p[keys[index - 1]].y),
    'Panel order must be ' + keys.join(' → '));
const screenshot = async name => {
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(out + name + '.png', Buffer.from(data, 'base64'));
};
await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false});
await open(route);
await ready();
let p = await positions();
ordered(p, ['properties', 'details', 'notes', 'stream']);
ordered(p, ['completeness', 'showings', 'opportunities', 'requirements']);
assert.ok(p.completeness.x > p.properties.x, 'Completeness is in the right rail on desktop');
await screenshot('eli-desktop-contact');
await evaluate('document.querySelector(' + q(panelLink('properties', '#RealEstateProperty/view/' + property.id)) + ').click()');
await expect('location.hash === ' + q('#RealEstateProperty/view/' + property.id));
await open(route);
await ready();
await click('Connect a property', selectors.properties + ' button');
await expect(exists('.modal-dialog'));
await evaluate("document.querySelector('.modal-dialog [data-action=close], .modal-dialog .close, .modal-dialog [data-dismiss=modal]').click()");
await expect("!document.querySelector('.modal-dialog')");
await evaluate('document.querySelector(' + q(panelLink('opportunities', '#Opportunity/view/' + opportunity.id)) + ').click()');
await expect('location.hash === ' + q('#Opportunity/view/' + opportunity.id));
await open(route);
await ready();

await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
await open(route);
await ready();
assert.equal(await evaluate('innerWidth'), 390);
assert.ok(await evaluate('document.documentElement.scrollWidth <= 390'));
p = await positions();
ordered(p, ['properties', 'details', 'notes', 'stream', 'completeness', 'showings', 'opportunities', 'requirements']);
await screenshot('eli-390-properties');
await evaluate('document.querySelector(' + q(selectors.notes) + ').scrollIntoView()');
await screenshot('eli-390-notes-stream');
await evaluate('document.querySelector(' + q(selectors.completeness) + ').scrollIntoView()');
await screenshot('eli-390-related');
console.log('PASS: Eli desktop and 390px panel order, linked property and specs, native Connect modal, phone warning, Notes, Stream and related links.');
socket.close();
