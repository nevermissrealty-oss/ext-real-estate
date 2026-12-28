import assert from 'node:assert/strict';
import {lookupAll, searchUrl, selectCandidate, sameAddress, fetchDelay} from '../loopnet-extension/lookup.mjs';
import {parseSpecs} from '../loopnet-extension/specs.mjs';
import {providerDomains} from '../loopnet-extension/sources.mjs';
import {execFileSync} from 'node:child_process';
import {mkdtemp, readFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';

const element = textContent => ({textContent});
const anchor = (textContent, href, rel = '') => ({textContent, getAttribute: name => ({href, rel})[name]});
const sample = ({title = '', links = [], fields = {}, heading = ''} = {}) => ({
    textContent: title,
    querySelector: selector => selector === 'title' ? element(title) : null,
    querySelectorAll: selector => {
        if (selector === 'a[href]') return links;
        if (selector === 'tr') return Object.entries(fields).map(([label, value]) => ({
            querySelectorAll: () => [element(label), element(value)],
        }));
        return selector.startsWith('h1') ? [element(heading)] : [];
    },
});
const cases = [
    {street: '699 Kapkowski Rd', town: 'Elizabeth'},
    {street: '60 Kingsbridge Road', town: 'Piscataway'},
    {street: '42 FAKE Test Court', town: 'Edison'},
    {street: '43 FAKE Test Court', town: 'Edison'},
    {street: '44 FAKE Test Court', town: 'Edison'},
].map(address => ({...address, state: 'NJ', zip: ''}));

for (const address of cases) {
    const requests = [];
    const first = searchUrl('cbre.com', address);
    const second = first + '&page=2';
    const exact = 'https://www.cbre.com/properties/' + address.street.toLowerCase().replaceAll(' ', '-');
    const near = exact + '-next-door';
    const page = (street, fields = {}) => sample({title: `${street}, ${address.town}, NJ 08817`, heading: 'Warehouse For Lease',
        fields: {'Building Size': '44,000 SF', 'Available SF': '14,000 SF', 'Asking rent': '$14/SF/YR', ...fields}});
    const pages = {[first]: sample({links: [anchor('Next', second, 'next')]}),
        [second]: sample({links: [anchor(address.street, near), anchor(address.street, exact)]}),
        [near]: page(address.street.replace(/^\d+/, '9999')), [exact]: page(address.street)};
    const result = await lookupAll(address, new AbortController().signal, {
        domains: ['cbre.com', 'crexi.com', 'commercialsearch.com', 'loopnet.com'],
        random: () => 0.5,
        pause: async ms => assert.equal(ms, 11500),
        load: async url => { requests.push(url); return pages[url] ?? null; },
    });
    assert.deepEqual(requests, [first, second, near, exact]);
    assert.equal(result.candidate.source, exact);
    assert.equal(result.candidate.specs.eliAskingRent, 14);
    assert.equal(result.outcomes.find(row => row.url === near).status, 'rejected');
    assert.equal(result.outcomes.find(row => row.url.includes('crexi.com')).status, 'skipped');
}
assert.deepEqual(providerDomains.slice(-3), ['crexi.com', 'commercialsearch.com', 'loopnet.com']);
assert.equal(fetchDelay(() => 0), 8000);
assert.equal(fetchDelay(() => 0.99999), 15000);
assert.equal(sameAddress({...cases[0], street: '699 Kapkowski Road'}, cases[0]), true);
assert.equal(sameAddress({...cases[0], street: '6990 Kapkowski Road'}, cases[0]), false);
assert.equal(sameAddress({...cases[0], zip: '07712'}, {...cases[0], zip: '08817'}), false);
assert.equal(selectCandidate([{source: 'example', kind: 'off-market', address: cases[0], date: null}], cases[0]).status, 'stale');

const original = globalThis.fetch;
try {
    const calls = [];
    globalThis.fetch = async (url, options) => {
        calls.push(url);
        assert.equal(options.credentials, 'omit');
        assert.equal(options.redirect, 'manual');
        return new Response('', {status: url.includes('cbre.com') ? 403 : 404});
    };
    const result = await lookupAll(cases[0], new AbortController().signal, {domains: ['cbre.com', 'crexi.com'],
        pause: async () => {}});
    assert.equal(result.status, 'blocked');
    assert.deepEqual(calls.map(url => new URL(url).hostname), ['www.cbre.com']);
    assert.ok(result.outcomes.some(row => row.status === 'blocked'));
    assert.ok(result.outcomes.some(row => row.status === 'skipped'));
} finally {
    globalThis.fetch = original;
}

const specs = fields => parseSpecs((...labels) => labels.flatMap(label => fields[label] || []), true);
assert.deepEqual(specs({'exterior docks': ['6'], 'interior docks': ['2'], 'drive-in doors': ['1']}).specs,
    {eliDocks: 6, eliInteriorDocks: 2, eliDriveIns: 1});
const held = specs({'building size': ['100 SF'], 'available sf': ['200 SF'], 'sf': ['30 SF'],
    'clear height': ['18–24 ft'], 'loading docks': ['8 total'], 'exterior docks': ['6'], 'interior docks': ['2'],
    'lease rate': ['$13–15/SF/YR'], 'sale price': ['$500,000']});
assert.deepEqual(held.specs, {});
for (const value of ['100 SF', '18–24 ft', '8 total vs 6 vs 2', '$13–15/SF/YR', '$500,000', 'available 200 SF']) {
    assert.ok(held.notes.some(note => note.includes(value)), value);
}
for (const rent of ['Upon Request', '$12', '$12/month', '$12–15/SF/YR']) {
    assert.equal(specs({'asking rent': [rent]}).specs.eliAskingRent, undefined);
}
assert.equal(specs({'asking rent': ['$12/SF/YR'], 'property type': ['Retail']}).specs.eliAskingRent, undefined);
assert.equal(specs({'building size': ['100 SF', '200 SF']}).specs.eliBuildingSf, undefined);

const parent = await mkdtemp(join(tmpdir(), 'eli-enrich-test-'));
const directory = join(parent, 'extension');
execFileSync(process.execPath, [fileURLToPath(new URL('../loopnet-extension/configure.mjs', import.meta.url)),
    'https://crm.example.invalid', directory]);
const manifest = JSON.parse(await readFile(join(directory, 'manifest.json'), 'utf8'));
assert.equal(manifest.name, 'Eli CRM Property Enrichment');
assert.deepEqual(manifest.permissions, ['offscreen']);
const id = createHash('sha256').update(Buffer.from(manifest.key, 'base64')).digest('hex').slice(0, 32)
    .replace(/[a-f0-9]/g, hex => String.fromCharCode(97 + parseInt(hex, 16)));
const api = await readFile(new URL('../src/files/custom/Espo/Modules/EliIndustrialCRM/Api/LoopNet.php', import.meta.url), 'utf8');
assert.ok(api.includes(`BUNDLED_EXTENSION_ID = '${id}'`), 'Unpacked identity matches the CRM fallback');
const worker = await readFile(join(directory, 'worker.mjs'), 'utf8');
assert.doesNotMatch(worker, /onAlarm|alarms\.create|onStartup|refreshToken/);
const routes = await readFile(new URL('../src/files/custom/Espo/Modules/EliIndustrialCRM/Resources/routes.json', import.meta.url), 'utf8');
assert.doesNotMatch(routes, /ListingRefreshDevice/);
console.log('MOCKED: 5/5 exact-address lookups; provider order, pagination, challenge stop, delay bounds, contradictions and extension identity passed.');
