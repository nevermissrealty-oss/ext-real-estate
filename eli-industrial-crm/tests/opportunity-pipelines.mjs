import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// Seed the normal fake data, then set ELI_PRIVATE_FIXTURE=1, ELI_FIXTURE_SITE,
// ELI_TEST_PHP, ELI_FIXTURE_PORT and the synthetic credentials before running.
// The helper verifies fixture provenance and exercises the real install migration.
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8354);
const password = process.env.ELI_APPROVER_PASSWORD;
assert.ok(password, 'Set the synthetic approver credential.');
async function api(path, body, method = body ? 'POST' : 'GET', expected = 200) {
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method, headers: {
            'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'),
            'Content-Type': 'application/json',
        }, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, expected, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    if (expected === 200) return response.json();
}
assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture only.');
assert.ok(process.env.ELI_FIXTURE_SITE, 'Set ELI_FIXTURE_SITE to the disposable fixture installation.');
assert.ok(process.env.ELI_TEST_PHP, 'Set ELI_TEST_PHP to the PHP launcher for the fixture.');
execFileSync(process.env.ELI_TEST_PHP, [fileURLToPath(new URL('./opportunity-pipelines-fixture.php', import.meta.url)),
    process.env.ELI_FIXTURE_SITE], {stdio: 'inherit'});
const {user} = await api('App/user');
const tenant = 'Tenant & Buyer Representation';
const landlord = 'Landlord & Seller Representation';
const create = (name, pipeline, stage, expected) => api('Opportunity', {
    name, eliPipeline: pipeline, eliStage: stage, closeDate: '2027-01-12',
    assignedUserId: user.id, teamsIds: [user.defaultTeamId],
}, 'POST', expected);
const board = () => api('EliOpportunityPipelines');
const t = await create('FAKE Tenant Board QA', tenant, 'New Leads');
const l = await create('FAKE Landlord Board QA', landlord, 'Initial contact');
const lost = await create('FAKE Landlord Lost QA', landlord, 'Lost');
assert.equal(lost.eliStage, 'Lost');
await create('FAKE Invalid Pipeline QA', tenant, 'Listing agreement', 400);
await create('FAKE Missing Pipeline QA', null, null, 400);
assert.equal(t.amount ?? null, null);
assert.equal(l.eliPipeline, landlord);
await api('EliOpportunityPipelines', {id: t.id, pipeline: tenant, from: 'New Leads', stage: 'Property matching'});
assert.equal((await api('Opportunity/' + t.id)).eliStage, 'Property matching');
await api('EliOpportunityPipelines', {id: t.id, pipeline: landlord, from: 'Initial contact', stage: 'Closed'}, 'POST', 409);
await api('Opportunity/' + t.id, {eliPipeline: landlord}, 'PUT', 400);
await api('Opportunity/' + t.id, {eliPipeline: landlord, eliStage: 'Listing proposal'}, 'PUT');
await api('Opportunity/' + t.id, {eliStage: 'Closed'}, 'PUT');
await api('Opportunity/' + t.id, {eliPipeline: tenant}, 'PUT', 400);
await api('Opportunity/' + t.id, {eliPipeline: tenant, eliStage: 'Closed', eliStagePipeline: tenant}, 'PUT');
assert.equal((await api('Opportunity/' + t.id)).eliPipeline, tenant);
assert.equal((await api('Opportunity/' + t.id)).stage, 'Closed Won');

const migrated = await board();
assert.equal(migrated.deals.find(row => row.name === 'FAKE Warehouse 7 - FAKE Requirement 1').stage, 'Negotiations');
assert.equal(migrated.deals.find(row => row.name === 'FAKE Warehouse 8 - FAKE Requirement 1').stage, 'Requirements qualified');
const legacy = migrated.review.find(row => row.name === 'FAKE Warehouse 9 - FAKE Requirement 1');
assert.equal(legacy.stage, 'Showing');
assert.equal((await api('Opportunity/' + legacy.id)).eliStage, 'Showing');
assert.ok(migrated.deals.some(row => row.id === t.id && row.stage === 'Closed'));
console.log('PASS: two pipelines, validation, stage movement, explicit cross-pipeline edit, blank amount, terminal stage and two migrated/one retained legacy fixtures.');
