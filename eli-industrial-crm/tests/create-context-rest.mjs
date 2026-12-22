import assert from 'node:assert/strict';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Synthetic loopback test only');
const port = Number(process.env.ELI_FIXTURE_PORT);
const password = process.env.ELI_APPROVER_PASSWORD;
const adminPassword = process.env.ELI_FIXTURE_PASSWORD;
assert.ok(port && password && adminPassword, 'Set the synthetic approver and cleanup credentials and port');
const cleanup = [];
const token = Date.now().toString(36);
async function api(path, body, method = body ? 'POST' : 'GET') {
    const credential = method === 'DELETE' ? `admin:${adminPassword}` : `eli.fixture:${password}`;
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method, headers: {'Espo-Authorization': Buffer.from(credential).toString('base64'),
            'Content-Type': 'application/json'}, body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, `${method} ${path}: ${response.headers.get('X-Status-Reason') ?? ''}`);
    return response.json();
}
async function create(scope, fields) {
    const record = await api(scope, fields);
    cleanup.unshift(`${scope}/${record.id}`);
    return record;
}
const defaults = (source, id) => api('EliWorkspace/create-defaults?' +
    new URLSearchParams({source, id, target: 'RealEstateRequest'}));
const {user} = await api('App/user');
assert.equal(user.userName, 'eli.fixture');
const assignment = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
try {
    const company = await create('Account', {name: `FAKE Smart Logistics ${token}`, ...assignment});
    const empty = await defaults('Account', company.id);
    assert.equal(empty.eliCompanyId, company.id);
    assert.ok(!empty.contactId, 'An empty Company defaults only the Company');

    const contact = await create('Contact', {firstName: 'Elaine', lastName: `FAKE Smart Logistics ${token}`, ...assignment});
    const contextual = await defaults('Contact', contact.id);
    assert.equal(contextual.contactId, contact.id);
    assert.ok(!contextual.eliCompanyId, 'A name does not imply a Company');
    const saved = await create('RealEstateRequest', {...contextual, ...assignment, eliCompanyId: company.id,
        eliTransaction: 'Lease', eliMinSf: 15000, eliMaxSf: 18000, eliTowns: 'Edison'});
    const [requirement, reloadedContact, contacts, sole] = await Promise.all([
        api(`RealEstateRequest/${saved.id}`), api(`Contact/${contact.id}`),
        api(`Account/${company.id}/contacts`), defaults('Account', company.id),
    ]);
    assert.equal(requirement.contactId, contact.id);
    assert.equal(requirement.eliCompanyId, company.id);
    assert.equal(requirement.eliMinSf, 15000);
    assert.equal(requirement.eliMaxSf, 18000);
    assert.equal(requirement.eliTowns, 'Edison');
    assert.equal(reloadedContact.accountId, company.id);
    assert.deepEqual(contacts.list.map(row => row.id), [contact.id], 'Company Contacts panel REST data includes Elaine');
    assert.equal(sole.eliCompanyId, company.id);
    assert.equal(sole.contactId, contact.id);

    const second = await create('Contact', {lastName: `FAKE Second Contact ${token}`, accountId: company.id, ...assignment});
    assert.deepEqual(new Set((await api(`Account/${company.id}/contacts`)).list.map(row => row.id)),
        new Set([contact.id, second.id]));
    const multiple = await defaults('Account', company.id);
    assert.equal(multiple.eliCompanyId, company.id);
    assert.ok(!multiple.contactId, 'Multiple company contacts are never auto-picked');
    console.log('Smart Logistics REST save, Contact Company/panel relation, and zero/sole/multiple Company defaults passed.');
} finally {
    for (const record of cleanup) await api(record, undefined, 'DELETE');
}
