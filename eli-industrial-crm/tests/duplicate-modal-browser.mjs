// Run against a disposable, outbound-blocked fixture and a disposable Chromium profile.
// Restore the fixture baseline after this test seeds records.
import assert from 'node:assert/strict';
import {mkdirSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';

const {ELI_PRIVATE_FIXTURE, ELI_APPROVER_PASSWORD, ELI_FIXTURE_PORT, ELI_CDP_PORT, ELI_SCREENSHOT_DIR} = process.env;
assert.equal(ELI_PRIVATE_FIXTURE, '1');
assert.ok(ELI_APPROVER_PASSWORD && ELI_FIXTURE_PORT && ELI_CDP_PORT, 'Set the fixture credential and loopback ports.');
const origin = new URL(`http://127.0.0.1:${Number(ELI_FIXTURE_PORT)}/`).origin;
const debug = `http://127.0.0.1:${Number(ELI_CDP_PORT)}`;
const username = 'eli.fixture';
const quote = JSON.stringify;

async function api(route, body, method = body ? 'POST' : 'GET') {
    const response = await fetch(`${origin}/api/v1/${route}`, {
        method,
        headers: {'Espo-Authorization': Buffer.from(`${username}:${ELI_APPROVER_PASSWORD}`).toString('base64'),
            'Content-Type': 'application/json'},
        body: JSON.stringify(body),
    });
    assert.equal(response.status, 200, `${method} ${route}: ${response.headers.get('X-Status-Reason') || ''}`);
    return response.json();
}

const {user} = await api('App/user');
assert.equal(user.userName, username);
assert.ok(user.defaultTeamId);
const suffix = Date.now().toString(36);
const owned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const company = await api('Account', {...owned, name: `FAKE Duplicate Company ${suffix}`});
const contact = await api('Contact', {...owned, firstName: 'FAKE', lastName: `Duplicate Contact ${suffix}`,
    accountId: company.id});
const property = await api('RealEstateProperty', {...owned, name: `FAKE Duplicate Property ${suffix}`,
    addressStreet: `97 FAKE ${suffix} Avenue`, addressCity: 'Edison', addressState: 'NJ',
    status: 'Available', eliOffering: 'Lease', eliAvailableSf: 16000});
const requirement = await api('RealEstateRequest', {...owned, name: `FAKE Duplicate Requirement ${suffix}`,
    contactId: contact.id, eliCompanyId: company.id, eliTransaction: 'Lease', eliTowns: 'Edison', eliMinSf: 15000});
const opportunity = await api('Opportunity', {...owned, name: `FAKE Existing Opportunity ${suffix}`,
    accountId: company.id, requestId: requirement.id, propertyId: property.id, contactsIds: [contact.id], closeDate: '2028-02-01',
    eliPipeline: 'Tenant & Buyer Representation'});
assert.equal(opportunity.requestId, requirement.id);
assert.equal(opportunity.propertyId, property.id);
const {showingId} = await api('EliWorkspace/showing', {name: 'FAKE Held Duplicate Fixture Showing',
    propertyId: property.id, opportunityId: opportunity.id, contactId: contact.id,
    start: '2028-01-05T15:00:00Z', end: '2028-01-05T15:30:00Z'});
await api(`Meeting/${showingId}`, {status: 'Held', eliOutcome: 'FAKE reviewed dock access'}, 'PUT');

const target = await fetch(`${debug}/json/new?about:blank`, {method: 'PUT'}).then(response => response.json());
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve, {once: true});
    socket.addEventListener('error', reject, {once: true});
});
let sequence = 0;
const pending = new Map();
socket.addEventListener('message', ({data}) => {
    const result = JSON.parse(data);
    if (!pending.has(result.id)) return;
    const {resolve, reject} = pending.get(result.id);
    pending.delete(result.id);
    if (result.error) reject(new Error(result.error.message));
    else resolve(result.result);
});
function cdp(method, params = {}) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        pending.set(id, {resolve, reject});
        socket.send(JSON.stringify({id, method, params}));
    });
}
async function evaluate(expression) {
    const result = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || expression);
    return result.result.value;
}
async function expect(expression) {
    for (let tries = 0; tries < 100; tries++) {
        if (await evaluate(expression)) return;
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    throw new Error(`Timed out: ${expression}\n${await evaluate('document.body?.innerText.slice(-1400)')}`);
}
const element = selector => `document.querySelector(${quote(selector)})`;
const button = (label, container = 'document') =>
    `[...(${container}).querySelectorAll('button')].find(button => button.offsetParent && button.textContent.trim() === ${quote(label)})`;
const heading = name => `[...document.querySelectorAll('.header')].some(header => header.innerText.includes(${quote(name)}))`;
async function pointerClick(expression) {
    const position = await evaluate(`(() => {
        const node = ${expression};
        node.scrollIntoView({block: 'center', inline: 'center'});
        const {left, top, width, height} = node.getBoundingClientRect();
        const x = left + width / 2, y = top + height / 2;
        if (!node.contains(document.elementFromPoint(x, y))) throw new Error('Click target is covered: ' + node.outerHTML);
        return {x, y};
    })()`);
    await cdp('Input.dispatchMouseEvent', {type: 'mousePressed', ...position, button: 'left', clickCount: 1});
    await cdp('Input.dispatchMouseEvent', {type: 'mouseReleased', ...position, button: 'left', clickCount: 1});
}
async function fill(selector, value) {
    await evaluate(`(() => {
        const input = ${element(selector)};
        if (input.selectize) input.selectize.setValue(${quote(value)});
        else input.value = ${quote(value)};
        for (const type of ['input', 'change']) input.dispatchEvent(new Event(type, {bubbles: true}));
    })()`);
}
async function screenshot(name) {
    if (!ELI_SCREENSHOT_DIR) return;
    mkdirSync(ELI_SCREENSHOT_DIR, {recursive: true});
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(join(ELI_SCREENSHOT_DIR, `${name}.png`), Buffer.from(data, 'base64'));
}
async function open(hash, ready) {
    if (await evaluate(`location.origin === ${quote(origin)}`)) await evaluate(`location.hash = ${quote(hash)}`);
    else await cdp('Page.navigate', {url: origin + '/' + hash});
    await expect(`location.hash === ${quote(hash)} && (${ready})`);
}
async function openDuplicate(scope, record) {
    const hash = `#${scope}/view/${record.id}`;
    const link = element(`.modal.in .list-container a[href="${hash}"]`);
    await expect(`!!${link}`);
    assert.equal((await evaluate(`${link}.textContent`)).trim(), record.name);
    await pointerClick(link);
    // A create form may ask Espo's normal discard confirmation before leaving it.
    const confirm = `[...document.querySelectorAll('.dialog-confirm button')]
        .find(button => button.offsetParent && button.textContent.trim() === 'Yes')`;
    const opened = `location.hash === ${quote(hash)} && ${heading(record.name)} && !${link}`;
    await expect(`(${opened}) || !!${confirm}`);
    if (await evaluate(`!!${confirm}`)) await pointerClick(confirm);
    await expect(opened);
    console.log(`${scope}: clicked existing record name and opened its detail.`);
}

try {
    await cdp('Page.enable');
    await cdp('Network.enable');
    await cdp('Network.setBlockedURLs', {urls: ['https://*']});
    await cdp('Storage.clearDataForOrigin', {origin, storageTypes: 'all'});
    await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1060, deviceScaleFactor: 1, mobile: false});
    await open('#Home', `!!document.querySelector('#field-password')`);
    await fill('#field-userName', username);
    await fill('#field-password', ELI_APPROVER_PASSWORD);
    await pointerClick(element('#btn-login'));
    await expect(`!!document.querySelector('a[href="#EliAssistant"]')`);

    await open('#Contact/create', `!!${element('input[data-name=lastName]')}`);
    await fill('input[data-name=firstName]', contact.firstName.toLowerCase());
    await fill('input[data-name=lastName]', `${contact.lastName}.`);
    await pointerClick(button('Save'));
    await openDuplicate('Contact', contact);
    const panels = ['eliContactProperties', 'eliRecordShowings'].map(name => element(`[data-name=${name}]`));
    await expect(`${panels[0]}?.querySelector(${quote(`a[href="#RealEstateProperty/view/${property.id}"]`)})?.textContent.includes(${quote(property.name)}) &&
        ${panels[1]}?.innerText.includes('FAKE Held Duplicate Fixture Showing')`);
    await screenshot('contact-opened-from-duplicate');
    await evaluate(`${panels[1]}.scrollIntoView({block: 'center'})`);
    await screenshot('08-contact-held-showing');

    await open('#RealEstateProperty/create', `!!${element('[data-name=addressStreet]:is(input,textarea)')}`);
    await fill('input[data-name=name]', 'FAKE New Property');
    await fill('[data-name=addressStreet]:is(input,textarea)', `${property.addressStreet.toLowerCase()}.`);
    await fill('input[data-name=addressCity]', property.addressCity);
    await fill('input[data-name=addressState]', property.addressState);
    await fill('.cell[data-name=eliOffering] select', 'Lease');
    await pointerClick(button('Save'));
    await openDuplicate('RealEstateProperty', property);
    await screenshot('property-opened-from-duplicate');

    const panel = '[data-name=opportunities]';
    const createRelated = element(`${panel} [data-action=createRelated]`);
    const requirementRoute = `#RealEstateRequest/view/${requirement.id}`;
    await cdp('Page.navigate', {url: `${origin}/?fixture=${suffix}${requirementRoute}`});
    await expect(`location.hash === ${quote(requirementRoute)} && !!${element('.cell[data-name=eliTowns]')} && !!${createRelated}`);
    await pointerClick(createRelated);
    const picker = '.modal .cell[data-name=property] input';
    await expect(`!!${element(picker)}`);
    await fill(picker, property.name);
    const suggestion = `[...document.querySelectorAll('.modal .autocomplete-suggestion')]
        .find(option => option.innerText.includes(${quote(property.name)}))`;
    await expect(`!!${suggestion}`);
    await evaluate(`${suggestion}.click()`);
    await fill('.modal .cell[data-name=closeDate] input', '02/01/2028');
    await pointerClick(button('Save', 'document.querySelector(".modal.in")'));
    await openDuplicate('Opportunity', opportunity);
    await screenshot('opportunity-opened-from-duplicate');
} finally {
    socket.close();
    await fetch(`${debug}/json/close/${target.id}`);
}
