import assert from 'node:assert/strict';
import {lookup, lookupAll, observe, selectCandidate} from '../loopnet-extension/lookup.mjs';
import {refreshBatch} from '../loopnet-extension/refresh.mjs';
import {execFileSync} from 'node:child_process';
import {mkdtemp, readFile, rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';

const address = {street: '42 FAKE Test Court', town: 'Edison', state: 'NJ', zip: '08817'};
const now = new Date('2026-12-21T00:00:00Z');
const active = {source: 'https://www.loopnet.com/Listing/42-fake-test-ct/000001', kind: 'listing',
    address: {...address, street: '42 FAKE Test Ct.'}};
const old = {...active, source: 'https://www.loopnet.com/property/42-fake-test-ct/000001', kind: 'off-market', date: '2023-12-21'};
const recent = {...old, date: '2024-10-21'};
assert.equal(selectCandidate([active, recent], address, now).candidate, active);
assert.equal(selectCandidate([active, {...active, source: active.source + '1'}], address, now).status, 'ambiguous');
assert.equal(selectCandidate([old], address, now).status, 'stale');
assert.equal(selectCandidate([{...old, date: null}], address, now).status, 'stale');
assert.equal(selectCandidate([recent], address, now).candidate, recent);
assert.equal(selectCandidate([{...active, address: {...address, town: 'Other'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([{...active, address: {...address, zip: '07712'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([{...active, address: {...address, street: '420 FAKE Test Court'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([active, {...active}], address, now).status, 'match');

const original = globalThis.fetch;
try {
    for (const code of [401, 403, 429]) {
        let calls = 0;
        globalThis.fetch = async (url, options) => {
            calls++;
            assert.equal(new URL(url).origin, 'https://www.loopnet.com');
            assert.equal(options.credentials, 'omit');
            assert.equal(options.redirect, 'manual');
            return new Response('', {status: code});
        };
        assert.deepEqual(await lookup(address, new AbortController().signal), {status: 'blocked'});
        assert.equal(calls, 1, 'Blocked responses do not trigger an alternate lookup.');
    }
    globalThis.fetch = async () => { throw new Error('Unexpected call'); };
    const cancelled = new AbortController();
    cancelled.abort();
    assert.equal((await lookup(address, cancelled.signal)).status, 'cancelled');
} finally { globalThis.fetch = original; }

const element = textContent => ({textContent});
const anchor = (label, href) => ({textContent: label, getAttribute: name => name === 'href' ? href : null});
const sample = ({title = '', links = [], fields = {}, heading = '', password = false}) => ({
    textContent: title,
    querySelector: selector => selector === 'title' ? element(title) :
        password && selector.includes('input[type="password"]') ? {} : null,
    querySelectorAll: selector => {
        if (selector === 'a[href]') return links;
        if (selector === 'tr') return Object.entries(fields).map(([label, value]) => ({
            querySelectorAll: () => [element(label), element(value)],
        }));
        return selector.startsWith('h1') ? [element(heading)] : [];
    },
});
const broker = 'https://www.cbre.com/properties/42-fake-test-ct';
const recentDate = new Date().toISOString().slice(0, 10);
const makeListing = fields => sample({title: '42 FAKE Test Court, Edison, NJ 08817', heading: 'Warehouse For Lease',
    fields: {'Last Updated': recentDate, 'Building Size': '44,000 SF', ...fields}});
const pages = {
    'https://www.cbre.com/': sample({links: [anchor('Properties', '/properties')]}),
    'https://www.cbre.com/properties': sample({links: [anchor('42 FAKE Test Court', '/properties/42-fake-test-ct')]}),
    [broker]: makeListing({'Available SF': '14,000 SF', 'Asking rent': '$14 /SF/YR'}),
    'https://www.colliers.com/': sample({title: 'Log in', password: true}),
};
const requests = [];
const forbidTabs = new Proxy({}, {get() { throw new Error('Listing lookups must never open or query a tab.'); }});
globalThis.chrome = {get tabs() { return forbidTabs; }};
globalThis.document = {createElement: tag => {
    assert.equal(tag, 'template');
    return {set innerHTML(url) { this.content = pages[url]; }};
}};
try {
    globalThis.fetch = async (url, options) => {
        requests.push(url);
        assert.equal(options.credentials, 'omit');
        if (url === 'https://www.jll.com/') return new Response('', {status: 403});
        return pages[url] ? new Response(url) : new Response('', {status: 404});
    };
    const found = await lookupAll(address, new AbortController().signal);
    assert.equal(found.status, 'match');
    assert.equal(found.candidate.source, broker);
    assert.equal(found.candidate.specs.eliAskingRent, 14);
    assert.ok(found.outcomes.some(row => row.domain === 'jll.com' && row.status === 'blocked'));
    assert.ok(found.outcomes.some(row => row.domain === 'colliers.com' && row.status === 'blocked'));
    assert.equal(requests.filter(url => url.startsWith('https://www.jll.com/')).length, 1);
    assert.equal(requests.filter(url => url.startsWith('https://www.colliers.com/')).length, 1);
    for (const [label, expected] of [['Sold', 'sold'], ['Leased', 'leased'], ['Off Market', 'off-market']]) {
        pages[broker] = makeListing({'Listing status': label, 'Sale Price': '$110,000'});
        const result = await observe(broker, address, new AbortController().signal);
        assert.equal(result.status, 'match');
        assert.equal(result.observation.market, expected);
        assert.equal(result.observation.specs.eliSaleTotal, undefined);
    }
    pages[broker] = makeListing({'Sale Price': '$110,000', 'Available SF': '12,000 SF'});
    assert.equal((await observe(broker, address, new AbortController().signal)).observation.specs.eliSaleTotal, 110000);
} finally {
    globalThis.fetch = original;
    delete globalThis.document;
    delete globalThis.chrome;
}

const temp = await mkdtemp(join(process.env.ELI_TEST_TEMP ?? tmpdir(), 'eli-listing-extension-'));
try {
    const output = join(temp, 'package');
    const origin = 'https://crm.example.invalid';
    execFileSync(process.execPath, [fileURLToPath(new URL('../loopnet-extension/configure.mjs', import.meta.url)), origin, output]);
    const manifest = JSON.parse(await readFile(join(output, 'manifest.json'), 'utf8'));
    const expected = ['loopnet.com', 'busselrealty.com', 'cbre.com', 'jll.com', 'cushmanwakefield.com', 'colliers.com',
        'newmark.com', 'lee-associates.com', 'kbcadvisors.com', 'hellerindustrial.com', 'greekdevelopment.com', 'centerpoint.com',
        'prologis.com', 'commercialsearch.com', 'commercialcafe.com', 'cityfeet.com', 'crexi.com'];
    assert.deepEqual(manifest.host_permissions.sort(), [
        ...expected.flatMap(host => [`https://${host}/*`, `https://www.${host}/*`]),
        ...['images', 'images1', 'images2', 'images3', 'images4'].map(host => `https://${host}.loopnet.com/*`),
        `${origin}/*`,
    ].sort());
    assert.deepEqual(manifest.externally_connectable.matches, [`${origin}/*`]);
    assert.deepEqual(manifest.permissions.sort(), ['alarms', 'offscreen', 'storage']);
    const existing = [];
    const api = async (url, request) => {
        assert.equal(new URL(url).origin, origin);
        assert.equal(request.headers['X-Eli-Listing-Token'], 'synthetic-token');
        assert.equal(request.credentials, 'omit');
        if (request.method === 'GET') return Response.json({items: [{id: 'watch01', source: broker, address}], more: false});
        existing.push(JSON.parse(request.body));
        return Response.json({pending: true});
    };
    assert.deepEqual(await refreshBatch(origin, 'synthetic-token', async item => {
        assert.equal(item.source, broker);
        return {status: 'match', observation: {market: 'sold'}};
    }, api), {more: false});
    assert.deepEqual(existing, [{id: 'watch01', status: 'match', observation: {market: 'sold'}}]);
    assert.deepEqual(await refreshBatch(origin, 'revoked', () => assert.fail(), () => new Response('', {status: 403})), {revoked: true});

    let onMessage, onAlarm, created;
    const saved = {};
    globalThis.chrome = {
        get tabs() { return forbidTabs; },
        runtime: {
            onMessageExternal: {addListener: callback => { onMessage = callback; }},
            onStartup: {addListener() {}},
            getContexts: async () => [{contextType: 'OFFSCREEN_DOCUMENT'}],
            sendMessage: async message => {
                assert.equal(message.target, 'lookup');
                return {status: 'match'};
            },
        },
        storage: {local: {get: async () => saved, set: async values => Object.assign(saved, values)}},
        alarms: {create: async (name, values) => { created = {name, values}; }, onAlarm: {addListener: callback => { onAlarm = callback; }}},
    };
    try {
        await import(pathToFileURL(join(output, 'worker.mjs')).href);
        assert.equal(typeof onAlarm, 'function');
        assert.equal(onMessage({service: 'eli-loopnet', type: 'lookup'}, {origin: 'https://other.example.invalid'}, () => assert.fail()), undefined);
        const sender = {origin, url: `${origin}/#EliConnectors/loopnet`};
        assert.deepEqual(await new Promise(resolve => onMessage({service: 'eli-loopnet', type: 'configure', token: 'a'.repeat(64)}, sender, resolve)),
            {status: 'ready', weekly: true});
        assert.equal(created.values.periodInMinutes, 10080);
        assert.deepEqual(await new Promise(resolve => onMessage({service: 'eli-loopnet', type: 'lookup',
            job: '01234567-1234-1234-1234-012345678901', address}, sender, resolve)), {status: 'match'});
    } finally { delete globalThis.chrome; }
} finally { await rm(temp, {recursive: true, force: true}); }
console.log('PASS: exact, ambiguous, stale, blocked/login without tabs, broker, sold/leased/off-market/price, weekly queue and exact manifest permissions.');
