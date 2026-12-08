// Connect to a disposable Chromium profile using a loopback debugging port.
const password = process.env.ELI_APPROVER_PASSWORD;
const port = Number(process.env.ELI_FIXTURE_PORT ?? 8315);
if (!Number.isInteger(port) || port < 1024 || port > 65535) throw new Error('Invalid fixture HTTP port.');
const url = `http://127.0.0.1:${port}/`;
if (!password) throw new Error('Set ELI_APPROVER_PASSWORD for the synthetic approver.');
const target = await fetch('http://127.0.0.1:9339/json/list').then(r => r.json());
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
try {
    await cdp('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
    await cdp('Page.navigate', {url: `${url}#EliWorkspace`});
    await expect("document.querySelector('input[type=password], [data-panel=queue]')");
    if (await evaluate("!!document.querySelector('input[type=password]')")) {
        await evaluate(`(() => {
            const pass = document.querySelector('input[type=password]');
            const form = pass.closest('form');
            form.querySelector('input:not([type=password])').value = 'eli.fixture';
            pass.value = ${JSON.stringify(password)};
            form.querySelector('button[type=submit], input[type=submit]').click();
        })()`);
    }
    await expect("document.querySelector('[data-panel=queue]')");
    await evaluate("document.querySelector('[data-panel=queue]').click()");
    await expect("document.querySelector('.eli-card textarea') || document.body.innerText.includes('There are no drafts to review.')");
    await expect("innerWidth === 390 && document.querySelector('.eli-workspace').scrollWidth <= 390");
    console.log('PASS: Approval Queue at 390px.');
    const manifest = await evaluate(`fetch(document.querySelector('link[rel=manifest]').href).then(r => r.json())`);
    if (manifest.name !== 'Eli CRM') throw new Error('Manifest name mismatch');
    if (process.env.ELI_TEST_DECISION === '1') {
        const started = Date.now();
        await expect(`Array.from(document.querySelectorAll('.eli-card button')).some(b => b.textContent === 'Approve dry run')`);
        await evaluate(`Array.from(document.querySelectorAll('.eli-card button')).find(b => b.textContent === 'Approve dry run').click()`);
        await expect(`document.querySelector('.eli-status').textContent.includes('no message sent')`);
        if (Date.now() - started >= 60000) throw new Error('390px approval took more than 60 seconds');
    }
    const getChoice = scope => evaluate(`Espo.Ajax.getRequest('EliWorkspace/choices', {scope: ${JSON.stringify(scope)}}).then(rows => rows.find(row => row.name === ${JSON.stringify(scope === 'RealEstateProperty' ? 'FAKE Warehouse 1' : 'FAKE Requirement 1')})?.id)`);
    const property = await getChoice('RealEstateProperty');
    const requirement = await getChoice('RealEstateRequest');
    await evaluate(`location.hash = ${JSON.stringify(`#RealEstateProperty/view/${property}`)}`);
    await expect(`document.querySelector('[data-name="eliAvailableSf"]') && document.body.innerText.includes('24,000')`);
    await expect('document.documentElement.scrollWidth <= 390');
    console.log('PASS: Property detail at 390px.');
    await evaluate(`location.hash = ${JSON.stringify(`#EliWorkspace/match/id=${requirement}`)}`);
    await expect(`document.querySelector('.eli-panel select')?.value === ${JSON.stringify(requirement)}`);
    await evaluate(`Array.from(document.querySelectorAll('button')).find(button => button.textContent === 'Find matching properties').click()`);
    await expect(`document.body.innerText.includes('Matches (13)')`);
    await expect('document.documentElement.scrollWidth <= 390');
    console.log('PASS: Requirement matcher at 390px.');
    await evaluate("location.hash = '#';");
    await expect("document.querySelector('.eli-today-queue')?.innerText.includes('Showings today')");
    await expect('document.documentElement.scrollWidth <= 390');
    console.log('PASS: Today dashboard and manifest at 390px in Chromium.');
} finally {
    socket.close();
}
