// Static/unit proofs for the Dec 23 Hark batch that do not need a live Espo fixture.
// Run: node eli-industrial-crm/tests/hark-dec23.mjs
import assert from 'node:assert/strict';
import {readFileSync, readdirSync, statSync} from 'node:fs';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {runInNewContext} from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = p => readFileSync(join(root, p), 'utf8');
const walk = dir => readdirSync(dir).flatMap(name => {
    const p = join(dir, name);
    return statSync(p).isDirectory() ? walk(p) : [p];
});

// Item 11 grep proof: no Eli-facing client code or clientDefs calls stock matching.
const clientFiles = walk(join(root, 'src/files/client'));
for (const file of clientFiles) {
    const text = readFileSync(file, 'utf8');
    assert.ok(!/matchingRequests|matchingProperties/.test(text), `stock matching call in ${file}`);
}
for (const scope of ['RealEstateProperty', 'RealEstateRequest']) {
    const defs = JSON.parse(read(`src/files/custom/Espo/Modules/EliIndustrialCRM/Resources/metadata/clientDefs/${scope}.json`));
    assert.deepEqual(defs.bottomPanels, {detail: []}, `${scope} stock bottom panels removed`);
    assert.ok(!JSON.stringify(defs).includes('matchingRequests'), scope);
    assert.ok(!JSON.stringify(defs).includes('matchingProperties'), scope);
}
// Reverse matcher excludes only terminal statuses; blank status is open.
const matching = read('src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/Matching.php');
assert.ok(matching.includes("['Completed', 'Canceled', 'Lost']"), 'terminal-only exclusion');
assert.ok(!matching.includes("'Lost', null"), 'blank status not excluded');

// Item 10 transitions matrix (committed clientDefs mirrors DealStage).
const opp = JSON.parse(read('src/files/custom/Espo/Modules/EliIndustrialCRM/Resources/metadata/clientDefs/Opportunity.json'));
assert.deepEqual(Object.keys(opp.eliPipelines), ['Tenant & Buyer Representation', 'Landlord & Seller Representation']);
assert.deepEqual(opp.eliPipelines['Landlord & Seller Representation'],
    ['New lead', 'Qualified', 'Listing pitch', 'Listing agreement', 'Marketing', 'Offers', 'Negotiation', 'Closed/Won', 'Lost']);
for (const [pipeline, stages] of Object.entries(opp.eliPipelines)) {
    assert.deepEqual(Object.keys(opp.eliStageTransitions[pipeline]), stages);
    for (const from of stages) {
        const expected = from === 'Closed/Won' ? [] : stages.filter(stage => stage !== from);
        assert.deepEqual(opp.eliStageTransitions[pipeline][from], expected, `${pipeline} moves from ${from}`);
    }
}

// Item 6 count phrasings: extract the PHP patterns and run them as JS regexes.
const assist = read('src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/AssistTools.php');
const patternBlock = assist.match(/\$countPatterns = \[([\s\S]*?)\];/)[1];
const patterns = [...patternBlock.matchAll(/'(\/\^[\s\S]*?\/iu)'/g)].map(m =>
    new RegExp(m[1].slice(1, -3).replaceAll("\\'", "'"), 'iu'));
assert.equal(patterns.length, 3, 'three count patterns');
const cases = [
    ['How many properties are available?', undefined],
    ['How many available warehouses in Edison?', 'Edison'],
    ['Count of available properties in Bergen County', 'Bergen County'],
    ['How many warehouses in Edison are available?', 'Edison'],
    ["What's the number of available spaces near Cranbury?", 'Cranbury'],
    ['how many buildings are available in Middlesex County?', 'Middlesex County'],
];
for (const [question, location] of cases) {
    const hit = patterns.map(p => question.match(p)).find(Boolean);
    assert.ok(hit, `count phrasing matches: ${question}`);
    assert.equal(hit[1], location, `location for: ${question}`);
}
assert.ok(assist.includes("$row['nearMiss']"), 'shared nearMiss flag consumed');

// Item 9: Quick Log status change starts unchecked and saves null when unchecked.
const quickLog = read('src/files/client/custom/modules/eli-industrial-crm/src/views/quick-log-language.js');
assert.ok(quickLog.includes("effect('Change Property status', false)"), 'status unchecked by default');
assert.ok(quickLog.includes('changes.status = () => change.check.checked ?'), 'unchecked saves no status change');

// Item 2: required when creating or editing a filled record; legacy blank remains editable.
let DealType;
class EnumField {
    params = {options: ['', 'Lease', 'Unknown']};
    setup() {}
    setRequired() { this.params.required = true; }
}
runInNewContext(read('src/files/client/custom/modules/eli-industrial-crm/src/views/fields/deal-type.js'), {
    define: (_name, _dependencies, factory) => { DealType = factory(EnumField); },
});
for (const [isNew, value, required, canClear] of [
    [true, null, true, true], [false, null, false, true], [false, 'Unknown', true, false], [false, 'Lease', true, false],
]) {
    const view = new DealType();
    view.model = {isNew: () => isNew, get: () => value};
    view.setup();
    assert.equal(Boolean(view.params.required), required);
    assert.equal(view.params.options.includes(''), canClear);
}
for (const [scope, field] of [['RealEstateProperty', 'eliOffering'], ['RealEstateRequest', 'eliTransaction']]) {
    const entity = JSON.parse(read(`src/files/custom/Espo/Modules/EliIndustrialCRM/Resources/metadata/entityDefs/${scope}.json`));
    assert.ok(entity.fields[field].options.includes('Unknown'));
    assert.equal(entity.fields[field].default, null);
}

console.log('hark-dec23 static proofs passed');
