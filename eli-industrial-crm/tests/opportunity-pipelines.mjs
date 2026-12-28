import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// ELI_PRIVATE_FIXTURE, ELI_FIXTURE_SITE and ELI_TEST_PHP verify fixture provenance before local API writes.
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8354);
const password = process.env.ELI_APPROVER_PASSWORD;
const adminPassword = process.env.ELI_FIXTURE_ADMIN_PASSWORD;
assert.ok(password, 'Set the synthetic approver credential.');
assert.ok(adminPassword, 'Set the synthetic fixture administrator credential for cleanup.');
async function api(path, body, method = body ? 'POST' : 'GET', expected = 200) {
    const auth = method === 'DELETE' || /^Lead(?:[/?]|$)/.test(path) ? `admin:${adminPassword}` : `eli.fixture:${password}`;
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method, headers: {
            'Espo-Authorization': Buffer.from(auth).toString('base64'),
            'Content-Type': 'application/json',
        }, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    if (expected === 200 && method !== 'DELETE') return response.json();
}
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture only.');
assert.ok(process.env.ELI_FIXTURE_SITE, 'Set ELI_FIXTURE_SITE to the disposable fixture installation.');
assert.ok(process.env.ELI_TEST_PHP, 'Set ELI_TEST_PHP to the PHP launcher for the fixture.');
execFileSync(process.env.ELI_TEST_PHP, [fileURLToPath(new URL('./saturday-stages-fixture.php', import.meta.url)),
    process.env.ELI_FIXTURE_SITE], {stdio: 'inherit'});
const {user} = await api('App/user');
const tenant = 'Tenant & Buyer Representation';
const landlord = 'Landlord & Seller Representation';
const stages = ['Unqualified Leads', 'New leads', 'Qualified Leads', 'Property matching', 'Properties submitted',
    'Property tour completed', 'Listing agreement', 'Closed/Won', 'Lost'];
const ownership = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const token = Date.now();
const created = [];
let checks = 0;
try {
    for (const [scope, fields] of [
        ['Opportunity', {name: `FAKE Saturday Opportunity ${token}`, eliPipeline: tenant, closeDate: '2027-01-12'}],
        ['Lead', {lastName: `FAKE Saturday Lead ${token}`}],
    ]) {
        const record = await api(scope, {...fields, ...ownership, eliStage: scope === 'Lead' ? 'Closed/Won' : 'New leads'});
        const path = `${scope}/${record.id}`;
        created.push(path);
        assert.equal(record.eliStage, 'New leads');
        checks++;
        if (scope === 'Opportunity') {
            assert.equal(record.amount ?? null, null);
            const board = await api('EliOpportunityPipelines');
            assert.ok(board.deals.some(row => row.id === record.id && row.stage === 'New leads'));
            checks += 2;
            await api('EliOpportunityPipelines', {id: record.id, pipeline: tenant, from: 'New leads', stage: 'Properties submitted'});
            assert.equal((await api(path)).eliStage, 'Properties submitted');
            await api(path, {eliStage: 'New leads'}, 'PUT');
            checks += 1;
        }
        let from = 'New leads';
        for (const stage of ['Unqualified Leads', 'New leads', ...stages.slice(2, -1)]) {
            if (scope === 'Opportunity') {
                await api('EliOpportunityPipelines', {id: record.id, pipeline: tenant, from, stage});
            } else {
                await api(path, {eliStage: stage}, 'PUT');
            }
            assert.equal((await api(path)).eliStage, stage);
            checks++;
            from = stage;
        }
        if (scope === 'Opportunity') {
            await api('EliOpportunityPipelines',
                {id: record.id, pipeline: landlord, from: 'New lead', stage: 'Qualified'}, 'POST', 409);
            checks++;
        }
    }
    for (const stage of ['New lead', 'Qualified', 'Listing pitch', 'Listing agreement', 'Marketing',
        'Offers', 'Negotiation', 'Closed/Won', 'Lost']) {
        const row = await api('Opportunity', {name: `FAKE Landlord ${stage} ${token}`, eliPipeline: landlord, eliStage: stage,
            closeDate: '2027-01-12', ...ownership});
        created.push(`Opportunity/${row.id}`);
        assert.equal(row.eliStage, stage);
        checks++;
    }
} finally {
    for (const path of created.reverse()) await api(path, null, 'DELETE');
    for (const [scope, id] of created.map(path => path.split('/'))) {
        const where = new URLSearchParams({'where[0][type]': 'equals', 'where[0][attribute]': 'id', 'where[0][value]': id});
        assert.deepEqual((await api(`${scope}?${where}`)).list, [], `Cleaned up ${scope}/${id}.`);
        checks++;
    }
}
console.log(`PASS: ${checks} HTTP checks for create stages, pipeline moves, board validation and cleanup.`);
