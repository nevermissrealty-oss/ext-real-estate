import assert from 'node:assert/strict';
import {mkdirSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic Espo fixture.');
const {ELI_APPROVER_PASSWORD: password, ELI_FIXTURE_PASSWORD: admin, ELI_SCREENSHOT_DIR: output} = process.env;
const port = Number(process.env.ELI_FIXTURE_PORT);
const cdpPort = Number(process.env.ELI_CDP_PORT);
assert.ok(password && admin && output && port && cdpPort);
const host = `http://127.0.0.1:${port}`;
const debug = `http://127.0.0.1:${cdpPort}`;
const cleanup = [];
async function api(path, body, method = body ? 'POST' : 'GET', expected = 200) {
    const credential = method === 'DELETE' ? `admin:${admin}` : `eli.fixture:${password}`;
    const response = await fetch(`${host}/api/v1/${path}`, {
        method, headers: {
            'Espo-Authorization': Buffer.from(credential).toString('base64'),
            'Content-Type': 'application/json',
        }, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, `${method} ${path}: ${response.headers.get('X-Status-Reason')}`);
    if (response.ok && method !== 'DELETE') return response.json();
}

const tab = await fetch(`${debug}/json/new?about:blank`, {method: 'PUT'}).then(r => r.json());
const ws = new WebSocket(tab.webSocketDebuggerUrl);
await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
const pending = new Map();
const requests = [];
const errors = [];
let next = 0;
ws.onclose = event => {
    for (const handler of pending.values()) handler.reject(Error(`DevTools disconnected (${event.code}).`));
    pending.clear();
};
ws.onmessage = ({data}) => {
    const message = JSON.parse(data);
    if (message.method === 'Runtime.exceptionThrown') {
        const error = message.params.exceptionDetails;
        errors.push(error.exception?.description || error.text);
    }
    if (message.method === 'Network.responseReceived') {
        const {url, status} = message.params.response;
        if (url.startsWith(`${host}/api/v1/`)) requests.push({url, status});
    }
    const handler = pending.get(message.id);
    if (!handler) return;
    pending.delete(message.id);
    if (message.error) handler.reject(Error(message.error.message));
    else handler.resolve(message.result);
};
const cdp = (method, params = {}) => new Promise((resolve, reject) => {
    pending.set(++next, {resolve, reject});
    ws.send(JSON.stringify({id: next, method, params}));
});
const evaluate = async expression => {
    const response = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (response.exceptionDetails) throw Error(response.exceptionDetails.exception?.description || response.exceptionDetails.text);
    return response.result.value;
};
const wait = async expression => {
    for (let i = 0; i < 400; i++) {
        if (await evaluate(expression)) return;
        await delay(150);
    }
    throw Error(`${expression}\n${await evaluate('document.body.innerText.slice(0, 2200)')}\n${errors.join('\n')}`);
};
const q = JSON.stringify;
const exists = selector => `!!document.querySelector(${q(selector)})`;
const click = selector => evaluate(`document.querySelector(${q(selector)}).click(); true`);
const go = async (hash, ready) => {
    await evaluate(`location.hash = ${q(hash)}`);
    await wait(ready);
};
const screenshot = async name => {
    await evaluate('document.fonts.ready.then(() => true)');
    const {data} = await cdp('Page.captureScreenshot', {format: 'png'});
    writeFileSync(join(output, `${name}.png`), Buffer.from(data, 'base64'));
};
const stage = 'Properties submitted';
const stages = ['Unqualified Leads', 'New leads', 'Qualified Leads', 'Property matching', stage,
    'Property tour completed', 'Listing agreement', 'Closed/Won', 'Lost'];
const pipelines = ['Tenant & Buyer Representation', 'Landlord & Seller Representation'];

try {
    mkdirSync(output, {recursive: true});
    const {user} = await api('App/user');
    assert.equal(user.userName, 'eli.fixture');
    assert.equal(user.type, 'regular');
    const suffix = Date.now().toString(36);
    const create = async (scope, fields) => {
        const record = await api(scope, {assignedUserId: user.id, teamsIds: [user.defaultTeamId], ...fields});
        cleanup.unshift(`${scope}/${record.id}`);
        return record;
    };
    const company = await create('Account', {name: `FAKE Hark Company ${suffix}`});
    const emptyCompany = await create('Account', {name: `FAKE Hark Empty Company ${suffix}`});
    const contact = await create('Contact', {lastName: `FAKE Hark Contact ${suffix}`, accountId: company.id});
    const emptyContact = await create('Contact', {lastName: `FAKE Hark Empty Contact ${suffix}`});
    const property = await create('RealEstateProperty', {name: `FAKE Hark Warehouse ${suffix}`, accountId: company.id,
        addressStreet: `100 Synthetic Way ${suffix}`, addressCity: 'Edison', addressState: 'NJ', eliCounty: 'Middlesex',
        eliAvailableSf: 25000, status: 'Available', eliOffering: 'Lease', eliAskingRent: 12.5, eliRentBasis: 'USD/SF/year'});
    const requirement = await create('RealEstateRequest', {name: `FAKE Hark Requirement ${suffix}`, eliTransaction: 'Lease',
        eliMinSf: 20000, eliMaxSf: 30000, eliTowns: '', contactId: contact.id, eliCompanyId: company.id});
    const deal = await create('Opportunity', {name: `FAKE Hark Deal ${suffix}`, propertyId: property.id,
        requestId: requirement.id, contactId: contact.id, contactsIds: [contact.id], accountId: company.id, eliPipeline: pipelines[0]});
    const emptyDeal = await create('Opportunity', {name: `FAKE Hark Empty Deal ${suffix}`, eliPipeline: pipelines[1]});
    for (const [scope, field] of [['RealEstateProperty', 'eliOffering'], ['RealEstateRequest', 'eliTransaction']]) {
        await api(scope, {name: `FAKE Missing Deal Type ${suffix}`}, 'POST', 400);
        const unknown = await create(scope, {name: `FAKE Unknown Deal Type ${suffix}`, [field]: 'Unknown'});
        assert.equal(unknown[field], 'Unknown');
        await api(`${scope}/${unknown.id}`, {[field]: null}, 'PUT', 400);
    }
    const rows = await api(`EliWorkspace/property-matches?id=${property.id}`);
    assert.ok(rows.matches.some(row => row.id === requirement.id), JSON.stringify(rows.rejected.find(row => row.id === requirement.id)));
    const prior = await api(`EliWorkspace/convert-defaults?id=${requirement.id}&propertyId=${property.id}`);
    assert.equal(prior.id, deal.id);
    await cdp('Page.enable');
    await cdp('Runtime.enable');
    await cdp('Network.enable');
    await cdp('Network.setBlockedURLs', {urls: ['https://*']});
    await cdp('Storage.clearDataForOrigin', {origin: host, storageTypes: 'all'});
    await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 900, deviceScaleFactor: 1, mobile: false});
    await cdp('Page.navigate', {url: host + '/#Home'});
    await wait(exists('#field-password'));
    await evaluate(`document.querySelector('#field-userName').value = 'eli.fixture';
        document.querySelector('#field-password').value = ${q(password)};
        document.querySelector('#btn-login').click(); true`);
    await wait(exists('a[href="#EliAssistant"]'));

    const panel = '[data-name="eliConnectedProperties"]';
    for (const width of [1440, 390]) {
        await cdp('Emulation.setDeviceMetricsOverride', {width, height: 844, deviceScaleFactor: 1, mobile: false});
        for (const [scope, linked, empty] of [
            ['Opportunity', deal, emptyDeal], ['Contact', contact, emptyContact], ['Account', company, emptyCompany],
        ]) {
            for (const [record, hasProperty] of [[linked, true], [empty, false]]) {
                const ready = hasProperty ? `${panel} a[href="#RealEstateProperty/view/${property.id}"]` : panel;
                await go(`#${scope}/view/${record.id}`, `${exists(ready)} &&
                    document.querySelector(${q(panel)}).textContent.includes(${q(hasProperty ? '25,000 SF' : 'No properties connected yet')})`);
                await evaluate('window.scrollTo(0, 0); true');
                const info = await evaluate(`(() => {
                     const p = document.querySelector(${q(panel)});
                     const rect = p.getBoundingClientRect();
                     const grid = document.querySelector('.record-grid');
                     const details = ${q(scope)} === 'Contact' ? grid.querySelector(':scope > .left > .middle') : grid;
                     return {text: p.innerText, first: !!(p.compareDocumentPosition(details) & Node.DOCUMENT_POSITION_FOLLOWING),
                        pageWidth: document.documentElement.scrollWidth, width: document.documentElement.clientWidth,
                        top: rect.top, bottom: rect.bottom};
                })()`);
                assert.ok(info.first && info.top >= 0 && info.bottom <= 844, JSON.stringify(info));
                assert.equal(info.pageWidth, info.width, JSON.stringify(info));
                assert.match(info.text, hasProperty ? /25,000 SF.*Edison.*Available.*\$12\.50\/SF\/yr/s : /No properties connected yet.*Connect a property/s);
                if (scope === 'Contact' && hasProperty) assert.doesNotMatch(info.text, /Connected via:/);
                if (scope === 'Opportunity') {
                    await wait(`document.querySelector('.eli-connected-records').innerText.includes(${q(hasProperty ? requirement.name : 'No requirements connected yet')})`);
                }
                await screenshot(`${scope.toLowerCase()}-${hasProperty ? 'linked' : 'empty'}-${width}`);
            }
        }
    }
    console.log('PASS: direct Eli-fixture sign-in; 12 detail screenshots, 390px/desktop, linked and empty, no horizontal page scroll.');

    await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 900, deviceScaleFactor: 1, mobile: false});
    for (const [scope, row] of [['RealEstateProperty', property], ['RealEstateRequest', requirement]]) {
        const heading = '[title="Click to refresh"]';
        await go(`#${scope}/view/${row.id}`, `${exists(heading)} && document.querySelector(${q(heading)}).innerText.includes(${q(row.name)})`);
        const marker = requests.length;
        const fetchedRecord = () => requests.slice(marker).some(item =>
            new URL(item.url).pathname.endsWith(`/${scope}/${row.id}`) && item.status === 200);
        await click(heading);
        for (let attempt = 0; attempt < 200 && !fetchedRecord(); attempt++) await delay(150);
        assert.ok(fetchedRecord(), JSON.stringify(requests.slice(marker)));
        await wait(exists('.record-grid'));
        assert.ok(!requests.slice(marker).some(item => item.status >= 400), JSON.stringify(requests.slice(marker)));
        await screenshot(`${scope.toLowerCase()}-heading-refresh-1440`);
    }
    assert.ok(!requests.some(item => /matchingRequests|matchingProperties/.test(item.url)));
    console.log('PASS: both heading refreshes loaded the main record; no stock matcher request or API error.');

    const expected = `#RealEstateRequest/view/${requirement.id}`;
    await go(`#EliWorkspace/matchProperty/id=${property.id}`, exists(`.eli-match-card a[href="${expected}"]`));
    assert.equal(await evaluate("document.querySelectorAll('.eli-match-section h2').length"), 3);
    await screenshot('property-matcher-1440');
    await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: false});
    await screenshot('property-matcher-390');
    await cdp('Emulation.setDeviceMetricsOverride', {width: 1440, height: 900, deviceScaleFactor: 1, mobile: false});
    console.log('PASS: reverse matcher renders three groups and clickable matching requirement.');

    const stageField = 'select[data-name="eliStage"]';
    const pipelineField = 'select[data-name="eliPipeline"]';
    const choose = (selector, value) => evaluate(`(() => {
        const el = document.querySelector(${q(selector)});
        if (el.selectize) el.selectize.setValue(${q(value)});
        else { el.value = ${q(value)}; el.dispatchEvent(new Event('change', {bubbles:true})); }
        return true;
    })()`);
    for (const pipeline of pipelines) {
        await go('#Opportunity/create', exists(stageField));
        await choose(pipelineField, pipeline);
        await wait(`JSON.stringify([...document.querySelector(${q(stageField)}).options].map(o => o.value)) === ${q(JSON.stringify(stages))}`);
        await choose(stageField, stage);
        const name = `FAKE Hark UI Create ${pipeline} ${suffix}`;
        await evaluate(`(() => {const input = document.querySelector('input[data-name="name"]');
            input.value = ${q(name)}; input.dispatchEvent(new Event('input', {bubbles:true})); return true; })()`);
        await click('button[data-action="save"]');
        await wait(`location.hash.startsWith('#Opportunity/view/')`);
        const id = await evaluate("location.hash.split('/').at(-1)");
        cleanup.unshift(`Opportunity/${id}`);
        assert.equal((await api(`Opportunity/${id}`)).eliStage, stage);
    }
    for (const record of [deal, emptyDeal]) {
        const detail = `.eli-opportunity-stages button[data-stage="${stage}"]`;
        await go(`#Opportunity/view/${record.id}`, `${exists(detail)} && !document.querySelector(${q(detail)}).disabled`);
        await click(detail);
        await wait(`document.querySelector(${q(detail)}).getAttribute('aria-pressed') === 'true'`);
        assert.equal((await api(`Opportunity/${record.id}`)).eliStage, stage);
    }
    for (const [i, record] of [deal, emptyDeal].entries()) {
        const path = `Opportunity/${record.id}`;
        const reset = () => api(path, {eliStage: 'New leads'}, 'PUT');
        await reset();
        await go(`#Opportunity/edit/${record.id}`, exists(stageField));
        await choose(stageField, stage);
        await click('button[data-action="save"]');
        await wait(`location.hash === ${q('#Opportunity/view/' + record.id)}`);
        assert.equal((await api(path)).eliStage, stage);
        await reset();
        await go('#Opportunity', exists('.ep-tabs button'));
        await evaluate(`[...document.querySelectorAll('.ep-tabs button')].find(b => b.textContent === ${q(pipelines[i])}).click(); true`);
        const card = `.ep-column[data-stage="New leads"] .ep-card:has(a[href="#Opportunity/view/${record.id}"])`;
        const submitted = `.ep-column[data-stage="${stage}"] .ep-card:has(a[href="#Opportunity/view/${record.id}"])`;
        await wait(exists(card));
        await evaluate('window.confirm = () => true; true');
        await choose(`${card} select`, stage);
        await wait(exists(submitted));
        assert.equal((await api(path)).eliStage, stage);
        await reset();
        await go(`#Opportunity/view/${record.id}`, exists('.eli-opportunity-stages'));
        await go('#Opportunity', exists(card));
        await evaluate(`(() => {
            const dataTransfer = new DataTransfer();
            document.querySelector(${q(card)}).dispatchEvent(new DragEvent('dragstart', {dataTransfer, bubbles: true}));
            document.querySelector(${q(`.ep-column[data-stage="${stage}"]`)}).dispatchEvent(new DragEvent('drop', {dataTransfer, bubbles: true}));
            return true;
        })()`);
        await wait(exists(submitted));
        assert.equal((await api(path)).eliStage, stage);
    }
    console.log('PASS: both pipelines saved Properties submitted directly from create, detail selector, stage field, Move menu and drag.');

    for (const [scope, field] of [['RealEstateProperty', 'eliOffering'], ['RealEstateRequest', 'eliTransaction']]) {
        const cell = `.modal .cell[data-name="${field}"]`;
        await click(`a[data-action="quickCreate"][data-name="${scope}"]`);
        await wait(exists(`${cell} select`));
        await wait(`document.querySelector(${q(`${cell} .required-sign`)})?.getClientRects().length > 0`);
        assert.ok(await evaluate(`[...document.querySelector(${q(`${cell} select`)}).options].some(o => o.value === 'Unknown')`));
        await click('.modal button[data-action="save"]');
        await wait(`!!document.querySelector(${q(`${cell}.has-error, ${cell} .has-error, ${cell} .validation-message`)})`);
        await screenshot(`${scope.toLowerCase()}-quick-create-1440`);
        await click('.modal button[data-action="cancel"], .modal button.close');
        await wait(`!${exists(cell)}`);
    }
    console.log('PASS: both native quick-create modals show the Deal Type dropdown, Unknown, asterisk and inline blank error.');
} finally {
    ws.close();
    await fetch(`${debug}/json/close/${tab.id}`).catch(() => {});
    for (const path of cleanup) await api(path, null, 'DELETE');
}
