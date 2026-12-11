import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

// Use synthetic databases only. The hosted test copy binds AssistProvider to FixtureAssistProvider.
// This substitution exists in the test installation, not in production configuration.
const ports = {
    fixture: 8339, disabled: 8338, production: 8341, rejectedStub: 8342,
    missingKey: 8343, unsupported: 8344, invalidModel: 8345, userCap: 8346, insecure: 8347,
};
const users = {
    admin: process.env.ELI_FIXTURE_PASSWORD,
    'eli.fixture': process.env.ELI_APPROVER_PASSWORD,
    'broker.fixture': process.env.ELI_BROKER_PASSWORD,
};
async function api(port, route, {body, user = 'eli.fixture', expected = 200} = {}) {
    assert.ok(users[user], 'Set the fixture credentials.');
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/EliWorkspace/${route}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from(user + ':' + users[user]).toString('base64'),
            'Content-Type': 'application/json', 'X-Forwarded-Proto': 'https'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, `${port} ${route} ${response.headers.get('X-Status-Reason') ?? ''}`);
    if (expected !== 200) return null;
    const text = await response.text();
    try { return JSON.parse(text); } catch { throw new Error(`${port} ${route} returned invalid JSON.`); }
}
const getStatus = port => api(port, 'assistant-ai-status', {user: 'admin'});
const ask = (port, question) => api(port, 'assistant-ai', {body: {question}});
const post = (port, route, body, expected = 200) => api(port, route, {body, expected});

for (const [profile, reason] of Object.entries({
    disabled: 'Disabled', rejectedStub: 'loopback', missingKey: 'key missing',
    unsupported: 'provider', invalidModel: 'Invalid model', insecure: 'HTTPS',
})) {
    const status = await getStatus(ports[profile]);
    assert.equal(status.available, false, profile);
    assert.ok(status.reason.includes(reason), JSON.stringify(status));
    assert.equal((await ask(ports[profile], 'Find properties')).available, false, profile);
}
await api(ports.production, 'assistant-ai-status', {expected: 403});
assert.equal((await getStatus(ports.production)).production, true);
assert.equal((await getStatus(ports.production)).stub, false);
assert.equal((await getStatus(ports.production)).dataTier, 'free');
assert.equal((await getStatus(ports.fixture)).stub, true);
assert.match((await ask(ports.userCap, 'Find properties')).message, /usage limit/);

for (const port of [ports.production, ports.fixture]) {
    await api(port, 'seed', {user: 'admin', body: {}});
}
const requirements = await api(ports.production, 'choices?scope=RealEstateRequest');
const requirementId = requirements.find(row => row.name === 'FAKE Requirement 1').id;
const fixtureRequirements = await api(ports.fixture, 'choices?scope=RealEstateRequest');
const fixtureRequirementId = fixtureRequirements.find(row => row.name === 'FAKE Requirement 1').id;
const before = await getStatus(ports.production);
assert.ok((await ask(ports.production, 'Show available warehouses in Edison')).answer.records.length);
const answer = (await ask(ports.production, 'Which properties fit Requirement 1?')).answer;
const matcher = await api(ports.production, 'matches?id=' + requirementId);
assert.deepEqual(answer.matches, matcher.matches);
assert.deepEqual(answer.rejected, matcher.rejected);
assert.equal((await ask(ports.production, 'What happened with Broker Contact?')).answer.kind, 'clarify');

const input = {
    kind: 'bundle', requirementId, recipient: 'synthetic-recipient@example.com',
    due: '2027-01-07', requestId: randomUUID(), instruction: 'Prepare a brief shortlist.', generateDraft: true,
};
await post(ports.fixture, 'assistant-preview', {...input, requirementId: fixtureRequirementId}, 400);
await post(ports.production, 'assistant-preview', {...input, recipient: 'not-an-email'}, 400);
const generated = await post(ports.production, 'assistant-preview', input);
assert.equal(generated.draftSource, 'Gemini-assisted wording');
assert.ok(generated.title.startsWith('Industrial property follow-up'));
assert.equal(generated.propertyIds.length, 3);
assert.ok(generated.propertyIds.every(id => matcher.matches.some(row => row.id === id)));
assert.ok(!generated.title.startsWith('FAKE —'));
const fallback = await post(ports.production, 'assistant-preview', {...input, instruction: 'FAKE malformed'});
assert.equal(fallback.draftSource, 'CRM template · AI wording unavailable');
assert.ok(!fallback.body.includes('Invented price'));
const edits = {draftSubject: 'Space search follow-up', draftBody: generated.body + '\n\nThank you.'};
const apply = (preview, fields) => post(ports.production, 'assistant-apply', {...input, ...fields,
    token: preview.token, confirmation: preview.confirmation, expires: preview.expires});
await post(ports.production, 'assistant-apply', {...input, ...edits,
    token: generated.token, confirmation: generated.confirmation, expires: generated.expires}, 409);
const preview = await post(ports.production, 'assistant-preview', {...input, ...edits, generateDraft: false});
const created = await apply(preview, edits);
const repeat = await apply(preview, edits);
assert.deepEqual(repeat.targets, created.targets);
assert.equal(repeat.id, created.id);
assert.equal(repeat.replayed, true);
assert.equal(created.targets.length, 2);
const drafts = await api(ports.production, 'queue');
const draft = drafts.find(row => row.id === created.id);
assert.equal(draft.subject, edits.draftSubject);
assert.equal(draft.body, edits.draftBody);
assert.equal(draft.recipient, input.recipient);
assert.equal(draft.status, 'Pending review');
await api(ports.production, 'assistant-shortlist?id=' + created.targets[0], {user: 'broker.fixture', expected: 403});
const decision = (row, decision) => post(ports.production, 'decision', {id: row.id, revision: row.revision,
    decision, subject: row.subject, body: row.body});
const edited = await decision(draft, 'Edit');
assert.equal((await decision(edited, 'Approve')).status, 'Approved (dry run)');
assert.equal((await decision(await decision(edited, 'Edit'), 'Reject')).status, 'Rejected');
assert.ok((await api(ports.production, 'queue')).every(row => row.status !== 'Sent'));
const after = await getStatus(ports.production);
assert.ok(after.usage.daily.requests > before.usage.daily.requests);
assert.ok(after.usage.daily.inputTokens > before.usage.daily.inputTokens);
assert.ok(!JSON.stringify(after).includes('synthetic-placeholder'));
console.log('PASS: production gate matrix, synthetic adapter, matcher, wording validation and fallback, editable signed preview, recipient rules, replay, approval and usage.');
