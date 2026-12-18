import assert from 'node:assert/strict';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8385);
const lite = 'gemini-3.1-flash-lite';
const hydrogen = 'gemini-4-hydrogen';
const workspace = 'EliWorkspace/';
let passed = 0;
let failed = 0;

async function api(route, body, admin = false) {
    const secret = admin ? process.env.ELI_FIXTURE_PASSWORD : process.env.ELI_APPROVER_PASSWORD;
    assert.ok(secret);
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${route}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Content-Type': 'application/json',
            'Espo-Authorization': Buffer.from(`${admin ? 'admin' : 'eli.fixture'}:${secret}`).toString('base64')},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, `${route}: ${response.headers.get('X-Status-Reason')}`);
    return response.json();
}

const status = await api(workspace + 'assistant-ai-status', undefined, true);
assert.ok(status.stub && status.available, 'Only the synthetic provider is permitted.');
assert.equal(status.usage.daily.spendCap, 0.5);
assert.equal(status.usage.monthly.spendCap, 2);
assert.equal(status.usage.daily.requestCap, 50);
assert.equal(status.usage.monthly.requestCap, 500);
assert.equal(status.usage.perUserDailyCap, 25);
await api(workspace + 'seed', {}, true);

const checks = [
    ['Called landlord', lite, p => p.facts.type === 'Call'],
    ['Spoke with tenant', lite, p => p.facts.type === 'Call'],
    ['Sent property details', lite, p => p.facts.type === 'Email'],
    ['Brief note', lite, p => p.facts.type === 'Note'],
    ['Property no longer available', lite, p => p.facts.change === 'status'],
    ['Received new requirement', lite, p => p.facts.change === 'requirement'],
    ['Tenant wants 20k sf in Edison', lite, p => p.facts.change === 'requirement' && p.facts.size === '20k sf'],
    ['Called landlord yesterday', hydrogen, p => p.facts.date === '2026-12-10'],
    ['Follow up next Tuesday', hydrogen, p => p.facts.followUp === '2026-12-15'],
    ['Called FAKE Broker Contact', hydrogen, p => p.links.contact.state === 'ambiguous' && !p.links.contact.selected],
    ['Showed 30 Lake Drive to Acme, interested', hydrogen, p => p.facts.type === 'Showing' && !p.links.contact.selected],
    ['called Eric about Nicholas, tenant wants Tuesday showing, landlord firm on rent, follow up Monday', hydrogen,
        p => p.facts.contact === 'Eric' && p.facts.property === 'Nicholas' && !p.links.property.selected],
    ['FAKE provider error', undefined, p => !p.available && /could not complete/i.test(p.message)],
];
async function test(question, expected, get, verify) {
    try {
        const response = await get();
        assert.equal(response.model, expected);
        assert.ok(verify(response), JSON.stringify(response));
        passed++;
        console.log(`PASS [${expected ?? 'no model'}] ${question}`);
    } catch (error) {
        failed++;
        console.error(`FAIL [${expected ?? 'no model'}] ${question}: ${error.message}`);
    }
}
for (const [original, model, verify] of checks) {
    await test(original, model, () => api(workspace + 'quick-log-language-preview', {original, today: '2026-12-11'}), verify);
}
const questions = [
    ['Find warehouses in Edison', lite, a => a.kind === 'records'],
    ['Show my open follow-ups', lite, a => a.kind === 'tasks'],
    ['Show leases that expire soon', lite, a => a.kind === 'records'],
    ['Find FAKE Unknown Inventory', lite, a => a.kind === 'records' && a.records.length === 0],
    ['Why is FAKE Warehouse 1 not geocoded?', hydrogen, a => a.records.length === 1 && !!a.records[0].reason],
    ['Why did FAKE Warehouse 1 not match FAKE Requirement 1?', hydrogen, a => a.kind === 'matches' && !!a.verdict],
    ['Why is FAKE nonexistent property not geocoded?', null, a => a.kind === 'clarify' && !a.records.length],
    ['Show the top 3 matches for FAKE Requirement 1 with criterion reasons', null,
        a => a.matches.length === 3 && a.matches.every(row => row.passed.length)],
    ['Show the top 3 matches for FAKE Nonexistent Requirement with criterion reasons', null,
        a => a.kind === 'clarify' && !a.records.length],
    ['Prepare a shortlist and follow-up for FAKE Requirement 1', hydrogen, a => a.kind === 'matches', 'action'],
];
for (const [question, model, verify, mode] of questions) {
    await test(question, model, () => api(workspace + 'assistant-ai', {question, mode}, true),
        response => response.available && verify(response.answer));
}
console.log(`${passed} passed, ${failed} failed (synthetic provider, no live model evaluation).`);
if (failed) process.exitCode = 1;
