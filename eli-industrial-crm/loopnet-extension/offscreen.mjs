import {lookupAll} from './lookup.mjs';

let active;
chrome.runtime.onMessage.addListener((message, sender, send) => {
    if (sender.id !== chrome.runtime.id || message?.target !== 'lookup') return;
    if (message.type === 'cancel') {
        if (active?.id === message.job) active.controller.abort();
        send({status: 'cancelled'});
        return;
    }
    if (message.type !== 'lookup') return;
    if (active) {
        send({status: 'error'});
        return;
    }
    const controller = new AbortController();
    active = {id: message.job, controller};
    const result = lookupAll(message.address, controller.signal);
    result.then(send, () => send({status: controller.signal.aborted ? 'cancelled' : 'error'}))
        .finally(() => { active = undefined; });
    return true;
});
