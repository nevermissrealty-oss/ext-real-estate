import assert from 'node:assert/strict';
import {lookup, selectCandidate} from '../loopnet-extension/lookup.mjs';

const address = {street: '42 FAKE Test Court', town: 'Edison', state: 'NJ', zip: '08817'};
const now = new Date('2026-12-21T00:00:00Z');
const active = {source: 'https://www.loopnet.com/Listing/42-fake-test-ct/000001', kind: 'listing',
    address: {...address, street: '42 FAKE Test Ct.'}};
const old = {...active, source: 'https://www.loopnet.com/property/42-fake-test-ct/000001', kind: 'off-market', date: '2023-12-21'};
const recent = {...old, date: '2024-10-21'};
assert.equal(selectCandidate([active, recent], address, now).candidate, active);
assert.equal(selectCandidate([active, {...active, source: active.source + '1'}], address, now).status, 'ambiguous');
assert.equal(selectCandidate([old], address, now).status, 'stale');
assert.equal(selectCandidate([{...old, date: null}], address, now).status, 'stale');
assert.equal(selectCandidate([recent], address, now).candidate, recent);
assert.equal(selectCandidate([{...active, address: {...address, town: 'Other'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([{...active, address: {...address, zip: '07712'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([{...active, address: {...address, street: '420 FAKE Test Court'}}], address, now).status, 'no-match');
assert.equal(selectCandidate([active, {...active}], address, now).status, 'match');

const original = globalThis.fetch;
try {
    for (const code of [401, 403, 429]) {
        let calls = 0;
        globalThis.fetch = async (url, options) => {
            calls++;
            assert.equal(new URL(url).origin, 'https://www.loopnet.com');
            assert.equal(options.credentials, 'omit');
            assert.equal(options.redirect, 'error');
            return new Response('', {status: code});
        };
        assert.deepEqual(await lookup(address, new AbortController().signal), {status: 'blocked'});
        assert.equal(calls, 1, 'Blocked responses do not trigger an alternate lookup.');
    }
    globalThis.fetch = async () => { throw new Error('Unexpected call'); };
    const cancelled = new AbortController();
    cancelled.abort();
    assert.equal((await lookup(address, cancelled.signal)).status, 'cancelled');
} finally { globalThis.fetch = original; }
console.log('PASS: exact, ambiguous, stale, blocked, no-credentials and cancellation fixtures.');
