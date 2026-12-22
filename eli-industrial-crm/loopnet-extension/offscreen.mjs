import {lookupAll, observe} from './lookup.mjs';

let active;
chrome.runtime.onMessage.addListener((message, sender, send) => {
    if (sender.id !== chrome.runtime.id || message?.target !== 'lookup') return;
    if (message.type === 'cancel') {
        if (active?.id === message.job) active.controller.abort();
        send({status: 'cancelled'});
        return;
    }
    if (!['lookup', 'observe'].includes(message.type)) return;
    if (active) {
        send({status: 'error'});
        return;
    }
    const controller = new AbortController();
    active = {id: message.job, controller};
    const result = message.type === 'observe' ? observe(message.source, message.address, controller.signal) :
        lookupAll(message.address, controller.signal);
    result.then(send, () => send({status: controller.signal.aborted ? 'cancelled' : 'error'}))
        .finally(() => { active = undefined; });
    return true;
});
