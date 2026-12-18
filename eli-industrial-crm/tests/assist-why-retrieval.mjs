import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1');
const port = Number(process.env.ELI_FIXTURE_PORT);
assert.ok(Number.isInteger(port) && port > 1024 && port <= 65535);
const password = process.env.ELI_APPROVER_PASSWORD;
assert.ok(password);
let checks = 0;
const check = (value, message) => { checks++; assert.ok(value, message); };
async function api(path, body) {
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'),
            'Content-Type': 'application/json', 'X-Skip-Duplicate-Check': 'true'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, path + ' ' + response.headers.get('X-Status-Reason'));
    return response.json();
}
const {user} = await api('App/user');
const team = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const suffix = Date.now().toString(36);
const companyName = 'FAKE Lee & Associates ' + suffix;
const company = await api('Account', {name: companyName, ...team});
const title = companyName + ' Tenant Requirement 60-80K';
const fixture = process.env.ELI_FIXTURE_SITE;
assert.ok(fixture, 'Set ELI_FIXTURE_SITE to the disposable fixture installation.');
const requirement = async (fields = {}) => {
    const {name = title, ...overrides} = fields;
    const row = await api('RealEstateRequest', {...team, name, type: 'Rent',
        eliCompanyId: company.id, eliTransaction: 'Lease', eliTowns: 'Edison',
        eliMinSf: 55000, eliMaxSf: 75000, eliClearHeight: 24, ...overrides});
    execFileSync(process.env.ELI_TEST_PHP || 'php', [
        'tests/assist-why-fixture.php', fixture, row.id, name,
    ], {stdio: 'inherit'});
    const saved = await api('RealEstateRequest/' + row.id);
    assert.equal(saved.name, name);
    return saved;
};
const request = await requirement();
const property = (label, fields) => api('RealEstateProperty', {...team, name: `FAKE ${label} ${suffix}`,
    type: 'Warehouse', addressStreet: '1 Buckingham Test Road ' + suffix, addressCity: 'Edison',
    status: 'Available', eliOffering: 'Lease', eliDivisibility: 'Whole', ...fields});
const shell = await property('No Specs', {});
const fail = await property('Buckingham', {eliAvailableSf: 150000, eliClearHeight: 30});
const ask = async (row, query, fields = {}) => {
    const result = await api('EliWorkspace/assistant-ai', {
        question: `Why didn't ${row.name} match ${query}?`, ...fields,
    });
    check(result.available, 'Deterministic why works with the provider disabled.');
    return result.answer;
};
const partial = companyName + ' Tenant Requirement 60-80';
const missed = await ask(fail, partial);
if (process.env.ELI_EXPECT_RETRIEVAL_MISS === '1') {
    check(missed.kind === 'clarify' && /not in the CRM results/.test(missed.message), JSON.stringify(missed));
    const global = await api('GlobalSearch?q=' + encodeURIComponent('FAKE Lee'));
    check(JSON.stringify(global).includes(title), 'Native global search can find the requirement by a title fragment.');
    console.log('REPRODUCED: Global Search found the requirement by a title fragment; Assist discarded the partial title.');
    process.exit(0);
}
function verdict(answer, row, startsWith, evidence, expected = request) {
    check(answer.source?.id === expected.id, JSON.stringify(answer.source));
    check(answer.verdict?.startsWith(startsWith), answer.verdict);
    const record = answer.matches[0] || answer.rejected[0];
    check(record?.id === row.id, 'Compared the named property.');
    check(evidence.test([...record.passed, ...record.failed, ...record.missing].join(' ')), 'Matcher supplied the evidence.');
}
verdict(missed, fail, 'Fails:', /150000 SF.*55000 to 75000 SF/);
check(/60,000.*80,000.*55,000.*75,000/.test(missed.message), 'Flags disagreement and uses saved fields.');
const shortQuestion = "Why didn't 1 Buckingham match Lee?";
const short = await api('EliWorkspace/assistant-ai', {question: shortQuestion});
check(short.available, 'Short why-question works with the provider disabled.');
verdict(short.answer, fail, 'Fails:', /150000 SF.*55000 to 75000 SF/);
check(/2 property records.*only one.*recorded specs/i.test(short.answer.message), 'Discloses why this duplicate was used.');
check(/60,000.*80,000.*55,000.*75,000/.test(short.answer.message), 'Duplicate notice keeps the saved-size warning.');
const selectedShell = await api('EliWorkspace/assistant-ai', {question: shortQuestion, propertyId: shell.id});
verdict(selectedShell.answer, shell, 'Cannot pass:', /Clear height: Missing/);
const shorthand = await api('EliWorkspace/assistant-ai', {
    question: `Why 1 Buckingham ${suffix} vs ${companyName} requirement?`,
});
check(shorthand.available, 'Address-versus-company shorthand routes without the provider.');
verdict(shorthand.answer, fail, 'Fails:', /150000 SF.*55000 to 75000 SF/);
const pass = await property('Ready', {eliAvailableSf: 65000, eliClearHeight: 30});
verdict(await ask(pass, title), pass, 'Passes:', /65000 SF/);
const bothWithSpecs = await api('EliWorkspace/assistant-ai', {question: shortQuestion});
check(bothWithSpecs.answer.kind === 'clarify' && !bothWithSpecs.answer.verdict, 'Two populated duplicates require a choice.');
check(bothWithSpecs.answer.records.some(row => row.id === pass.id) && bothWithSpecs.answer.records.some(row => row.id === fail.id));
await property('Separate Street', {addressStreet: '1 Westview Road ' + suffix, eliAvailableSf: 65000});
await property('Separate Place', {addressStreet: '1 Westview Place ' + suffix});
const distinctAddresses = await api('EliWorkspace/assistant-ai', {question: "Why didn’t 1 Westview match Lee?"});
check(distinctAddresses.answer.kind === 'clarify' && distinctAddresses.answer.records.length === 2,
    'Similar names at different addresses remain ambiguous.');
const blank = await property('Blank Specs', {eliAvailableSf: 65000});
verdict(await ask(blank, `the ${companyName.replace('&', 'and')}’s requirement`), blank,
    'Cannot pass:', /Clear height: Missing/);
const linkedName = 'FAKE Separate Tenant ' + suffix;
const linkedCompany = await api('Account', {name: linkedName, ...team});
const linked = await requirement({name: 'FAKE Loading Expansion ' + suffix, eliCompanyId: linkedCompany.id});
verdict(await ask(pass, linkedName + ' requirement'), pass, 'Passes:', /65000 SF/, linked);
const other = await requirement({name: 'FAKE Another Site ' + suffix});
const ambiguous = await ask(pass, companyName);
check(ambiguous.kind === 'clarify' && !ambiguous.verdict, 'Company with multiple requirements asks for a choice.');
check(ambiguous.records.some(row => row.id === request.id) && ambiguous.records.some(row => row.id === other.id));
verdict(await ask(pass, companyName, {requirementId: other.id}), pass, 'Passes:', /65000 SF/, other);
const twin = await requirement();
const duplicate = await ask(pass, title);
check(duplicate.kind === 'clarify' && !duplicate.verdict, 'Duplicate exact titles require a choice.');
check(duplicate.records.some(row => row.id === request.id) && duplicate.records.some(row => row.id === twin.id));
check((await api('RealEstateRequest/' + request.id)).eliMinSf === 55000, 'Saved minimum unchanged.');
check((await api('RealEstateRequest/' + request.id)).eliMaxSf === 75000, 'Saved maximum unchanged.');
check((await api('EliWorkspace/queue')).every(row => row.status !== 'Sent'), 'No sent drafts.');
console.log(`PASS: ${checks} checks for company, partial/exact title, short phrasing, property and requirement duplicates, size discrepancy, and deterministic verdicts.`);
