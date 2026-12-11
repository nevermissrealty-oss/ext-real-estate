import assert from "node:assert/strict";

// This test confirms deletion. Point it only at a disposable private connector fixture.
assert.equal(process.env.ELI_DISPOSABLE_CONNECTOR_FIXTURE, "1");
// Connect to a disposable Chromium profile using a loopback debugging port.
const password = process.env.ELI_BROKER_PASSWORD;
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8315);
if (!Number.isInteger(port) || port < 1024 || port > 65535) throw new Error('Invalid fixture HTTP port.');
const url = `http://127.0.0.1:${port}/`;
if (!password) throw new Error('Set ELI_BROKER_PASSWORD for the synthetic broker.');
const target = await fetch('http://127.0.0.1:9351/json/list').then(r => r.json());
const socket = new WebSocket(target.find(tab => tab.type === 'page').webSocketDebuggerUrl);
await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve, {once: true});
    socket.addEventListener('error', reject, {once: true});
});
let id = 0;
const waiting = new Map();
socket.addEventListener('message', event => {
    const data = JSON.parse(event.data);
    if (!waiting.has(data.id)) return;
    const {resolve, reject} = waiting.get(data.id);
    waiting.delete(data.id);
    data.error ? reject(new Error(data.error.message)) : resolve(data.result);
});
function cdp(method, params = {}) {
    return new Promise((resolve, reject) => {
        const request = ++id;
        waiting.set(request, {resolve, reject});
        socket.send(JSON.stringify({id: request, method, params}));
    });
}
async function evaluate(expression) {
    const result = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description ?? expression);
    return result.result.value;
}
async function expect(expression) {
    for (let i = 0; i < 60; i++) {
        if (await evaluate(expression)) return;
        await new Promise(resolve => setTimeout(resolve, 500));
    }
    throw new Error(`Timed out: ${expression}; page: ${await evaluate('document.body?.innerText.slice(-900)')}`);
}

async function api(route, body, admin = false) {
    const login = admin ? 'admin:' + process.env.ELI_FIXTURE_PASSWORD : 'broker.fixture:' + password;
    const response = await fetch(url + 'api/v1/' + route, {
        method: body ? 'POST' : 'GET',
        headers: {'Espo-Authorization': Buffer.from(login).toString('base64'), 'Content-Type': 'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, 200, route + ' ' + (response.headers.get('X-Status-Reason') || ''));
    return response.json();
}

const count = async () => (await api('EliWorkspace/summary', null, true)).fixtureCount;
async function outlookCards(status) {
    await expect(`['Outlook Mail','Outlook Calendar'].every(title =>
        [...document.querySelectorAll('.ec-card')].some(card => card.querySelector('h2').textContent === title &&
            card.querySelector('.ec-pill').textContent === ${JSON.stringify(status)}))`);
}

try {
    await cdp('Page.navigate', {url: url + '#EliConnectors'});
    await expect("document.querySelector('input[type=password], .ec-card')");
    if (await evaluate("!!document.querySelector('input[type=password]')")) {
        await evaluate(`(() => {
            const pass = document.querySelector('input[type=password]');
            const form = pass.closest('form');
            form.querySelector('input:not([type=password])').value = 'broker.fixture';
            pass.value = ${JSON.stringify(password)};
            form.querySelector('button[type=submit], input[type=submit]').click();
        })()`);
    }
    await outlookCards('Not connected');
    const initial = await count();
    for (const expected of [initial + 1, 1]) {
        const result = await api('EliConnectors', {connector: 'outlook', operation: 'connect'});
        assert.equal(result.message, 'Connected to the synthetic account.');
        assert.equal((await api('EliConnectors')).outlook.connected, true);
        assert.equal(await count(), expected);
        await evaluate("document.querySelector('[data-action=refresh]').click()");
        await outlookCards('Connected');

        const cleanup = await api('EliWorkspace/cleanup', {
            count: expected, confirmation: 'DELETE ' + expected + ' FAKE RECORDS',
        }, true);
        assert.ok(cleanup.deleted > 0);
        if (expected === 1) assert.equal(cleanup.deleted, 1);
        assert.equal(await count(), 0);
        assert.equal((await api('EliConnectors')).outlook.connected, false);
        await cdp('Page.reload');
        await new Promise(resolve => setTimeout(resolve, 500));
        await outlookCards('Not connected');
    }
    console.log('PASS: Outlook connect, registry cleanup, both cards disconnected, same-user reconnect and second cleanup.');
} finally {
    socket.close();
}
