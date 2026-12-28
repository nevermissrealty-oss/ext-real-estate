import {mkdir, copyFile, writeFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {providerHosts, photoHosts} from './sources.mjs';

const [, , value, directory] = process.argv;
const url = new URL(value);
if (!directory || url.href !== url.origin + '/' || url.username || url.password ||
    (url.protocol !== 'https:' && !(url.protocol === 'http:' && url.hostname === '127.0.0.1'))) {
    throw new Error('Usage: node configure.mjs https://crm.example.com NEW_OUTPUT_DIRECTORY');
}
const destination = resolve(directory);
await mkdir(destination);
for (const file of ['worker.mjs', 'offscreen.html', 'offscreen.mjs', 'lookup.mjs', 'sources.mjs', 'specs.mjs']) {
    await copyFile(new URL(`./${file}`, import.meta.url), resolve(destination, file));
}
const manifest = {
    manifest_version: 3,
    name: 'Eli CRM Property Enrichment',
    version: '1.2.0',
    // Public Chrome package identity. No private signing key is part of this build.
    key: 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtFLIT2Ke5d1rvJJ/R68zryGtgJDl9A/bQiXkPwXpLCtf4l6nxnc5fXMATQvHEAFOIlze9NMeWC4ZcQU4piGZCDfZrIrA+Og9B+lBmDAwIXjZakChXUoFYHlWItwnTScX5DFux3Q3SJfZmsa+knsQiHARNr9r4CnD2LRDU9R9KDDsmKpHACKG7R0OAhID2Fk3DCje1/PtSauDChvr7LpnhNYuFRca+PtsnkqLv0Bcwt2IwMTWR3NCDOIq/FzWR8NugJjGOkeqsbd7b6pSeq+r0aYcqAcYDadeG3SFKurCAen0a3INS0Uj6DBpc0/pu3AGwmPA8WxpdtSv4JDjYUm2CQIDAQAB',
    minimum_chrome_version: '116',
    description: 'One-time signed-in CRM requests for logged-out public Property Enrichment.',
    background: {service_worker: 'worker.mjs', type: 'module'},
    permissions: ['offscreen'],
    host_permissions: [...providerHosts, ...photoHosts].map(host => `https://${host}/*`).concat(`${url.protocol}//${url.hostname}/*`),
    externally_connectable: {matches: [`${url.protocol}//${url.hostname}/*`]},
};
await writeFile(resolve(destination, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
await writeFile(resolve(destination, 'origin.mjs'), `export const crmOrigin = ${JSON.stringify(url.origin)};\n`);
console.log(`Load unpacked: ${destination}`);
