import assert from 'node:assert/strict';

const port = process.env.ELI_FIXTURE_PORT ?? '8380';
const offline = process.env.ELI_AI_OFFLINE_PORT ?? '8383';
const workspace = 'EliWorkspace/';
const route = workspace + 'quick-log-language-';
const today = '2026-12-11';
async function request(path, body, {user = 'eli.fixture', server = port, method, status = 200} = {}) {
    const password = process.env[user === 'admin' ? 'ELI_FIXTURE_PASSWORD' : 'ELI_APPROVER_PASSWORD'];
    assert.ok(password, 'Set synthetic fixture credentials.');
    const r = await fetch('http://127.0.0.1:' + server + '/api/v1/' + path, {
        method: method ?? (body ? 'POST' : 'GET'),
        headers: {'Espo-Authorization': Buffer.from(user + ':' + password).toString('base64'),
            'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(r.status, status, path + ' ' + (r.headers.get('X-Status-Reason') ?? ''));
    return r.status === 200 ? r.json() : null;
}
const tool = (name, data, settings) => request(route + name, data, settings);
const preview = original => tool('preview', {original, today});
const example = [
    ['Called landlord', 'Call', ''], ['Spoke with tenant', 'Call', ''],
    ['Received new requirement', 'Note', 'requirement'], ['Property no longer available', 'Note', 'status'],
    ['Sent property details', 'Email', ''], ['Follow up next Tuesday', 'Note', ''],
    ['Showed 30 Lake Drive to Acme, interested', 'Showing', ''],
    ['Called Acme about 30 Lake Drive, wants 20k sf in Edison, follow up Friday', 'Call', 'requirement'],
    ['New listing 30 Lake Drive Edison 50000 sf 4 docks', 'Note', 'listing'],
];
const quota = await tool('status');
assert.equal(quota.available, true);
assert.ok(Number.isInteger(quota.remaining) && quota.remaining > 0);
assert.equal((await tool('status', undefined, {server: offline})).available, false);
const disabledReview = await tool('preview', {original: 'Called landlord', today}, {server: offline});
assert.equal(disabledReview.available, false);
assert.match(disabledReview.message, /Disabled by server configuration/);
const failedSentence = 'FAKE provider error';
const providerError = await preview(failedSentence);
assert.equal(providerError.available, false);
assert.match(providerError.message, /provider could not complete/);
const timeout = await preview('FAKE timeout');
assert.equal(timeout.available, false);
assert.match(timeout.message, /timed out/);
if (process.env.ELI_AI_CAP_PORT) {
    const cap = await tool('status', undefined, {server: process.env.ELI_AI_CAP_PORT});
    assert.equal(cap.available, false);
    assert.equal(cap.remaining, 0);
    const limited = await tool('preview', {original: 'Called landlord', today},
        {server: process.env.ELI_AI_CAP_PORT});
    assert.equal(limited.available, false);
    assert.match(limited.message, /daily AI request limit/);
}
await request(workspace + 'seed', {}, {user: 'admin'});
for (const [original, type, change] of example) {
    const p = await preview(original);
    assert.equal(p.facts.type, type, original);
    assert.equal(p.facts.change, change, original);
}
assert.equal((await preview('Called landlord yesterday')).facts.date, '2026-12-10');
assert.equal((await preview('Follow up next Tuesday')).facts.followUp, '2026-12-15');
assert.equal((await preview(example[7][0])).facts.size, '20k sf');
const ambiguous = await preview('Called FAKE Broker Contact');
assert.equal(ambiguous.links.contact.state, 'ambiguous');
assert.equal(ambiguous.links.contact.selected, '');
assert.equal((await preview(example[6][0])).links.contact.state, 'none');

const certain = await preview('Called FAKE Broker Contact 1 about FAKE Warehouse 1');
const contactId = certain.links.contact.selected;
const propertyId = certain.links.property.selected;
assert.ok(contactId);
assert.ok(propertyId);
const pipeline = 'Tenant & Buyer Representation';
const {user} = await request('App/user');
const fallback = await request(workspace + 'quick-log-save', {
    contactId, propertyId, date: today, submissionKey: 'quick-log-language-provider-error', notes: failedSentence,
});
assert.equal(fallback.notes, failedSentence);
const opportunity = await request('Opportunity', {assignedUserId: user.id, teamsIds: [user.defaultTeamId], name: 'FAKE Quick Log opportunity', propertyId, eliPipeline: pipeline,
    eliStage: 'New leads', closeDate: '2027-01-01', contactsIds: [contactId]});
const context = await tool('context', {contactId, propertyId});
assert.ok(context.opportunities.some(row => row.id === opportunity.id));
const create = (p, original, fields = {}) => ({key: p.key, proof: p.proof, unresolved: p.unresolved, original, date: today,
    type: p.facts.type, notes: original, ...fields});
await tool('preview', {original: '  ', today}, {status: 400});
const bare = await preview('Called');
await tool('save', create(bare, 'Called'), {status: 400});
const intentional = await tool('save', create(bare, 'Called', {notes: 'Logged a private follow-up reminder.',
    confirmUnlinked: true}));
assert.equal(intentional.contactId, null);
assert.equal(intentional.propertyId, null);
await tool('undo', intentional);
await tool('save', create(await preview('Called'), 'Called', {contactId, notes: ' '}), {status: 400});
for (const linked of [{contactId}, {propertyId}]) {
    const one = await request(workspace + 'quick-log-save', {date: today, notes: 'FAKE manual single link',
        submissionKey: linked.contactId ? 'quick-log-contact-only' : 'quick-log-property-only', ...linked}, {server: offline});
    assert.equal(one.contactId || one.propertyId, linked.contactId || linked.propertyId);
    await tool('undo', one);
}
await request(workspace + 'quick-log-save', {date: today, notes: 'FAKE no link',
    submissionKey: 'quick-log-no-link'}, {server: offline, status: 400});
await request(workspace + 'quick-log-save', {date: today, notes: ' ', contactId,
    submissionKey: 'quick-log-no-notes'}, {server: offline, status: 400});
await tool('save', create(ambiguous, 'Called FAKE Broker Contact'), {status: 400});
const resolved = await tool('save', create(ambiguous, 'Called FAKE Broker Contact', {contactId}));
assert.equal(resolved.contactId, contactId);
await tool('undo', resolved);
const original = "Called FAKE Broker Contact 1 about FAKE Warehouse 1, follow up next Tuesday";
const p = await preview(original);
const payload = create(p, original, {contactId, propertyId, opportunityId: opportunity.id,
    companyId: context.company?.id || '', followUp: p.facts.followUp, task: true});
const [first, replay] = await Promise.all([tool('save', payload), tool('save', payload)]);
assert.equal(first.id, replay.id);
assert.equal(first.originalWording, original);
for (const [scope, id] of [['Contact', contactId], ['RealEstateProperty', propertyId], ['Opportunity', opportunity.id]]) {
    const related = await request(scope + '/' + id + '/eliQuickActivities');
    assert.ok(related.list.some(row => row.id === first.id), scope);
}
const edited = await tool('edit', {...payload, id: first.id, revision: first.revision, notes: 'FAKE corrected note'});
assert.equal(edited.notes, 'FAKE corrected note');
assert.equal(edited.originalWording, original);
const tasks = async () => (await request('Task?maxSize=200')).list.filter(t => t.name === 'Follow up — FAKE Quick Log opportunity');
assert.equal((await tasks()).length, 1);
assert.equal((await request('Task/' + (await tasks())[0].id)).dateEndDate, '2026-12-15');
assert.equal((await tool('undo', {id: edited.id, revision: edited.revision})).undone, true);
assert.equal((await tasks()).length, 0);
assert.equal((await tool('save', payload)).undone, true);

const statusOriginal = 'Property no longer available at FAKE Warehouse 1';
const statusPreview = await preview(statusOriginal);
const before = await request('RealEstateProperty/' + propertyId);
assert.equal(before.status, 'Available');
const changed = await tool('save', create(statusPreview, statusOriginal, {propertyId, status: 'Off Market'}));
assert.equal((await request('RealEstateProperty/' + propertyId)).status, 'Off Market');
await tool('undo', changed);
assert.equal((await request('RealEstateProperty/' + propertyId)).status, 'Available');

const listing = example[8][0];
const newProperty = {street: '30 Lake Drive', town: 'Edison', state: 'NJ', size: '50000', docks: '4'};
const duplicatePreview = await preview(listing);
const existingProperty = await request('RealEstateProperty/' + propertyId);
const sameAddress = create(duplicatePreview, listing, {newProperty: {
    street: existingProperty.addressStreet, town: existingProperty.addressCity, state: existingProperty.addressState,
}});
await tool('save', sameAddress, {status: 409});
const duplicate = await tool('save', {...sameAddress, confirmDuplicates: {RealEstateProperty: true}});
assert.notEqual(duplicate.propertyId, propertyId);
await tool('undo', duplicate);
const added = await tool('save', create(await preview(listing), listing, {newProperty, newCompany: {name: 'FAKE New Quick Log Company'}, newContact: {
    lastName: 'FAKE New Quick Log Contact', role: 'Prospect',
}}));
const newRecord = await request('RealEstateProperty/' + added.propertyId);
assert.equal(newRecord.eliAvailableSf, 50000);
assert.equal(newRecord.eliDocks, 4);
assert.equal(newRecord.eliClearHeight, null);
assert.equal(newRecord.eliOffering, null);
assert.equal((await request('Contact/' + added.contactId)).accountId, added.companyId);
await tool('undo', added);
await request('RealEstateProperty/' + added.propertyId, undefined, {status: 404});
await request('Contact/' + added.contactId, undefined, {status: 404});
await request('Account/' + added.companyId, undefined, {status: 404});

const reqs = async () => (await request('RealEstateRequest?maxSize=200')).list.length;
const count = await reqs();
const requirement = example[2][0];
const req = await tool('save', create(await preview(requirement), requirement,
    {contactId, requirement: {name: 'FAKE Quick Log Requirement', size: '20000', town: 'Edison'}}));
assert.equal(await reqs(), count + 1);
await tool('undo', req);
assert.equal(await reqs(), count);
await tool('save', create(await preview(listing), listing), {status: 400});
const manual = await request(workspace + 'quick-log-save',
    {contactId, propertyId, date: today, submissionKey: 'quick-log-language-offline', notes: 'FAKE manual offline log'},
    {server: offline});
assert.ok((await request('Contact/' + contactId + '/eliQuickActivities')).list.some(row => row.id === manual.id));
assert.ok((await request('RealEstateProperty/' + propertyId + '/eliQuickActivities')).list.some(row => row.id === manual.id));
assert.ok((await request(workspace + 'queue')).every(row => row.status !== 'Sent'));
console.log('Quick Log language examples, linking, replay, edit, undo, manual offline save and no Sent state passed.');
