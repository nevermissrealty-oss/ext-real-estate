define('eli-industrial-crm:views/loopnet-client', [], () => {
    const endpoint = 'EliLoopNet/';
    const options = {error: xhr => { xhr.errorIsHandled = true; }};
    const storageKey = userId => `eliLoopNetExtension:${userId}`;
    const get = (operation, data = {}) => Espo.Ajax.getRequest(endpoint + operation, data, options);
    const post = (operation, data) => Espo.Ajax.postRequest(endpoint + operation, data, options);
    const call = async (id, request) => {
        if (!/^[a-p]{32}$/.test(id || '') || !globalThis.chrome?.runtime?.sendMessage) {
            throw new Error('Connect the Property Enrichment extension from Connectors first.');
        }
        return new Promise((resolve, reject) => {
            chrome.runtime.sendMessage(id, {service: 'eli-loopnet', ...request}, response => {
                if (chrome.runtime.lastError || !response) {
                    reject(new Error('The Property Enrichment extension is unavailable in this browser.'));
                } else {
                    resolve(response);
                }
            });
        });
    };
    return {get, post, call, storageKey, access: () => get('access').then(() => true, () => false)};
});
