import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

assert.equal(process.env.ELI_DISPOSABLE_IMPORT_FIXTURE, '1', 'Use a disposable synthetic fixture only.');
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8460);
const passwords = {
    'eli.fixture': process.env.ELI_APPROVER_PASSWORD,
    'broker.fixture': process.env.ELI_BROKER_PASSWORD,
    admin: process.env.ELI_FIXTURE_PASSWORD,
};
let checks = 0;
function check(value, message) {
    checks++;
    assert.ok(value, message);
}
function equal(actual, expected, message) {
    checks++;
    assert.deepEqual(actual, expected, message);
}

async function call(path, body, {actor = 'eli.fixture', status = 200, method = body ? 'POST' : 'GET'} = {}) {
    const headers = {'Content-Type': 'application/json'};
    if (actor) {
        assert.ok(passwords[actor], 'Set the synthetic fixture credential.');
        headers['Espo-Authorization'] = Buffer.from(actor + ':' + passwords[actor]).toString('base64');
    }
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {method, headers,
        body: body === undefined ? undefined : JSON.stringify(body)});
    equal(response.status, status, path + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return response.ok ? response.json() : null;
}
const route = 'EliSpreadsheetImport';
const preview = input => call(route + '/preview', input);
const apply = (input, data, options) => call(route + '/apply', {...input, token: data.token, reviewId: data.reviewId, expires: data.expires, confirmed: true}, options);
const undo = (id, options) => call(route + '/undo', {id}, options);
const {user} = await call('App/user');
const assigned = {assignedUserId: user.id, teamsIds: [user.defaultTeamId]};
const add = (scope, values) => call(scope, {...assigned, ...values});
const list = async (scope, filter, value) => (await call(scope + '?maxSize=100&' + new URLSearchParams({
    'where[0][type]': 'equals', 'where[0][attribute]': filter, 'where[0][value]': value,
}))).list;
const company = (await list('Account', 'name', 'FAKE Base Company'))[0] ?? await add('Account', {name: 'FAKE Base Company', website: 'https://before.example.invalid', phoneNumber: '+17325550100'});
const contact = (await list('Contact', 'emailAddress', 'duplicate@fixture.test'))[0] ?? await add('Contact', {firstName: 'FAKE', lastName: 'Original Contact', emailAddress: 'duplicate@fixture.test'});
const property = (await list('RealEstateProperty', 'addressStreet', '18 FAKE Test St'))[0] ?? await add('RealEstateProperty', {name: 'FAKE Original Property', addressStreet: '18 FAKE Test St',
    addressCity: 'Edison', addressState: 'NJ', eliAvailableSf: 25000, type: 'Warehouse', eliOffering: 'Lease'});
const originalProperty = await call('RealEstateProperty/' + property.id);
const namePreview = await preview({kind: 'contacts', file: 'same-name.csv',
    contents: 'First Name,Last Name\nfake,original contact.\n'});
equal(namePreview.rows[0].visibleTarget, contact.id, 'Same-name contact warns and links the existing record');
const addressPreview = await preview({kind: 'properties', file: 'same-address.csv',
    contents: 'Property Name,Address,City,State\nFAKE Variant,18 fake test street.,Edison,nj\nFAKE Other Town,18 fake test street.,Dayton,NJ\n'});
equal(addressPreview.rows[0].visibleTarget, property.id, 'Same street, town and state links the existing property');
equal(addressPreview.rows[1].duplicate, '', 'Same street in a different town does not warn');

await call(route, undefined, {actor: null, status: 401});
await call(route, undefined, {actor: 'broker.fixture', status: 403});
await call(route + '/preview', {}, {actor: 'broker.fixture', status: 403});
await call(route, undefined, {actor: 'admin'});

for (const format of ['csv', 'xlsx']) {
    for (const [kind, scope, existing, bad, expectedChanges, checkField, proposed] of [
        ['companies', 'Account', company, 1, 'website', 'website', 'https://after.example.invalid'],
        ['contacts', 'Contact', contact, 2, 'lastName', 'lastName', 'Import Contact'],
        ['properties', 'RealEstateProperty', property, 1, 'eliAvailableSf', 'eliAvailableSf', 44000],
    ]) {
        const file = `${kind}.${format}`;
        const buffer = await readFile(new URL('./fixtures/spreadsheet/' + file, import.meta.url));
        const input = {kind, file, contents: buffer.toString(format === 'xlsx' ? 'base64' : 'utf8')};
        const first = await preview(input);
        check(first.headers.includes('Spare Column'), 'Unknown columns remain visible');
        check(!Object.values(first.mapping).includes('Spare Column'), 'Unknown columns stay unmapped');
        equal(first.empty, 1, 'Ignore the blank row');
        equal(first.rows.filter(row => row.errors.length).length, bad, 'Count row-specific errors');
        equal(first.rows.filter(row => row.duplicate && row.action === 'skip').length, 2, 'Default-skip live and within-file duplicates');
        check(first.rows[0].changes.some(change => change.field === expectedChanges && change.after === proposed), 'Show before/after');
        const accepted = {...input, decisions: {2: 'update'}};
        await apply(accepted, first, {status: 409});
        const revised = await preview(accepted);
        const result = await apply(accepted, revised);
        equal(result.counts, {created: 1, updated: 1, skipped: 1, errors: bad, empty: 1}, 'Apply only accepted rows');
        check(result.issues.some(issue => issue.row === 4 && issue.result === 'Skipped'), 'Record duplicate row in audit');
        check(result.issues.some(issue => issue.row === 5 && issue.result === 'Error'), 'Record error row in audit');
        const again = await apply(accepted, revised);
        check(again.replayed && again.id === result.id, 'Retry returns same batch');
        equal((await call(scope + '/' + existing.id))[checkField], proposed, 'Update explicitly selected record');
        const [field, value] = kind === 'contacts' ? ['emailAddress', 'second@fixture.test'] :
            kind === 'companies' ? ['name', 'FAKE New Company'] : ['addressStreet', '19 FAKE Test Street'];
        equal((await list(scope, field, value)).length, 1, 'Create and persist the approved new record');
        const history = await call(route);
        check(history.batches.some(batch => batch.id === result.id && batch.by && batch.importedAt && batch.file === file),
            'Audit identifies actor, time and file');
        await undo(result.id, {actor: 'broker.fixture', status: 403});
        const undone = await undo(result.id);
        check(undone.undoneAt, 'Undo audit retained');
        const before = scope === 'RealEstateProperty' ? originalProperty : existing;
        equal((await call(scope + '/' + existing.id))[checkField], before[checkField], 'Restore exact prior field value');
        equal((await list(scope, field, value)).length, 0, 'Remove only the created record');
    }
}

const manual = {kind: 'contacts', file: 'keep-both.csv', contents: 'Last Name,Email\nFAKE Explicit Duplicate,duplicate@fixture.test\n',
    decisions: {2: 'new'}};
const copied = await apply(manual, await preview(manual));
equal(copied.counts.created, 1, 'Explicit import-as-new adds a separate duplicate');
await undo(copied.id);
equal((await call('Contact/' + contact.id)).lastName, 'Original Contact', 'Undo preserves original duplicate');

const dependencies = {kind: 'companies', file: 'retained-link.csv', contents: 'Company Name\nFAKE Imported Company With Contact\n'};
const dependentBatch = await apply(dependencies, await preview(dependencies));
const [dependentCompany] = await list('Account', 'name', 'FAKE Imported Company With Contact');
await add('Contact', {lastName: 'FAKE Later Linked Contact', accountId: dependentCompany.id});
await undo(dependentBatch.id, {status: 409});
check(await call('Account/' + dependentCompany.id), 'Undo keeps an imported record with a later link');

const keep = {kind: 'companies', file: 'changed-after.csv', contents: 'Company Name,Website\nFAKE Base Company,https://guard.example.invalid\n',
    decisions: {2: 'update'}};
const guarded = await apply(keep, await preview(keep));
await call('Account/' + company.id, {website: 'https://manual.example.invalid'}, {method: 'PUT'});
await undo(guarded.id, {status: 409});
equal((await call('Account/' + company.id)).website, 'https://manual.example.invalid', 'Undo protects later edits');

const propertyName = (await call('RealEstateProperty/' + property.id)).name;
const linkedKinds = [
    ['requirements', 'Requirement Name,Company Name,Transaction Type,Towns\nFAKE Linked Requirement,FAKE Base Company,Lease,Edison\n'],
    ['listings', `Listing Name,Property Name\nFAKE Linked Listing,${propertyName}\n`],
    ['opportunities', 'Opportunity Name,Company Name,Pipeline,Stage,Close Date,Opportunity Value\nFAKE Linked Opportunity,FAKE Base Company,Tenant & Buyer Representation,New Leads,12/17/2026,12345\nFAKE Amount Unrecorded,FAKE Base Company,Tenant & Buyer Representation,New Leads,12/17/2026,\n'],
    ['tasks', `Task Name,Property Name,Due Date\nFAKE Linked Task,${propertyName},2026-12-21\nFAKE Ambiguous Date,${propertyName},03/04/2027\n`],
    ['notes', `Title,Property Name,Body\nFAKE Working Note,${propertyName},Synthetic note only\n`],
];
for (const [kind, contents] of linkedKinds) {
    const input = {kind, file: kind + '.csv', contents};
    const plan = await preview(input);
    equal(plan.rows[0].errors, [], kind + ' approved row');
    check(Object.keys(plan.rows[0].linkedNames).length > 0, kind + ' named linking');
    if (kind === 'tasks') check(plan.rows[1].errors.some(error => error.includes('date')), 'Ambiguous numeric date is a row error');
    const result = await apply(input, plan);
    equal(result.counts.created, kind === 'opportunities' ? 2 : 1, kind + ' creates approved rows');
    if (kind === 'opportunities') {
        const board = await call('EliOpportunityPipelines');
        equal(board.deals.find(row => row.name === 'FAKE Linked Opportunity')?.amount, 12345, 'Mapped opportunity value appears on board');
        equal(board.deals.find(row => row.name === 'FAKE Amount Unrecorded')?.amount, null, 'Blank opportunity value remains unknown');
    }
    await undo(result.id);
}
const excelDates = {kind: 'tasks', file: 'task-dates.xlsx', contents:
    (await readFile(new URL('./fixtures/spreadsheet/task-dates.xlsx', import.meta.url))).toString('base64')};
const datePlan = await preview(excelDates);
equal(datePlan.empty, 1, 'Preserve worksheet row gaps');
equal(datePlan.rows[0].values.dateEndDate, '2026-12-21', 'Read the Excel calendar date');
equal(datePlan.rows[1].line, 4, 'Report original Excel row number');
check(datePlan.rows[1].errors.some(error => error.includes('formulas')), 'Formulas are rejected before Apply');
const dated = await apply(excelDates, datePlan);
equal(dated.counts.created, 1, 'Import the valid date row');
equal(dated.counts.errors, 1, 'Skip formula cells');
equal((await list('Task', 'name', 'FAKE Excel Date Task'))[0].dateEndDate, '2026-12-21', 'Persist ISO date');
await undo(dated.id);

check(!(await call('EliWorkspace/queue', undefined, {actor: 'admin'})).some(draft => draft.status === 'Sent'), 'No Sent drafts');
equal((await call('Email', undefined, {actor: 'admin'})).list, [], 'No Email rows');
console.log(`PASS: ${checks} checks. Seven CSV/XLSX samples, all eight types, permissions, preview, duplicate decisions, row errors, replay, undo and audit.`);
