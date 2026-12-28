define('eli-industrial-crm:views/loopnet-client', [], () => {
    const endpoint = 'EliLoopNet/';
    const options = {error: xhr => { xhr.errorIsHandled = true; }};
    const storageKey = userId => `eliLoopNetExtension:${userId}`;
    const get = (operation, data = {}) => Espo.Ajax.getRequest(endpoint + operation, data, options);
    const post = (operation, data) => Espo.Ajax.postRequest(endpoint + operation, data, options);
    const storage = (userId, value) => {
        try {
            const key = storageKey(userId);
            if (value === undefined) return localStorage.getItem(key);
            if (value === null) localStorage.removeItem(key);
            else localStorage.setItem(key, value);
        } catch {
            if (value === undefined) return null;
            throw new Error('This browser could not save pairing. Allow site storage and try again.');
        }
    };
    const call = async (id, request) => {
        if (!/^[a-p]{32}$/.test(id || '') || !globalThis.chrome?.runtime?.sendMessage) {
            throw new Error('Install or enable the approved Property Enrichment extension in this browser, then click Allow.');
        }
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('The Property Enrichment extension did not respond.')), 12000);
            chrome.runtime.sendMessage(id, {service: 'eli-loopnet', ...request}, response => {
                clearTimeout(timer);
                if (chrome.runtime.lastError || !response) {
                    reject(new Error('The approved extension did not answer. Check that it is enabled for this CRM site.'));
                } else {
                    resolve(response);
                }
            });
        });
    };
    const verify = async id => {
        const reply = await call(id, {type: 'ping'});
        if (reply.status !== 'ready' || reply.protocol !== 2) {
            throw new Error('Update the Property Enrichment extension, then click Allow again.');
        }
        return id;
    };
    const paired = (userId, config) => Boolean(config.extensionId) && storage(userId) === config.extensionId;
    const allow = async (userId, config) => {
        await verify(config.extensionId);
        storage(userId, config.extensionId);
    };
    return {get, post, call, verify, paired, allow, storageKey, disconnect: userId => storage(userId, null),
        access: () => get('access').then(() => true, () => false)};
});
