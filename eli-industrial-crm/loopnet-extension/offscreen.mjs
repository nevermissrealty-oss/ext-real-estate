import {lookupAll} from './lookup.mjs';

let active;
let completed;
chrome.runtime.onMessage.addListener((message, sender, send) => {
    if (sender.id !== chrome.runtime.id || message?.target !== 'lookup') return;
    if (message.type === 'cancel') {
        if (active?.id === message.job) active.controller.abort();
        send({status: 'cancelled'});
        return;
    }
    if (message.type === 'result') {
        send(active?.id === message.job ? {status: 'pending'} :
            completed?.id === message.job ? completed.result : {status: 'error'});
        return;
    }
    if (message.type !== 'lookup') return;
    if (active) {
        send({status: 'error', outcomes: [{status: 'skipped', reason: 'Another property lookup is already running.'}]});
        return;
    }
    const controller = new AbortController();
    const id = message.job;
    active = {id, controller};
    void lookupAll(message.address, controller.signal).then(
        result => { completed = {id, result}; },
        () => { completed = {id, result: {status: controller.signal.aborted ? 'cancelled' : 'error'}}; },
    ).finally(() => { active = undefined; });
    // Keep the work in the offscreen document. The service worker only relays short messages.
    send({status: 'pending'});
});
