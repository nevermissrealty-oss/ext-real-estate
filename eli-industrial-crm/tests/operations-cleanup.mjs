import assert from 'node:assert/strict';

const port = Number(process.env.ELI_FIXTURE_PORT);
const filterPort = Number(process.env.ELI_FIXTURE_FILTER_PORT);
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
assert.ok(port >= 1024 && port <= 65535 && filterPort >= 1024 && filterPort <= 65535);
const users = {
    admin: ['admin', process.env.ELI_FIXTURE_PASSWORD],
    eli: ['eli.fixture', process.env.ELI_APPROVER_PASSWORD],
    reviewer: ['reviewer.fixture', process.env.ELI_BROKER_PASSWORD],
    broker: ['broker.fixture', process.env.ELI_BROKER_PASSWORD],
};
let checks = 0;
const equal = (...args) => { checks++; assert.equal(...args); };
async function request(path, {user = 'eli', method = 'GET', body, status = 200, server = port} = {}) {
    const pair = users[user];
    if (pair) assert.ok(pair[1]);
    const headers = {'Content-Type': 'application/json'};
    if (pair) headers['Espo-Authorization'] = Buffer.from(pair.join(':')).toString('base64');
    const response = await fetch(`http://127.0.0.1:${server}/api/v1/${path}`, {
        method, headers, body: body === undefined ? undefined : JSON.stringify(body),
    });
    equal(response.status, status, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return status === 200 ? response.json() : null;
}
const post = (path, body, options = {}) => request(path, {...options, body, method: 'POST'});
const {user} = await request('App/user');
const assigned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const today = new Date().toISOString().slice(0, 10);
const query = new URLSearchParams({day: today, start: today + 'T00:00:00.000Z',
    end: new Date(Date.parse(today) + 86400000).toISOString()});
const home = 'EliWorkspace/today?' + query;
const report = 'EliWorkspace/report?kind=missing';
for (const actor of ['admin', 'eli', 'reviewer', 'broker']) {
    const allowed = actor !== 'broker';
    equal((await request('EliWorkspace/summary', {user: actor})).canViewOperations, allowed);
    for (const path of [home, report, 'EliWorkspace/report-pdf?kind=missing', 'EliLeaseExpiration']) {
        await request(path, {user: actor, status: allowed ? 200 : 403});
    }
}
await request(report, {user: 'anonymous', status: 401});
await post('EliWorkspace/report-packet', {}, {user: 'broker', status: 403});
await request('EliWorkspace/report?kind=commission', {user: 'reviewer', status: 403});
await post('EliLeaseExpiration', {action: 'run'}, {user: 'reviewer', status: 403});
await post('EliWorkspace/lease-preview', {}, {user: 'reviewer', status: 403});

const run = Date.now().toString();
const task = await post('Task', {...assigned, name: 'Synthetic acknowledgement ' + run, status: 'Not Started', dateEndDate: '2020-01-01'});
const acknowledge = (id, options) => post('EliWorkspace/acknowledge-task', {id}, options);
await acknowledge(task.id, {user: 'broker', status: 403});
await acknowledge(task.id, {user: 'reviewer', status: 404});
const ack = await acknowledge(task.id);
const replay = await acknowledge(task.id);
equal(ack.when, replay.when);
equal(ack.who, replay.who);
equal((await request(home)).tasks.find(row => row.id === task.id).acknowledgement.when, ack.when);
equal((await request('Task/' + task.id)).status, 'Not Started');
const future = await post('Task', {...assigned, name: 'Synthetic future task ' + run,
    status: 'Not Started', dateEndDate: '2099-01-01'});
await acknowledge(future.id, {status: 404});

const property = await post('RealEstateProperty', {...assigned, name: 'Synthetic lease property ' + run,
    type: 'Warehouse', status: 'Leased'});
const lease = await post('EliLease', {...assigned, propertyId: property.id, tenantLegalName: 'Synthetic tenant', endsOn: today});
const leaseAlert = options => post('EliLeaseExpiration', {action: 'acknowledge', id: lease.id}, options);
await leaseAlert({user: 'broker', status: 403});
const leaseAck = await leaseAlert({user: 'reviewer'});
equal((await request('EliLeaseExpiration')).rows.find(row => row.leaseId === lease.id).acknowledgement.when, leaseAck.when);
equal((await request('EliLease/' + lease.id)).endsOn, today);
const futureLease = await post('EliLease', {...assigned, propertyId: property.id,
    tenantLegalName: 'Synthetic later tenant', endsOn: '2099-01-01'});
await post('EliLeaseExpiration', {action: 'acknowledge', id: futureLease.id}, {status: 404});

const token = 'SyntheticSearch' + run;
const {execFileSync} = await import('node:child_process');
execFileSync(process.env.ELI_TEST_PHP || 'php', ['tests/operations-fixture.php', process.env.ELI_FIXTURE_SITE, token], {stdio: 'inherit'});
for (const lastName of [token + ' Visible', token + ' (Example)', token + ' (Test)']) {
    await post('Contact', {...assigned, lastName});
}
for (const endpoint of ['Contact?textFilter=' + token, 'GlobalSearch?q=' + token]) {
    const list = await request(endpoint, {server: filterPort});
    assert.ok(JSON.stringify(list).includes(token + ' Visible'), endpoint);
    for (const suffix of ['(Example)', '(Test)', 'Registered']) equal(JSON.stringify(list).includes(token + ' ' + suffix), false, endpoint);
    const admin = await request(endpoint, {server: filterPort, user: 'admin'});
    assert.ok(JSON.stringify(admin).includes(token + ' Registered'), endpoint);
}
equal((await request('Email', {user: 'admin'})).list.length, 0);
equal((await request('EliWorkspace/queue')).filter(row => row.status === 'Sent').length, 0);
console.log(`PASS: ${checks} counted API assertions, plus positive search controls. Screenshot search term: ${token}`);
