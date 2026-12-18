import assert from 'node:assert/strict';

const port = Number(process.env.ELI_FIXTURE_PORT);
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const password = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(password);
async function api(path, body) {
    const result = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from('admin:' + password).toString('base64'),
            'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(result.status, 200, path + ' ' + result.headers.get('X-Status-Reason'));
    return result.json();
}
await api('EliWorkspace/seed', {});
const name = 'FAKE Diagnostic ' + Date.now();
const property = {name, addressStreet: '123 Synthetic Road', addressCity: 'Brooklyn', status: 'Available', type: 'Warehouse', eliOffering: 'Lease'};
const first = await api('RealEstateProperty', property);
const ask = (question, fields = {}) => api('EliWorkspace/assistant-ai', {question, ...fields}).then(result => {
    assert.equal(result.available, true);
    return result.answer;
});
const single = await ask(`Why is ${name} not geocoded?`);
assert.equal(single.records.length, 1);
assert.equal(single.records[0].facts.State, 'Blank');
assert.equal(single.records[0].facts.ZIP, 'Blank');
assert.match(single.records[0].reason, /required fields: State/);
const second = await api('RealEstateProperty', property);
const duplicate = await ask(`Why is ${name} not on the map?`);
assert.match(duplicate.message, /2 property records match/);
assert.deepEqual(new Set(duplicate.records.map(row => row.id)), new Set([first.id, second.id]));
for (const row of duplicate.records) assert.match(row.reason, /State/);
const question = "Why didn't FAKE Warehouse 1 match?";
const clarify = await ask(question);
assert.equal(clarify.needsRequirement, true);
assert.match(clarify.message, /Which requirement/);
const requirements = await api('EliWorkspace/choices?scope=RealEstateRequest');
const compared = await ask(question, {requirementId: requirements.find(row => row.name === 'FAKE Requirement 1').id});
assert.equal(compared.kind, 'matches');
assert.equal(compared.matches.length + compared.rejected.length, 1);
assert.equal((await api('Email')).list.length, 0);
assert.ok((await api('EliWorkspace/queue')).every(row => row.status !== 'Sent'));
console.log('PASS: single and duplicate geocode evidence, requirement clarification, selected comparison, zero Emails and Sent drafts.');
