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
for (const file of ['worker.mjs', 'offscreen.html', 'offscreen.mjs', 'lookup.mjs', 'sources.mjs', 'refresh.mjs']) {
    await copyFile(new URL(`./${file}`, import.meta.url), resolve(destination, file));
}
const manifest = {
    manifest_version: 3,
    name: 'Eli CRM LoopNet Enrichment',
    version: '1.0.0',
    minimum_chrome_version: '116',
    description: 'One-time signed-in CRM requests for logged-out public LoopNet enrichment.',
    background: {service_worker: 'worker.mjs', type: 'module'},
    permissions: ['offscreen', 'alarms', 'storage'],
    host_permissions: [...providerHosts, ...photoHosts].map(host => `https://${host}/*`).concat(`${url.protocol}//${url.hostname}/*`),
    externally_connectable: {matches: [`${url.protocol}//${url.hostname}/*`]},
};
await writeFile(resolve(destination, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
await writeFile(resolve(destination, 'origin.mjs'), `export const crmOrigin = ${JSON.stringify(url.origin)};\n`);
console.log(`Load unpacked: ${destination}`);
