import {crmOrigin} from './origin.mjs';

let opening;
async function ensureDocument() {
    const context = await chrome.runtime.getContexts({contextTypes: ['OFFSCREEN_DOCUMENT']});
    if (context.length) return;
    opening ??= chrome.offscreen.createDocument({
        url: 'offscreen.html', reasons: ['DOM_PARSER'],
        justification: 'Read public listing text for one explicitly requested CRM lookup.',
    }).finally(() => { opening = undefined; });
    await opening;
}

chrome.runtime.onMessageExternal.addListener((request, sender, send) => {
    if (sender.origin !== crmOrigin || !sender.url || new URL(sender.url).origin !== crmOrigin ||
        request?.service !== 'eli-loopnet') return;
    if (request.type === 'ping') {
        send({status: 'ready', protocol: 2});
        return;
    }
    if (!['lookup', 'result', 'cancel'].includes(request.type) || !/^[a-f0-9-]{36}$/.test(request.job ?? '')) return;
    (async () => {
        await ensureDocument();
        send(await chrome.runtime.sendMessage({target: 'lookup', type: request.type, address: request.address, job: request.job}));
    })().catch(() => send({status: 'error'}));
    return true;
});
