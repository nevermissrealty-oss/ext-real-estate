import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

const port = Number(process.env.ELI_FIXTURE_PORT ?? 8440);
assert.ok(Number.isInteger(port) && port > 1024 && port < 65536);
const admin = 'admin';
const approver = 'eli.fixture';
const passwords = {
    [admin]: process.env.ELI_FIXTURE_PASSWORD,
    [approver]: process.env.ELI_APPROVER_PASSWORD,
    'broker.fixture': process.env.ELI_BROKER_PASSWORD,
};

async function request(path, {body, user = approver, method = body ? 'POST' : 'GET', status = 200} = {}) {
    assert.ok(passwords[user], 'Set the private fixture passwords.');
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method, body: JSON.stringify(body),
        headers: {'Content-Type': 'application/json',
            'Espo-Authorization': Buffer.from(user + ':' + passwords[user]).toString('base64')},
    });
    assert.equal(response.status, status, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return response.ok ? response.json() : null;
}

const workspace = (path, options) => request('EliWorkspace/' + path, options);
const adminGet = path => request(path, {user: admin});
await workspace('seed', {body: {}, user: admin});
const choices = scope => workspace('choices?scope=' + scope);
const pick = async (scope, name) => {
    const row = (await choices(scope)).find(record => record.name === name);
    assert.ok(row, name);
    return row.id;
};
const contactId = await pick('Contact', 'FAKE Broker Contact 1');
const propertyId = await pick('RealEstateProperty', 'FAKE Warehouse 7');
const opportunityName = 'FAKE Warehouse 7 - FAKE Requirement 1';
const opportunityId = await pick('Opportunity', opportunityName);
const requirementId = await pick('RealEstateRequest', 'FAKE Requirement 1');
const context = await workspace('quick-log-language-context', {body: {contactId, propertyId, opportunityId}});
assert.ok(context.opportunities.some(deal => deal.id === opportunityId));
assert.ok(context.requirements.some(requirement => requirement.id === requirementId));

const input = {
    contactId, propertyId, opportunityId, requirementId, submissionKey: randomUUID(),
    date: '2026-12-15', followUp: '2026-12-16', communicationType: 'Showing', notes: 'FAKE cross-reference regression',
};
const saved = await workspace('quick-log-save', {body: input});
assert.equal((await workspace('quick-log-save', {body: input})).id, saved.id);
assert.equal((await workspace('quick-log-recent')).activity.id, saved.id);
assert.equal((await workspace('quick-log-recent', {user: 'broker.fixture'})).activity, null);
const parents = [
    ['Contact', contactId], ['RealEstateProperty', propertyId],
    ['Opportunity', opportunityId], ['RealEstateRequest', requirementId],
];
const assertActivity = async present => {
    for (const [scope, id] of parents) {
        const link = scope + '/' + id;
        const list = await request(link + '/eliQuickActivities');
        assert.equal(list.list.some(row => row.id === saved.id), present, link);
        const stream = await request(link + '/stream');
        assert.equal(stream.list.some(row => row.relatedId === saved.id || row.post?.includes(saved.id)), present, link + ' stream');
    }
    const list = await request('EliQuickActivity?textFilter=' + encodeURIComponent('Showing — 2026-12-15'));
    assert.equal(list.list.some(row => row.id === saved.id), present, 'Logged Activity search');
};
await assertActivity(true);
const followUps = async () => (await request('Task?maxSize=200')).list.filter(
    task => task.name === 'Follow up — ' + opportunityName && task.dateEndDate === input.followUp);
assert.equal((await followUps()).length, 1);
await workspace('quick-log-language-undo', {body: saved, user: 'broker.fixture', status: 403});
assert.equal((await workspace('quick-log-language-undo', {body: saved})).undone, true);
assert.equal((await workspace('quick-log-language-undo', {body: saved})).undone, true);
assert.equal((await workspace('quick-log-save', {body: input})).undone, true);
assert.notEqual((await workspace('quick-log-recent')).activity?.id, saved.id);
await assertActivity(false);
assert.equal((await followUps()).length, 0);

const {user, preferences} = await request('App/user');
assert.equal(preferences.timeZone, 'America/New_York');
assert.equal((await adminGet('App/user')).preferences.timeZone, 'America/New_York');
const task = await request('Task', {body: {
    name: 'FAKE Dec 15 overdue', status: 'Not Started', dateEndDate: '2026-12-14',
    teamsIds: [user.defaultTeamId], assignedUserId: user.id,
}});
const today = 'today?day=2026-12-15&start=2026-12-15T05:00:00.000Z&end=2026-12-16T05:00:00.000Z';
assert.ok((await workspace(today)).tasks.some(row => row.id === task.id && row.overdue));
assert.ok((await workspace(today, {user: admin})).teamTasks.some(row => row.id === task.id && row.overdue));
assert.ok(!(await workspace(today, {user: 'broker.fixture'})).tasks.some(row => row.id === task.id));
await request('Task/' + task.id, {method: 'PUT', body: {status: 'Completed'}});
assert.ok(!(await workspace(today)).tasks.some(row => row.id === task.id));
assert.ok(!(await workspace(today, {user: admin})).teamTasks.some(row => row.id === task.id));

assert.deepEqual((await adminGet('Email')).list, []);
assert.ok(!(await workspace('queue', {user: admin})).some(row => row.status === 'Sent'));
console.log('Four-way Quick Log, native Stream, task, search, replay and Undo, New York preferences, and overdue queue passed. Zero emails or Sent drafts.');
