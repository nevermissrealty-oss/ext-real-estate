import assert from 'node:assert/strict';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const port = Number(process.env.ELI_FIXTURE_PORT);
assert.ok(port >= 1024 && port <= 65535);
let checks = 0;
async function api(path, body, status = 200, user = 'eli.fixture') {
    const password = process.env[user === 'admin' ? 'ELI_FIXTURE_PASSWORD' : 'ELI_APPROVER_PASSWORD'];
    assert.ok(password);
    const r = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from(user + ':' + password).toString('base64'), 'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    checks++;
    assert.equal(r.status, status, path + ' ' + r.headers.get('X-Status-Reason'));
    return status === 200 ? r.json() : r.headers.get('X-Status-Reason');
}
const {user} = await api('App/user');
const owned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
for (const scope of ['RealEstateProperty', 'RealEstateRequest', 'Account', 'Contact']) {
    const reason = await api(scope, owned, 400);
    assert.match(reason || '', /name/i, scope);
}
for (const scope of ['RealEstateProperty', 'RealEstateRequest']) {
    const reason = await api(scope, {...owned, name: 'FAKE No deal type'}, 400);
    assert.match(reason || '', /deal type/i);
}
const suffix = Date.now();
const property = await api('RealEstateProperty', {...owned, name: 'FAKE SF format ' + suffix, eliOffering: 'Lease',
    eliAvailableSf: 66360, eliClearHeight: 28, eliDocks: 4, eliAskingRent: 14, eliRentBasis: 'USD/SF/year',
    type: 'Warehouse', addressCity: 'Edison', status: 'Available', eliLatitude: 40.5, eliLongitude: -74.4});
const requirement = await api('RealEstateRequest', {...owned, name: 'FAKE Size check ' + suffix,
    eliTransaction: 'Lease', eliTowns: 'Edison', eliMinSf: 55000, eliMaxSf: 75000});
assert.equal(requirement.name, 'FAKE Size check ' + suffix);
const matched = await api('EliWorkspace/matches?id=' + requirement.id);
assert.equal(matched.matches.find(row => row.id === property.id)?.availableSf, 66360);
const report = await api('EliWorkspace/report?kind=property&id=' + property.id);
assert.ok(report.rows.some(([label, value]) => label === 'Available SF' && value === '66,360 SF'));
assert.ok(report.rows.some(([, value]) => /\$14\.00\/SF\/yr/.test(value)));
assert.ok(report.rows.some(([, value]) => value === '28 ft'));
await api('Contact', {...owned, lastName: 'FAKE Email ' + suffix, emailAddress: `warehouse-operations-${suffix}@example.invalid`});
await api('Account', {...owned, name: 'FAKE Company ' + suffix});

const input = {kind: 'opportunities', file: 'fake-opportunities.csv',
    contents: 'Opportunity Name,Monetary Value,Pipeline,Stage,Company Name\n' +
        `FAKE Amount ${suffix},12345,Tenant & Buyer Representation,New Leads,FAKE Company ${suffix}\n` +
        `FAKE Blank ${suffix},,Tenant & Buyer Representation,New Leads,FAKE Company ${suffix}\n`};
const preview = await api('EliSpreadsheetImport/preview', input, 200, 'admin');
assert.equal(preview.mapping.amount, 'Monetary Value');
assert.deepEqual(preview.rows.flatMap(row => row.errors), []);
const batch = await api('EliSpreadsheetImport/apply', {...input, token: preview.token, reviewId: preview.reviewId,
    expires: preview.expires, confirmed: true}, 200, 'admin');
assert.equal(batch.counts.created, 2);
const board = await api('EliOpportunityPipelines', undefined, 200, 'admin');
assert.equal(Number(board.deals.find(row => row.name === 'FAKE Amount ' + suffix)?.amount), 12345);
assert.equal(board.deals.find(row => row.name === 'FAKE Blank ' + suffix)?.amount, null);
await api('EliSpreadsheetImport/undo', {id: batch.id}, 200, 'admin');
const email = await api('Email', undefined, 200, 'admin');
assert.equal(email.list.length, 0);
assert.ok((await api('EliWorkspace/queue')).every(row => row.status !== 'Sent'));
console.log(`PASS: ${checks} API responses plus create, matcher, report units, amount mapping, and no-send assertions.`);
