import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';

// Exercise the actual view without a browser dependency or any provider calls.
class Node {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.attributes = {};
        this.hidden = false;
        this.value = '';
        this.className = '';
        this.classList = {add: (...names) => { this.className += ' ' + names.join(' '); }};
        this.isConnected = true;
    }
    set textContent(value) { this.text = value; this.children = []; }
    get textContent() { return (this.text || '') + this.children.map(node => node.textContent).join(''); }
    get childNodes() { return this.children; }
    get options() { return this.children; }
    get text() { return this._text || ''; }
    set text(value) { this._text = value; }
    append(...nodes) {
        for (let node of nodes) {
            if (typeof node === 'string') {
                const text = new Node('#text');
                text.textContent = node;
                node = text;
            }
            if (node.parentElement) node.parentElement.children = node.parentElement.children.filter(child => child !== node);
            node.parentElement = this;
            this.children.push(node);
        }
    }
    replaceChildren(...nodes) { this.text = ''; this.children = []; this.append(...nodes); }
    prepend(node) { node.parentElement = this; this.children.unshift(node); }
    setAttribute(name, value) { this.attributes[name] = value; }
    querySelector(selector) {
        for (const node of this.children) {
            if (selector.startsWith('.') ? node.className.split(' ').includes(selector.slice(1)) : node.tag === selector) return node;
            const found = node.querySelector(selector);
            if (found) return found;
        }
        return null;
    }
    remove() {
        this.parentElement.children = this.parentElement.children.filter(child => child !== this);
    }
    focus() {}
}
class Option extends Node {
    constructor(text, value) {
        super('option');
        this.textContent = text;
        this.value = value;
    }
}

let Workspace;
vm.runInNewContext(await readFile(new URL('../src/files/client/custom/modules/eli-industrial-crm/src/views/workspace.js', import.meta.url), 'utf8'), {
    document: {createElement: tag => new Node(tag)},
    Option,
    define: (_name, _deps, factory) => { Workspace = factory(class {}); },
});

async function create({available = false, failedPreflight = false, failedRequest = false, unavailableReply = false} = {}) {
    const parent = new Node('main');
    const view = new Workspace();
    view.options = {assistant: true};
    view.getUser = () => ({get: field => field === 'firstName' ? 'FAKE' : null});
    view.notice = () => {};
    const calls = [];
    view.get = async (route, query) => {
        if (route === 'summary') {
            if (failedPreflight) throw new Error('Unavailable');
            return {assistantAiAvailable: available};
        }
        return [{id: 'fake-record', name: query.scope === 'RealEstateRequest' ? 'FAKE Requirement 1' : 'FAKE Warehouse 1'}];
    };
    view.post = async (route, body) => {
        calls.push({route, body});
        if (route === 'assistant-ai') {
            if (failedRequest) throw new Error('Unavailable');
            return unavailableReply ? {available: false, message: 'AI is offline.'} :
                {available: true, answer: {kind: 'clarify', message: 'Original online answer'}};
        }
        if (body.kind !== 'search') return {kind: 'tasks', total: 0, tasks: []};
        const records = body.query === 'Edison' ? [{name: 'FAKE Inventory Edison', label: 'Property',
            scope: 'RealEstateProperty', id: 'fake-edison'}] : [];
        return {total: records.length, records};
    };
    view.renderAiEvidence = (reply, answer) => { reply.textContent = answer.message; };
    await view.askAi(parent);
    const prompt = parent.querySelector('.eli-assist-prompt');
    const send = async text => { prompt.value = text; await parent.querySelector('.eli-assist-send').onclick(); };
    return {parent, calls, prompt, send, banner: parent.querySelector('.alert')};
}

const offline = await create();
assert.equal(offline.banner.hidden, false, 'Offline notice must appear before typing.');
assert.match(offline.banner.textContent, /AI offline — keyword search only/);
assert.equal(offline.prompt.value, '');
assert.equal(offline.prompt.placeholder, 'Search by town, address, company…');
await offline.send('Edison');
let reply = offline.parent.querySelector('.eli-assist-message-reply');
assert.match(reply.textContent, /1 literal keyword results/);
assert.equal(reply.querySelector('a').href, '#RealEstateProperty/view/fake-edison');
await offline.send('Show available warehouses in Edison');
assert.match(offline.parent.textContent, /0 literal keyword results/);
assert.match(offline.parent.textContent, /No keyword match found\. Try a shorter keyword/);
assert.match(offline.parent.textContent, /This does not mean no matching properties exist/);
assert.ok(!offline.parent.textContent.includes('No records found.'));
assert.ok(offline.calls.every(call => call.route !== 'assistant-ai'), 'Known offline mode must not call the provider route.');
await offline.send('Tasks Company');
assert.equal(offline.calls.at(-1).body.kind, 'search', 'Keyword input must not be interpreted as a topic.');

const online = await create({available: true});
assert.equal(online.banner.hidden, true);
assert.equal(online.prompt.placeholder, 'Ask about a property, requirement, or follow-up…');
assert.equal(online.parent.querySelector('.eli-assist-search-hint').textContent, 'Ask about your CRM');
await online.send('Show available warehouses in Edison');
assert.equal(online.parent.querySelector('.eli-assist-message-reply').textContent, 'Original online answer');
assert.equal(online.calls.length, 1);
assert.equal(online.prompt.value, '', 'Clear the question after a successful reply.');
assert.equal(online.calls[0].route, 'assistant-ai');
assert.equal(online.banner.hidden, true, 'Online success must not change mode.');

for (const settings of [{failedRequest: true}, {unavailableReply: true}]) {
    const changed = await create({available: true, ...settings});
    await changed.send('Edison');
    assert.equal(changed.banner.hidden, false);
    assert.equal(changed.prompt.value, 'Edison', 'Keep the question in the composer after failure.');
    assert.equal(changed.prompt.placeholder, 'Search by town, address, company…');
    assert.match(changed.parent.querySelector('.eli-assist-message-reply').textContent, /literal keyword results/);
}
assert.equal((await create({failedPreflight: true})).banner.hidden, false);

await online.send('Show available warehouses in Edison');
assert.equal(online.parent.querySelector('.eli-assist-thread').children.length, 1,
    'An immediate retry updates the previous answer instead of repeating it.');

// Explicit manual topics remain available in offline mode.
const manual = await create();
const taskStarter = manual.parent.querySelector('.eli-assist-starters').children.at(-1);
await taskStarter.onclick();
assert.equal(manual.calls.at(-1).body.kind, 'tasks');
console.log('PASS: offline pre-submit notice, keyword placeholder/results, honest zero matches, online wording, runtime fallback and manual topics.');

const pager = new Node('section');
const drawn = [];
const pagerView = new Workspace();
pagerView.notice = () => {};
pagerView.paginate(pager, 34, 15, (start, end) => drawn.push([start, end]));
const [previous, count, next] = pager.children[0].children;
assert.equal(previous.disabled, true);
assert.equal(count.textContent, '1–15 of 34');
await next.onclick();
assert.equal(count.textContent, '16–30 of 34');
await next.onclick();
assert.equal(next.disabled, true);
assert.equal(count.textContent, '31–34 of 34');
await previous.onclick();
assert.deepEqual(drawn, [[0, 15], [15, 30], [30, 34], [15, 30]]);
console.log('PASS: result paging starts, ends, and returns with accurate totals.');

const pickerView = new Workspace();
pickerView.get = async () => [
    {id: 'one', name: 'Synthetic duplicate', address: 'Edison'},
    {id: 'two', name: 'Synthetic duplicate', address: 'Edison'},
    {id: 'three', name: 'Synthetic duplicate', address: 'Newark'},
];
const picked = new Node('section');
const records = await pickerView.picker(picked, 'Record', 'RealEstateProperty', true);
assert.match(records.options[1].textContent, /Edison.*Record 1 of 2/);
assert.match(records.options[2].textContent, /Edison.*Record 2 of 2/);
assert.match(records.options[3].textContent, /Newark/);
const filter = picked.querySelector('input');
filter.value = 'Newark';
filter.oninput();
assert.deepEqual(records.options.map(option => option.value), ['', 'three']);
console.log('PASS: searchable report picker keeps duplicate records distinct.');
