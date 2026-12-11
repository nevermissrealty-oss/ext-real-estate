import assert from 'node:assert/strict';

// Run against a disposable loopback installation with FixtureAddressGeocoder bound in the test copy.
const port = Number(process.env.ELI_GEOCODE_TEST_PORT ?? 8351);
const retryPort = Number(process.env.ELI_GEOCODE_RETRY_PORT ?? 8352);
const password = process.env.ELI_APPROVER_PASSWORD;
assert.ok(password);
async function request(path, body, method = body ? 'POST' : 'GET', server = port) {
    const response = await fetch(`http://127.0.0.1:${server}/api/v1/${path}`, {
        method,
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'),
            'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return response.json();
}
const route = 'RealEstateProperty';
const {user} = await request('App/user');
const make = (name, street, values = {}) => request(route, {
    name, assignedUserId: user.id, teamsIds: [user.defaultTeamId], addressStreet: street, addressCity: 'Edison', addressState: 'NJ', addressPostalCode: '00000',
    type: 'Warehouse', status: 'Available', eliOffering: 'Lease', eliAvailableSf: 40000, ...values,
});
const read = row => request(route + '/' + row.id);
const edit = (row, body) => request(route + '/' + row.id, body, 'PUT');
const coords = row => [row.eliLatitude ?? null, row.eliLongitude ?? null];
const rows = () => request('EliWorkspace/inventory').then(result => result.properties);
const retry = () => request('EliPropertyGeocode', {}, 'POST', retryPort);

const created = await make('FAKE Census map property', '100 FAKE Map Road');
assert.deepEqual(coords(await read(created)), [40.52, -74.39]);
assert.equal((await read(created)).eliGeocodeSource, 'US Census (Exact address match)');
assert.ok((await read(created)).eliGeocodedAt);
await edit(created, {addressStreet: '200 FAKE Map Road'});
assert.deepEqual(coords(await read(created)), [40.53, -74.38]);
await edit(created, {addressStreet: '999 FAKE Unknown Map Road'});
assert.deepEqual(coords(await read(created)), [null, null]);
assert.match((await read(created)).eliGeocodeStatus, /Missing.*no exact/);
const unmatched = await make('FAKE no map location', '998 FAKE Unknown Map Road');
assert.deepEqual(coords(await read(unmatched)), [null, null]);
const manual = await make('FAKE manual location', '997 FAKE Unknown Map Road', {eliLatitude: 40.54, eliLongitude: -74.37});
assert.equal((await read(manual)).eliGeocodeSource, 'Manual coordinates');
await edit(manual, {eliAvailableSf: 45000});
assert.deepEqual(coords(await read(manual)), [40.54, -74.37]);
await edit(manual, {addressStreet: '999 FAKE Unknown Map Road'});
assert.deepEqual(coords(await read(manual)), [null, null]);

const backfill = await make('FAKE bulk backfill', '300 FAKE Backfill Map Road');
const failure = await make('FAKE unavailable geocoder', '400 FAKE Backfill Failure Road');
assert.deepEqual(coords(await read(backfill)), [null, null]);
assert.match((await read(failure)).eliGeocodeStatus, /Missing.*unavailable/);
const candidates = (await rows()).filter(row => row.addressStreet && row.addressCity && row.addressState &&
    coords(row).includes(null));
const counts = await retry();
assert.equal(counts.located, 1);
assert.equal(counts.error, 1);
assert.equal(counts.noMatch, candidates.length - 2);
assert.equal(counts.skipped, 0);
assert.deepEqual(coords(await read(backfill)), [40.52, -74.39]);
const firstTimestamp = (await read(backfill)).eliGeocodedAt;
const second = await retry();
assert.equal(second.located, 0);
assert.equal(second.noMatch, counts.noMatch);
assert.equal(second.error, counts.error);
assert.equal((await read(backfill)).eliGeocodedAt, firstTimestamp);
for (const [name, status, offering] of [['FAKE Sale Pin', 'Available', 'Sale'], ['FAKE Lease Pin', 'Available', 'Lease'],
    ['FAKE Leased Pin', 'Leased', 'Lease']]) {
    const row = await make(name, '100 FAKE Map Road', {status, eliOffering: offering});
    assert.deepEqual(coords(await read(row)), [40.52, -74.39]);
}
console.log('PASS: exact create, unmatched save, moved and cleared pins, manual preservation, mixed batch counts and repeat.');
