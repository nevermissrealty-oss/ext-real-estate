import assert from 'node:assert/strict';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture.');
const port = Number(process.env.ELI_FIXTURE_PORT);
assert.ok(port > 1024 && port < 65536);
const passwords = {admin: process.env.ELI_FIXTURE_PASSWORD, 'eli.fixture': process.env.ELI_APPROVER_PASSWORD};
let checks = 0;
const check = (value, message) => { checks++; assert.ok(value, message); };
async function api(route, {body, user = 'eli.fixture', method = body ? 'POST' : 'GET'} = {}) {
    assert.ok(passwords[user]);
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${route}`, {
        method, headers: {'Espo-Authorization': Buffer.from(user + ':' + passwords[user]).toString('base64'),
            'Content-Type': 'application/json'}, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, `${route}: ${response.headers.get('X-Status-Reason')}`);
    return response.json();
}
await api('EliWorkspace/seed', {body: {}, user: 'admin'});
const {user} = await api('App/user');
const assigned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const suffix = Date.now().toString();
const name = 'FAKE Report Refresh ' + suffix;
const property = await api('RealEstateProperty', {body: {...assigned, name, addressStreet: name,
    addressCity: 'Eli Demo Town', type: 'Warehouse', status: 'Available', eliOffering: 'Lease', eliAvailableSf: 10000}});
const report = () => api('EliWorkspace/report?kind=missing');
const docks = data => data.rows.filter(row => row[1] === name && /docks/i.test(row[2]));
check(docks(await report()).length === 1, 'Missing data initially includes blank docks');
await api('RealEstateProperty/' + property.id, {method: 'PUT', body: {eliDocks: 4}});
check(docks(await report()).length === 0, 'Fresh report reflects updated docks');
await api('RealEstateProperty/' + property.id, {method: 'PUT', body: {eliDocks: null}});
check(docks(await report()).length === 1, 'Fresh report reflects docks becoming blank again');

const day = '2026-12-15', query = 'EliWorkspace/today?day=2026-12-15&start=2026-12-15T05:00:00.000Z&end=2026-12-16T05:00:00.000Z';
const tasks = {};
for (const [key, due, status] of [['overdue','2026-12-14','Not Started'], ['today',day,'Started'],
    ['future','2026-12-16','Not Started'], ['completed','2026-12-14','Completed'],
    ['canceled','2026-12-14','Canceled'], ['deferred','2026-12-14','Deferred']]) {
    tasks[key] = await api('Task', {body: {...assigned, name: `FAKE ${key} ${suffix}`, status, dateEndDate: due}});
}
const today = await api(query);
for (const key of ['overdue', 'today']) check(today.tasks.filter(x => x.id === tasks[key].id).length === 1, `${key} appears exactly once`);
for (const key of ['future', 'completed', 'canceled', 'deferred']) check(!today.tasks.some(x => x.id === tasks[key].id), `${key} is excluded`);
check(today.tasks.find(x => x.id === tasks.overdue.id)?.overdue === true, 'Past task is overdue');
check(today.tasks.find(x => x.id === tasks.today.id)?.overdue === false, 'Today task is not overdue');
const again = await api(query);
check(again.tasks.filter(x => x.id === tasks.overdue.id).length === 1, 'Repeated reads do not duplicate task alert');
await api('Task/' + tasks.overdue.id, {method: 'PUT', body: {status: 'Completed'}});
check(!(await api(query)).tasks.some(x => x.id === tasks.overdue.id), 'Completed task disappears');

const now = new Date(), utc = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate()));
const format = d => d.toISOString().slice(0, 10);
const cutoff = new Date(Date.UTC(utc.getUTCFullYear(), utc.getUTCMonth() + 8, 1));
cutoff.setUTCDate(Math.min(utc.getUTCDate(), new Date(Date.UTC(cutoff.getUTCFullYear(), cutoff.getUTCMonth() + 1, 0)).getUTCDate()));
const plus = (d, n) => new Date(d.getTime() + n * 86400000);
const cases = {};
for (const [key, endsOn, status, email] of [['today', format(utc), 'Leased', 'today@example.invalid'],
    ['cutoff', format(cutoff), 'Leased', 'cutoff@example.invalid'], ['outside', format(plus(cutoff, 1)), 'Leased', 'outside@example.invalid'],
    ['expired', format(plus(utc, -1)), 'Leased', 'expired@example.invalid'], ['available', format(utc), 'Available', 'available@example.invalid'],
    ['noemail', format(utc), 'Leased', null]]) {
    const street = `FAKE Alert ${key} ${suffix}`;
    const p = await api('RealEstateProperty', {user: 'admin', body: {...assigned, name: street, addressStreet: street,
        addressCity: 'Eli Demo Town', type: 'Warehouse', status, eliOffering: 'Lease'}});
    cases[key] = await api('EliLease', {user: 'admin', body: {...assigned, propertyId: p.id,
        tenantLegalName: `FAKE Tenant ${key}`, tenantContactEmail: email, endsOn}});
}
const run = () => api('EliLeaseExpiration', {body: {action: 'run'}});
const first = await run();
check(first.created === 2, 'Today and eight-month boundary produce two drafts');
check(first.noRecipient === 1, 'Missing recipient produces no draft');
const second = await run();
check(second.created === 0 && second.existing === 2, 'Repeated lease check creates no duplicates');
const board = await api('EliLeaseExpiration');
for (const key of ['today', 'cutoff']) check(board.rows.find(x => x.leaseId === cases[key].id)?.draftStatus === 'Draft in Approval Queue', `${key} draft exists`);
for (const key of ['outside', 'expired']) check(board.rows.find(x => x.leaseId === cases[key].id)?.draftStatus === 'No draft yet', `${key} has no draft`);
check(!board.rows.some(x => x.leaseId === cases.available.id), 'Available property is excluded');
check(board.rows.find(x => x.leaseId === cases.noemail.id)?.draftStatus === 'No recipient', 'Missing recipient is visible');
const queue = await api('EliWorkspace/queue', {user: 'admin'});
check(!queue.some(x => x.status === 'Sent'), 'No draft reached Sent');
check((await api('Email', {user: 'admin'})).list.length === 0, 'No Email rows');
console.log(`PASS: ${checks} report refresh, task and lease boundary, deduplication and no-send checks.`);
