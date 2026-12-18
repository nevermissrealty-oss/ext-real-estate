import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture.');
const port = Number(process.env.ELI_FIXTURE_PORT);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const passwords = {
    admin: process.env.ELI_FIXTURE_PASSWORD,
    'eli.fixture': process.env.ELI_APPROVER_PASSWORD,
    'broker.fixture': process.env.ELI_BROKER_PASSWORD,
};
async function call(path, {user = 'eli.fixture', body, method = body ? 'POST' : 'GET'} = {}) {
    assert.ok(passwords[user], 'Set the synthetic fixture password.');
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method,
        headers: {
            'Espo-Authorization': Buffer.from(user + ':' + passwords[user]).toString('base64'),
            'Content-Type': 'application/json',
        },
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, path + ': ' + (response.headers.get('X-Status-Reason') ?? ''));
    return response.json();
}

await call('EliWorkspace/seed', {user: 'admin', body: {}});
const choices = (scope, user) => call('EliWorkspace/choices?scope=' + scope, {user});
for (const user of ['eli.fixture', 'broker.fixture']) {
    const counts = await call('EliWorkspace/match-counts', {user});
    const requirements = await choices('RealEstateRequest', user);
    const reverse = {};
    for (const requirement of requirements) {
        const result = await call('EliWorkspace/matches?id=' + requirement.id, {user});
        assert.equal(counts.RealEstateRequest[requirement.id], result.matches.length, requirement.name);
        for (const {id} of result.matches) reverse[id] = (reverse[id] ?? 0) + 1;
    }
    assert.deepEqual({...counts.RealEstateProperty}, reverse);
}
console.log('PASS: batch matcher counts equal individual verdicts and reverse totals for two roles.');

const contactChoices = await choices('Contact');
const contact = contactChoices.find(row => row.name === 'FAKE Broker Contact 1');
assert.ok(contact?.company);
const quickSearch = await call('EliWorkspace/quick-log-search?kind=contact&q=' + encodeURIComponent(contact.company));
assert.ok(quickSearch.some(row => row.id === contact.id && row.company === contact.company));
const companyCounts = await call('EliWorkspace/company-counts');
const contactRecord = await call('Contact/' + contact.id);
assert.ok(companyCounts[contactRecord.accountId]?.eliPrimaryContactCount > 0);
console.log('PASS: picker company label, company-name search and company counts survive projected reads.');

const {user} = await call('App/user');
const property = await call('RealEstateProperty', {body: {
    name: 'FAKE Inventory Speed Regression', type: 'Warehouse', status: 'Available', eliOffering: 'Lease',
    addressStreet: '900 FAKE Speed Drive', addressCity: 'FAKE Speed Town', addressState: 'NJ',
    eliLatitude: 40.52, eliLongitude: -74.39, assignedUserId: user.id, teamsIds: [user.defaultTeamId],
}});
const image = await readFile(new URL('../src/files/client/custom/modules/eli-industrial-crm/res/fixture-warehouse.png', import.meta.url));
async function upload(name, field) {
    return call('Attachment', {body: {
        name, type: 'image/png', role: 'Attachment', parentType: 'RealEstateProperty', field, size: image.length,
        file: 'data:image/png;base64,' + image.toString('base64'),
    }});
}
const z = await upload('Z Warehouse.png', 'images');
const a = await upload('A Warehouse.png', 'images');
const other = await upload('Other field.png', 'images');
await call('RealEstateProperty/' + property.id, {method: 'PUT', body: {
    imagesIds: [z.id, a.id], eliDocks: 0, eliClearHeight: null,
}});
const target = await call('RealEstateProperty/' + property.id);
assert.equal(target.imagesIds.length, 2);
const inventory = await call('EliWorkspace/inventory');
const row = inventory.properties.find(item => item.id === property.id);
assert.equal(row.photoId, target.imagesIds[0]);
assert.notEqual(row.photoId, other.id);
assert.equal(row.eliDocks, 0);
assert.equal(row.eliClearHeight ?? null, null);
assert.equal(row.eliLatitude, target.eliLatitude);
assert.equal(row.eliLongitude, target.eliLongitude);
console.log('PASS: inventory preserves native first-photo ordering, exact location, and missing versus zero specs.');

const countAfterEdit = await call('EliWorkspace/match-counts');
const day = new Date().toISOString().slice(0, 10);
const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
const dates = new URLSearchParams({day, start: day + 'T00:00:00.000Z', end: tomorrow + 'T00:00:00.000Z'});
const home = await call('EliWorkspace/today?' + dates);
assert.ok(home.matches.length > 0);
for (const item of home.matches) assert.equal(item.total, countAfterEdit.RealEstateRequest[item.id]);
const earlier = new URLSearchParams({day: '2000-01-01', start: '2000-01-01T00:00:00.000Z', end: '2000-01-02T00:00:00.000Z'});
assert.deepEqual((await call('EliWorkspace/today?' + earlier)).matches, []);
console.log('PASS: Home counts current-day matches and excludes a day without new records.');

const opportunities = await call('EliOpportunityPipelines');
assert.ok(opportunities.deals.length > 0);
assert.ok(opportunities.deals.some(row => row.amount === null));
assert.equal((await call('Email?maxSize=1', {user: 'admin'})).list.length, 0);
assert.equal((await call('EliWorkspace/queue', {user: 'admin'})).filter(row => row.status === 'Sent').length, 0);
console.log('PASS: pipeline keeps unknown amounts null. Zero Email rows and zero Sent drafts.');
