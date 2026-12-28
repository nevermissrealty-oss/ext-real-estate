import assert from 'node:assert/strict';
import {mkdir, writeFile} from 'node:fs/promises';
import {resolve} from 'node:path';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use the isolated loopback fixture.');
const site = `http://127.0.0.1:${Number(process.env.ELI_FIXTURE_PORT || 8490)}`;
const debug = `http://127.0.0.1:${Number(process.env.ELI_CDP_PORT || 9490)}`;
const password = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(password);
const output = resolve('eli-industrial-crm/tests/evidence/enrich-live-dec28');
await mkdir(output, {recursive: true});
const auth = {'Espo-Authorization': Buffer.from(`admin:${password}`).toString('base64')};
const get = async path => {
    const response = await fetch(`${site}/api/v1/${path}`, {headers: auth});
    assert.equal(response.status, 200, path);
    return response.json();
};
const config = await get('EliLoopNet/access');
assert.match(config.extensionId, /^[a-p]{32}$/);
assert.equal(config.installUrl, null, 'This test exercises the no-setting fallback');
const {eligible} = await get('EliLoopNet/list');
assert.ok(eligible.length, 'Seed a synthetic Property with a complete address and a blank spec.');
const record = eligible[0].id;

const tab = await fetch(debug + '/json/new?about:blank', {method: 'PUT'}).then(response => response.json());
const socket = new WebSocket(tab.webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let seq = 0;
const pending = new Map();
const writes = [];
socket.onmessage = ({data}) => {
    const packet = JSON.parse(data);
    if (packet.method === 'Network.requestWillBeSent') {
        const {request} = packet.params;
        if (request.method === 'POST' && request.url.includes('/EliLoopNet/')) writes.push(request.url);
    }
    const entry = pending.get(packet.id);
    if (!entry) return;
    pending.delete(packet.id);
    if (packet.error) entry.reject(new Error(packet.error.message));
    else entry.resolve(packet.result);
};
const cdp = (method, params = {}) => new Promise((resolve, reject) => {
    pending.set(++seq, {resolve, reject});
    socket.send(JSON.stringify({id: seq, method, params}));
});
const evaluate = async expression => {
    const reply = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (reply.exceptionDetails) throw new Error(reply.exceptionDetails.exception?.description ?? expression);
    return reply.result.value;
};
const q = JSON.stringify;
const wait = async expression => {
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(expression)) return;
        await new Promise(resolve => setTimeout(resolve, 220));
    }
    throw new Error(`${expression}\n${await evaluate('document.body.innerText.slice(0, 1300)')}`);
};
const go = async (hash, expression) => {
    await evaluate(`location.hash = ${q(hash)}; true`);
    await wait(expression);
};
const click = (label, selector = 'button') => evaluate(
    `[...document.querySelectorAll(${q(selector)})].find(node => node.textContent.trim() === ${q(label)}).click()`);
const screenshot = async file => {
    await evaluate('document.fonts.ready.then(() => true)');
    const {data} = await cdp('Page.captureScreenshot', {format: 'png', fromSurface: true});
    await writeFile(resolve(output, file + '.png'), Buffer.from(data, 'base64'));
};
const viewport = (width, mobile) => cdp('Emulation.setDeviceMetricsOverride',
    {width, height: 950, deviceScaleFactor: 1, mobile});
const connector = '[data-role=enrichment-connection]';
const hasText = (selector, text) => `document.querySelector(${q(selector)})?.innerText.includes(${q(text)})`;

try {
    await cdp('Network.enable');
    await viewport(1440, false);
    await cdp('Page.navigate', {url: site + '/#EliConnectors'});
    await wait(`document.querySelector('input[type=password]') || document.querySelector('#navbar')`);
    if (await evaluate(`Boolean(document.querySelector('input[type=password]'))`)) {
        await evaluate(`(() => {
            const pass = document.querySelector('input[type=password]');
            const form = pass.closest('form');
            form.querySelector('input:not([type=password])').value = 'admin';
            pass.value = ${q(password)};
            form.querySelector('button[type=submit], input[type=submit]').click();
        })()`);
        await wait(`document.querySelector('#navbar')`);
    }
    await go('#EliConnectors', hasText(connector, 'Not connected.'));
    assert.equal(await evaluate(`document.querySelectorAll('${connector} input').length`), 0);
    await screenshot('connectors-before-allow');
    await go(`#RealEstateProperty/view/${record}`, `document.querySelector('a.eli-fill-missing[href]')`);
    const aboveFold = `(() => {
        const link = document.querySelector('a.eli-fill-missing[href]');
        if (!link) return false;
        const r = link.getBoundingClientRect();
        return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth;
    })()`;
    assert.equal(await evaluate(aboveFold), true);
    await screenshot('property-action-desktop');
    await viewport(390, true);
    assert.equal(await evaluate('innerWidth'), 390);
    assert.equal(await evaluate(aboveFold), true);
    await screenshot('property-action-390px');
    await click('Fill missing info', 'a.eli-fill-missing');
    await wait(`Array.from(document.querySelectorAll('button')).some(b => b.textContent === 'Fill missing info' && !b.disabled)`);
    await click('Fill missing info');
    await wait(hasText('[data-role=loopnet-status]', 'click Allow'));
    assert.deepEqual(writes, [], 'Unpaired queue must not reserve quota or stage data');
    await go('#EliConnectors', hasText(connector, 'Not connected.'));
    await click('Allow', `${connector} button`);
    await wait(hasText(connector, 'Connected. Public source access'));
    await viewport(1440, false);
    await screenshot('connectors-native-paired');
    await go(`#EliConnectors/loopnet/id=${record}`, `Array.from(document.querySelectorAll('button')).some(b => b.textContent === 'Resume' && !b.hidden)`);
    assert.deepEqual(writes, [], 'Native ping and reconnect do not make lookup writes');
    console.log('NATIVE loopback: installed build paired with Allow and no ID; unpaired queue survived and reserved no quota; desktop and 390px actions visible.');
    console.log('LIVE provider lookups were not run.');
} finally {
    socket.close();
    await fetch(`${debug}/json/close/${tab.id}`).catch(() => {});
}
