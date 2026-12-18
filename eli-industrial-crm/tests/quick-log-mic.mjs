import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';

const source = await readFile(new URL('../src/files/client/custom/modules/eli-industrial-crm/src/views/quick-log-mic.js', import.meta.url), 'utf8');
function setup(supported = true, prefixed = false) {
    let install;
    const sessions = [];
    class Recognition {
        constructor() { sessions.push(this); }
        start() {}
        stop() { this.onend(); }
        abort() { this.aborted = true; }
    }
    vm.runInNewContext(source, {
        window: supported ? {[prefixed ? 'webkitSpeechRecognition' : 'SpeechRecognition']: Recognition} : {},
        document: {createElement: () => ({setAttribute() {}})},
        Event,
        define: (_name, _deps, factory) => { install = factory(); },
    });
    const events = [];
    const input = {value: 'Existing', maxLength: 1500, dispatchEvent: event => events.push(event.type)};
    const nodes = [];
    const dispose = install(input, {append: (...children) => nodes.push(...children)});
    return {input, events, sessions, dispose, nodes, button: nodes[0], status: nodes[1]};
}

const unsupported = setup(false);
assert.equal(unsupported.button.disabled, true);
assert.match(unsupported.status.textContent, /Dictation needs/);
const supported = setup(true, true);
supported.button.onclick();
assert.equal(supported.button.type, 'button');
assert.match(supported.status.textContent, /Listening/);
supported.sessions[0].onresult({results: [[{transcript: 'called customer'}]]});
assert.equal(supported.input.value, 'Existing called customer');
assert.deepEqual(supported.events, ['input']);
supported.button.onclick();
assert.match(supported.status.textContent, /Review or edit/);

for (const error of ['not-allowed', 'no-speech', 'network', 'audio-capture']) {
    const fixture = setup();
    fixture.button.onclick();
    fixture.sessions[0].onerror({error});
    assert.match(fixture.status.textContent, /type/i);
    assert.equal(fixture.input.value, 'Existing');
    fixture.input.value = 'Typed after failure';
    assert.equal(fixture.input.value, 'Typed after failure');
    fixture.button.onclick();
    assert.equal(fixture.sessions.length, error === 'not-allowed' ? 1 : 2);
}
const leaving = setup();
leaving.button.onclick();
leaving.dispose();
assert.equal(leaving.sessions[0].aborted, true);
assert.equal(leaving.sessions[0].onresult, null);
console.log('PASS: seven microphone scenarios including transcript, stop, unsupported, four errors, and cleanup.');
