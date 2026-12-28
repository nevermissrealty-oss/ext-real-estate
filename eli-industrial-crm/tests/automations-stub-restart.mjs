import assert from 'node:assert/strict';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const password = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(password);
const origin = 'http://127.0.0.1:' + Number(process.env.ELI_FIXTURE_PORT || 8380);
const request = (action, body) => fetch(origin + '/api/v1/EliAutomations/' + action, {
    method: body ? 'POST' : 'GET',
    headers: {'Espo-Authorization': Buffer.from('admin:' + password).toString('base64'), 'Content-Type': 'application/json'},
    body: body && JSON.stringify(body),
});
const response = await request('page');
assert.equal(response.status, 200);
const page = await response.json();
assert.equal(page.killSwitch, true);
assert.equal(page.engine, 'stubbed');
assert.ok(page.workflows.every(row => !row.enabled && row.lastRunAt === null));
const first = page.workflows[0];
assert.equal((await request('toggle', {key: first.key, enabled: true, confirmation: first.confirmation})).status, 409);
const audit = await (await request('audit')).json();
assert.equal(audit.events[0].event, 'refused');
assert.ok(audit.events.some(row => row.event === 'kill'));
assert.ok(audit.events.some(row => row.event === 'on'));
console.log('PASS: kill switch and earlier audit entries survive a new server process.');
