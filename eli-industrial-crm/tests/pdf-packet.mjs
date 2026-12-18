// Disposable, synthetic loopback fixture only. This suite does not send messages.
import assert from 'node:assert/strict';
import {inflateSync} from 'node:zlib';

assert.equal(process.env.ELI_PRIVATE_FIXTURE, '1', 'Use a disposable synthetic fixture.');
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8385);
assert.ok(Number.isInteger(port) && port > 1024 && port < 65536);
const password = process.env.ELI_APPROVER_PASSWORD;
assert.ok(password, 'Set the synthetic approver password.');
let checks = 0;
async function api(path, body, status = 200) {
    const response = await fetch(`http://127.0.0.1:${port}/api/v1/${path}`, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from('eli.fixture:' + password).toString('base64'),
            'Content-Type': 'application/json'},
        body: body ? JSON.stringify(body) : undefined,
    });
    checks++;
    assert.equal(response.status, status, `${path}: ${response.headers.get('X-Status-Reason')}`);
    return response.ok ? response.json() : null;
}
const check = (condition, message) => { checks++; assert.ok(condition, message); };
const pdfPages = encoded => {
    const bytes = Buffer.from(encoded, 'base64');
    check(bytes.subarray(0, 5).toString() === '%PDF-', 'PDF signature');
    return [...bytes.toString('latin1').matchAll(/\/Type\s*\/Page(?!s)\b/g)].length;
};
const requirements = await api('EliWorkspace/choices?scope=RealEstateRequest');
const requirement = requirements.find(row => row.name === 'FAKE Requirement 1');
check(requirement, 'Synthetic requirement is present.');
const properties = await api('EliWorkspace/choices?scope=RealEstateProperty');
const property = properties.find(row => row.name === 'FAKE Warehouse 1');
check(property, 'Synthetic property is present.');
const report = await api('EliWorkspace/report?kind=property&id=' + property.id);
check(!report.rows.some(row => row.some(value => /^(Missing|Not entered)$/i.test(String(value)))),
    'Property preview omits missing-value placeholders.');
const sheet = await api('EliWorkspace/report-pdf?kind=property&id=' + property.id);
check(pdfPages(sheet.pdf) === 1, 'Single sheet occupies one PDF page.');
// Dompdf emits these text runs as UTF-16BE literal strings in compressed page streams.
const renderedText = Buffer.from(sheet.pdf, 'base64').toString('latin1')
    .matchAll(/\/Filter\s*\/FlateDecode[^>]*>>\s*stream\r?\n([\s\S]*?)\r?\nendstream/g);
const text = [...renderedText].map(([, stream]) => inflateSync(Buffer.from(stream, 'latin1')).toString('latin1'))
    .flatMap(stream => [...stream.matchAll(/\bBT\b[^\r\n]*?\[\((.*?)\)\]\s*TJ/g)].map(match => match[1].replaceAll('\0', '')))
    .join('\n');
check(text.includes(property.name) && text.includes('PROPERTY SPECIFICATIONS'), 'Expected client content is rendered in the PDF.');
const internal = /\b(?:commission|ownership|owner|internal)\b/i;
check(!internal.test(text) && !internal.test(report.rows.flat().join('\n')),
    'Client PDF and preview omit commission, ownership, and internal fields.');
const match = await api('EliWorkspace/matches?id=' + requirement.id);
const selected = match.matches.slice(0, 2).map(row => row.id);
check(selected.length === 2, 'At least two synthetic matches.');
const packet = await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: selected});
check(pdfPages(packet.pdf) === 3, 'Packet has a cover and one page per selected property.');
const maximum = match.matches.slice(0, 10).map(row => row.id);
check(maximum.length === 10, 'At least ten synthetic matches for the packet limit.');
const large = await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: maximum});
check(pdfPages(large.pdf) === 11, 'Ten-property packet has exactly eleven pages.');
await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: []}, 400);
await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: [selected[0], selected[0]]}, 400);
await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: ['invalid-id']}, 400);
await api('EliWorkspace/report-packet', {requirementId: requirement.id, propertyIds: Array.from({length: 11}, (_, i) => `fake${i}`)}, 400);
await api('EliWorkspace/report-pdf?kind=property&id=invalid-id', undefined, 404);
console.log(`PASS: ${checks} synthetic PDF and packet checks.`);
