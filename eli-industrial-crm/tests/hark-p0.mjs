import assert from 'node:assert/strict';

assert.equal(process.env.ELI_DISPOSABLE_HARK_FIXTURE, '1', 'Use a disposable synthetic fixture only.');
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8481);
const credentials = {
    admin: process.env.ELI_FIXTURE_PASSWORD,
    'eli.fixture': process.env.ELI_APPROVER_PASSWORD,
    'broker.fixture': process.env.ELI_BROKER_PASSWORD,
};
async function request(path, {body, user = 'eli.fixture', method = body ? 'POST' : 'GET'} = {}) {
    assert.ok(credentials[user], 'Set synthetic fixture credentials.');
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method, headers: {'Espo-Authorization': Buffer.from(user + ':' + credentials[user]).toString('base64'),
            'Content-Type': 'application/json'}, body: body && JSON.stringify(body),
    });
    return {response, data: response.ok ? await response.json() : null};
}
const app = await request('App/user');
const user = app.data.user;
const suffix = String(Date.now()).slice(-4);
const phone = '+1732555' + suffix;
const lastName = 'Hark Phone Test ' + suffix;
const contact = await request('Contact', {body: {
    firstName: 'FAKE', lastName, phoneNumber: phone,
    assignedUserId: user.id, teamsIds: [user.defaultTeamId],
}});
assert.equal(contact.response.status, 200);
for (const query of [suffix, '732555' + suffix, suffix.slice(1), 'FAKE ' + lastName]) {
    const result = await request('Contact?textFilter=' + encodeURIComponent(query));
    assert.equal(result.response.status, 200);
    assert.ok(result.data.list.some(row => row.id === contact.data.id), query);
}
const eli = await request('EliWorkspace/lease-missing-recipients');
assert.equal(eli.response.status, 200);
const broker = await request('EliWorkspace/lease-missing-recipients', {user: 'broker.fixture'});
assert.equal(broker.response.status, 403);
const summary = await request('EliWorkspace/summary');
assert.equal(summary.data.approver, true);
const deals = await request('EliOpportunityPipelines');
const deal = deals.data.deals.find(item => item.pipeline === 'Landlord & Seller Representation');
assert.ok(deal);
const wrong = await request('EliOpportunityPipelines', {body: {
    id: deal.id, pipeline: deal.pipeline, from: deal.stage, stage: 'Requirements qualified',
}});
assert.ok([400, 409].includes(wrong.response.status), 'Cross-pipeline stage must be refused.');
const latest = await request('Opportunity/' + deal.id);
assert.equal(latest.data.eliStage, deal.stage);
const counts = await request('EliWorkspace/match-counts');
assert.equal(counts.response.status, 200);
const email = await request('Email', {user: 'admin'});
assert.equal(email.data.list.length, 0);
const queue = await request('EliWorkspace/queue', {user: 'admin'});
assert.ok(!queue.data.some(draft => draft.status === 'Sent'));
console.log('PASS: 16 Hark API checks. Phone substring, lease access, pipeline isolation, matcher counts and no sends.');
