import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture.');
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8383);
const password = process.env.ELI_APPROVER_PASSWORD;
const adminPassword = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(password && adminPassword, 'Set the synthetic approver and admin passwords.');
const base = `http://127.0.0.1:${port}/api/v1/`;
const headers = {
    'Espo-Authorization': Buffer.from(`eli.fixture:${password}`).toString('base64'),
    'Content-Type': 'application/json',
};
async function api(path, body) {
    const result = await fetch(base + path, {method: body ? 'POST' : 'GET', headers,
        body: body && JSON.stringify(body)});
    assert.equal(result.status, 200, `${path}: ${result.headers.get('X-Status-Reason')}`);
    return result.json();
}
const ask = async (question, requirementId) => {
    const response = await api('EliWorkspace/assistant-ai', {question, requirementId});
    assert.equal(response.available, true, 'Matcher lookup must also work with AI disabled.');
    return response.answer;
};

const {user} = await api('App/user');
const assignee = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const criteria = {eliTransaction: 'Lease', eliTowns: 'Eli Demo Town', eliMinSf: 20000,
    eliMaxSf: 25000, eliClearHeight: 28, eliDocks: 2};
const unique = randomUUID().slice(0, 8);
const created = [];
async function add(fields, scope = 'RealEstateRequest') {
    const row = await api(scope, {...assignee, ...fields});
    created.push(`${scope}/${row.id}`);
    return row;
}

try {
    const companyName = `Lee & Associates ${unique}`;
    const company = await add({name: companyName}, 'Account');
    const lee = await add({name: `FAKE Industrial Warehouse ${unique}`, eliCompanyId: company.id, ...criteria});
    const sparse = await add({name: `FAKE Unverified Sprinkler ${unique}`, type: 'Warehouse',
        status: 'Available', eliOffering: 'Lease', addressCity: 'Eli Demo Town', eliAvailableSf: 24000,
        eliClearHeight: 30, eliDocks: 3, eliAskingRent: 1, eliRentBasis: 'USD/SF/year'}, 'RealEstateProperty');
    const matcher = await api('EliWorkspace/matches?id=' + lee.id);
    assert.ok(matcher.matches.length >= 3, 'Seed synthetic warehouse inventory before running the test.');
    const exact = await ask(`Show the top 3 matches for ${companyName} with criterion reasons`);
    assert.equal(exact.kind, 'rankedMatches');
    assert.equal(exact.source.id, lee.id);
    assert.equal(exact.total, matcher.matches.length);
    assert.deepEqual(exact.matches, matcher.matches.slice(0, 3));
    assert.ok(exact.matches.every(row => row.passed.length && !row.failed.length && !row.missing.length));
    assert.ok(exact.matches.find(row => row.id === sparse.id)?.unverified.includes('Sprinkler'));
    for (const question of [`Top 3 Lee ${unique} matches why`, `Top 3 matches for ${companyName} and why`,
        `Compare matches for ${companyName}`, `Best matches for ${lee.name}`]) {
        assert.deepEqual((await ask(question)).matches, exact.matches);
    }
    const count = await ask(`How many matches does ${companyName} have?`);
    assert.equal(count.countOnly, true);
    assert.equal(count.total, matcher.matches.length);
    assert.deepEqual(count.matches, []);
    const namedCount = await ask(`How many properties are available for ${lee.name}?`);
    assert.equal(namedCount.kind, 'rankedMatches');
    assert.equal(namedCount.total, matcher.matches.length);
    assert.equal(namedCount.nearMissCount, matcher.rejected.filter(row => row.nearMiss).length);
    for (const question of ['How many properties are available?', 'How many available warehouses in Edison?',
        'Count of available properties in Bergen County']) {
        const answer = await ask(question);
        assert.equal(answer.kind, 'availablePropertyCount');
        assert.ok(Number.isInteger(answer.total) && answer.total >= 0);
        assert.match(answer.message, /CRM status Available/);
    }
    console.log('PASS: exact Lee prompt returns three matcher-ranked rows with literal reasons and unverified specs.');

    assert.equal((await ask(`Show the best matches for ${companyName}`)).matches.length, 3);
    assert.deepEqual((await ask(`List top 2 matches for ${companyName}`)).matches, matcher.matches.slice(0, 2));
    assert.deepEqual((await ask(`List top 100 matches for ${companyName}`)).matches, matcher.matches.slice(0, 3));
    console.log('PASS: default and explicit counts.');

    const empty = await add({name: `FAKE Empty Criteria ${unique}`, eliTransaction: 'Lease', eliBudgetHard: true});
    const incomplete = await ask(`Top 3 matches for ${empty.name}`);
    assert.deepEqual(incomplete.matches, []);
    assert.ok(incomplete.missingCriteria.length);
    const unmatched = await add({name: `FAKE No Fit ${unique}`, ...criteria, eliMinSf: 9000000, eliMaxSf: 9500000});
    const noFit = await ask(`Top 3 matches for ${unmatched.name}`);
    assert.deepEqual(noFit.matches, []);
    assert.equal(noFit.total, 0);
    assert.equal(noFit.rejected, undefined);
    assert.ok(noFit.closest.failed.length || noFit.closest.missing.length);
    assert.ok(Number.isInteger(noFit.nearMissCount));
    console.log('PASS: incomplete criteria and no eligible matcher data return no properties.');

    const absent = await ask(`Top 3 matches for FAKE Unknown ${unique}`);
    assert.equal(absent.kind, 'clarify');
    assert.deepEqual(absent.records, []);
    await add({name: `FAKE Second Warehouse ${unique}`, eliCompanyId: company.id, ...criteria});
    const ambiguous = await ask(`Show the top 3 matches for ${companyName} with criterion reasons`);
    assert.equal(ambiguous.kind, 'clarify');
    assert.equal(ambiguous.needsRequirement, true);
    assert.equal(ambiguous.records.length, 2);
    assert.ok(ambiguous.records.every(row => row.scope === 'RealEstateRequest'));
    assert.deepEqual((await ask(`Top 3 Lee ${unique} matches why`, lee.id)).matches, exact.matches);
    const tooLong = await api('EliWorkspace/assistant-ai', {question: 'x'.repeat(2000)});
    assert.equal(tooLong.reviewFailed, true);
    assert.match(tooLong.message, /300 characters/);
    console.log('PASS: absent and ambiguous requirement names ask for clarification.');
} finally {
    for (const path of created.reverse()) {
        const response = await fetch(base + path, {method: 'DELETE',
            headers: {'Espo-Authorization': Buffer.from(`admin:${adminPassword}`).toString('base64')}});
        assert.equal(response.status, 200, `Clean up synthetic record ${path}.`);
    }
}
