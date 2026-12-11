import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

const port = Number(process.env.ELI_FIXTURE_PORT ?? 8358);
const credentials = {admin: process.env.ELI_FIXTURE_PASSWORD, 'eli.fixture': process.env.ELI_APPROVER_PASSWORD};
const stamp = Date.now().toString().slice(-8);
async function api(route, {body, user = 'eli.fixture', method = body ? 'POST' : 'GET', expected = 200} = {}) {
    assert.ok(credentials[user], 'Synthetic fixture credentials required.');
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${route}`, {
        method, headers: {'Espo-Authorization': Buffer.from(user + ':' + credentials[user]).toString('base64'),
            'Content-Type': 'application/json'}, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, route + ' ' + (response.headers.get('X-Status-Reason') ?? ''));
    return expected === 200 ? response.json() : null;
}
const board = () => api('EliLeaseExpiration');
const command = (action, body = {}, user) => api('EliLeaseExpiration', {body: {action, ...body}, user});
const date = months => {
    const now = new Date();
    const target = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + months, 1));
    target.setUTCDate(Math.min(now.getUTCDate(), new Date(Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0)).getUTCDate()));
    return target.toISOString().slice(0, 10);
};
await api('EliWorkspace/seed', {user: 'admin', body: {}});
const {user} = await api('App/user');
const assigned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const starting = (await board()).counts;
const cases = {};
for (const [key, month, email] of [
    ['within8', 8, 'eight@example.invalid'], ['within12', 10, 'ten@example.invalid'],
    ['over12', 14, 'later@example.invalid'], ['expired', -1, 'past@example.invalid'],
    ['missingDate', null, 'missingdate@example.invalid'], ['missingEmail', 4, null],
    ['switch', 6, 'switch@example.invalid'],
]) {
    const street = `FAKE Lease Board ${stamp} ${key}`;
    const property = await api('RealEstateProperty', {user: 'admin', body: {
        ...assigned, name: street, addressStreet: street, addressCity: 'Eli Demo Town', status: key === 'switch' ? 'Available' : 'Leased',
        type: 'Warehouse', eliOffering: 'Lease', eliAvailableSf: 24000, eliDivisibility: 'Whole', eliDocks: 4, eliClearHeight: 32,
    }});
    const lease = await api('EliLease', {user: 'admin', body: {
        ...assigned, propertyId: property.id, tenantLegalName: `FAKE Tenant ${key} ${stamp}`, tenantContactName: 'FAKE Contact',
        tenantContactEmail: email, endsOn: month == null ? null : date(month), leasedSf: 18000,
    }});
    cases[key] = {property, lease, street};
}
const initial = await board();
const included = initial.rows.filter(row => Object.values(cases).some(({lease}) => row.leaseId === lease.id));
assert.equal(included.length, 6);
for (const [key, delta] of Object.entries({within8: 2, within12: 1, over12: 1, expired: 1, missingDate: 1, missingEmail: 1})) {
    assert.equal(initial.counts[key] - starting[key], delta, key);
    assert.ok(included.find(row => row.leaseId === cases[key].lease.id).buckets.includes(key), key);
}
assert.equal(included.find(row => row.leaseId === cases.missingDate.lease.id).endsOn, null);
const first = await command('run');
assert.equal(first.created, 1);
assert.equal(first.noRecipient, 1);
assert.equal((await command('run')).created, 0);
const draft = (await board()).rows.find(row => row.leaseId === cases.within8.lease.id);
assert.equal(draft.draftStatus, 'Draft in Approval Queue');
assert.equal((await board()).rows.find(row => row.leaseId === cases.missingEmail.lease.id).draftStatus, 'No recipient');
const queued = (await api('EliWorkspace/queue')).find(row => row.id === draft.draftId);
assert.match(queued.body, /start looking for space/);
const approved = await api('EliWorkspace/decision', {body: {id: queued.id, revision: queued.revision, decision: 'Approve'}});
assert.equal(approved.status, 'Approved (dry run)');
assert.equal((await board()).rows.find(row => row.leaseId === draft.leaseId).draftStatus, 'Approved');
assert.ok((await api('EliWorkspace/queue')).every(row => row.status !== 'Sent'));

const setStatus = (item, status) => api('RealEstateProperty/' + item.property.id, {user: 'admin', method: 'PUT', body: {status}});
await setStatus(cases.switch, 'Leased');
assert.ok((await board()).rows.some(row => row.leaseId === cases.switch.lease.id));
const requirements = await api('EliWorkspace/choices?scope=RealEstateRequest');
const match = await api('EliWorkspace/matches?id=' + requirements.find(row => row.name === 'FAKE Requirement 1').id);
assert.ok(!match.matches.some(row => row.id === cases.switch.property.id));
await setStatus(cases.switch, 'Available');
assert.ok(!(await board()).rows.some(row => row.leaseId === cases.switch.lease.id));
assert.equal((await command('run')).created, 0);
await setStatus(cases.switch, 'Leased');
assert.equal((await command('run')).created, 1);

const newAddress = `FAKE Import Address ${stamp}`;
const csv = 'Address,Tenant,Tenant Contact Name,Tenant Email,Lease Expiry Date,Leased SF\n' +
    `${newAddress},FAKE New Tenant,FAKE New Contact,new@example.invalid,${date(18)},15000\n` +
    `${cases.over12.street},FAKE Tenant over12 ${stamp},FAKE Updated Contact,later@example.invalid,${date(14)},19000\n` +
    `${newAddress},FAKE New Tenant,FAKE New Contact,new@example.invalid,${date(18)},15000\n` +
    'FAKE error,,FAKE Contact,bad-email,invalid-date,0\n';
const preview = await command('preview', {csv}, 'admin');
assert.deepEqual(preview.counts, {new: 1, updated: 1, duplicate: 1, error: 1});
assert.equal(preview.mapping.expiry, 'Lease Expiry Date');
assert.ok(preview.rows[3].flags.length >= 3);
assert.ok(!(await board()).rows.some(row => row.property === newAddress));
const batch = await command('apply', {csv, token: preview.token, accept: true}, 'admin');
const imported = (await board()).rows.find(row => row.property === newAddress);
assert.ok(imported.leaseId);
assert.equal(imported.leasedSf, 15000);
assert.equal((await api('RealEstateProperty/' + imported.propertyId)).status, 'Leased');
assert.equal((await board()).rows.find(row => row.leaseId === cases.over12.lease.id).leasedSf, 19000);
await api('EliLeaseExpiration', {user: 'admin', expected: 409, body: {action: 'apply', csv, token: preview.token, accept: true}});
const undone = await command('undo', {batchId: batch.batchId, accept: true}, 'admin');
assert.equal(undone.restored, 1);
assert.ok(!(await board()).rows.some(row => row.propertyId === imported.propertyId));
assert.equal((await board()).rows.find(row => row.leaseId === cases.over12.lease.id).leasedSf, 18000);
if (process.env.ELI_TEST_LEASE_WORKBOOK) {
    const workbook = (await readFile(process.env.ELI_TEST_LEASE_WORKBOOK)).toString('base64');
    const xlsx = await command('preview', {workbook, sheet: 'Leases'}, 'admin');
    assert.equal(xlsx.mapping.address, 'Address');
    assert.ok(xlsx.rows.length > 0);
}
console.log('PASS: exact expiry buckets, leased-only scheduler and matcher, idempotent drafts, approval, preview/apply/undo, and file mapping.');
