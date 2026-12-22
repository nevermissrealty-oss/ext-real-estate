import {crmOrigin} from './origin.mjs';
import {schedule, continuation, refreshBatch} from './refresh.mjs';

let opening;
let runningRefresh = false;
let manual = 0;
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
        chrome.storage.local.get('refreshToken').then(({refreshToken}) => send({status: 'ready', weekly: !!refreshToken}));
        return true;
    }
    if (request.type === 'configure') {
        if (request.token !== null && !/^[a-f0-9]{64}$/.test(request.token || '')) return;
        (async () => {
            if (request.token) {
                await chrome.storage.local.set({refreshToken: request.token});
                await chrome.alarms.create(schedule, {periodInMinutes: 10080});
            } else {
                await disconnect();
            }
            send({status: 'ready', weekly: !!request.token});
        })().catch(() => send({status: 'error'}));
        return true;
    }
    if (!['lookup', 'cancel'].includes(request.type) || !/^[a-f0-9-]{36}$/.test(request.job ?? '')) return;
    (async () => {
        if (request.type === 'lookup' && runningRefresh) {
            send({status: 'error'});
            return;
        }
        if (request.type === 'lookup') manual++;
        try {
            await ensureDocument();
            send(await chrome.runtime.sendMessage({target: 'lookup', type: request.type, address: request.address, job: request.job}));
        } finally {
            if (request.type === 'lookup') manual--;
        }
    })().catch(() => send({status: 'error'}));
    return true;
});

async function disconnect(expectedToken = null) {
    if (expectedToken && (await chrome.storage.local.get('refreshToken')).refreshToken !== expectedToken) return;
    await chrome.storage.local.remove('refreshToken');
    await chrome.alarms.clear(schedule);
    await chrome.alarms.clear(continuation);
}

chrome.runtime.onStartup.addListener(async () => {
    const {refreshToken} = await chrome.storage.local.get('refreshToken');
    if (refreshToken && !await chrome.alarms.get(schedule)) await chrome.alarms.create(schedule, {periodInMinutes: 10080});
});

chrome.alarms.onAlarm.addListener(async alarm => {
    if (![schedule, continuation].includes(alarm.name) || runningRefresh) return;
    if (manual) {
        await chrome.alarms.create(continuation, {delayInMinutes: 60});
        return;
    }
    runningRefresh = true;
    try {
        const {refreshToken} = await chrome.storage.local.get('refreshToken');
        if (!refreshToken) return;
        const result = await refreshBatch(crmOrigin, refreshToken, async item => {
            await ensureDocument();
            return chrome.runtime.sendMessage({target: 'lookup', type: 'observe', address: item.address, source: item.source, job: item.id});
        });
        if (result.revoked) await disconnect(refreshToken);
        else if (result.retry || result.more) await chrome.alarms.create(continuation, {delayInMinutes: 60});
    } catch {
        if ((await chrome.storage.local.get('refreshToken')).refreshToken) {
            await chrome.alarms.create(continuation, {delayInMinutes: 60});
        }
    } finally {
        runningRefresh = false;
    }
});
