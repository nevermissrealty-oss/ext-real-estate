// Loopback fixture only. Passwords are generated in memory for every run.
import assert from 'node:assert/strict';
import {createHash, randomBytes} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';

const port = Number(process.env.ELI_FIXTURE_PORT ?? 8430);
const capture = process.env.ELI_ACCESS_TEST_CAPTURE;
const php = process.env.ELI_ACCESS_TEST_PHP;
assert.ok(capture && php && process.env.ELI_FIXTURE_PASSWORD && process.env.ELI_APPROVER_PASSWORD);
const base = 'http://127.0.0.1:' + port + '/api/v1/';
const basic = (name, password) => ({'Espo-Authorization': Buffer.from(name + ':' + password).toString('base64')});
const admin = basic('admin', process.env.ELI_FIXTURE_PASSWORD);
const regular = basic('eli.fixture', process.env.ELI_APPROVER_PASSWORD);
const pwd = () => 'Synthetic9!' + randomBytes(20).toString('hex');
const suffix = randomBytes(4).toString('hex');
const account = label => ({
    fullName: 'FAKE Access ' + label, email: label + '-' + suffix + '@example.invalid',
    username: 'fake-' + label + '-' + suffix, company: 'FAKE Industrial Test', note: 'Synthetic workflow test', password: pwd(),
});
async function request(path, body, headers = {}, status = 200) {
    const response = await fetch(base + path, {
        method: body ? 'POST' : 'GET',
        headers: {...headers, 'Content-Type':'application/json'},
        body: body && JSON.stringify(body),
    });
    assert.equal(response.status, status, path + ' ' + (response.headers.get('X-Status-Reason') ?? ''));
    return status === 200 ? response.json() : null;
}
const requestPath = 'EliAccountRequest';
const reviewPath = 'EliAccountReview';
const mailbox = () => readFileSync(capture, 'utf8').trim().split('\n').filter(Boolean).map(s => JSON.parse(s));
const tokenFor = email => new URL(mailbox().findLast(m => m.recipient === email).link).hash.split('/')[1];

async function work() {
    const {challenge} = await request(requestPath + '/challenge', {});
    let answer = 0;
    while (!createHash('sha256').update(challenge + ':' + answer).digest('hex').startsWith('0000')) answer++;
    return {challenge,answer:String(answer)};
}
async function submit(person) {
    const puzzle = await work();
    assert.deepEqual(await request(requestPath, {...person,...puzzle}), {accepted:true});
    return puzzle;
}
const review = async person => (await request(reviewPath, undefined, admin)).requests.find(row => row.emailAddress === person.email);
const login = (person, status) => request('App/user', undefined, basic(person.username,person.password), status);
function forceExpiry(email) {
    execFileSync(php, ['-r', `
        $pdo = new PDO("mysql:host=127.0.0.1;port=33579;dbname=eli_fixture_accountaccess","root","");
        $pdo->prepare("UPDATE eli_access_request SET expires_at=1 WHERE email_address=?")->execute([$argv[1]]);
    `, email], {stdio:'ignore'});
}

assert.equal((await request(requestPath)).available, true);
await request(reviewPath, undefined, {}, 401);
await request(reviewPath, undefined, regular, 403);
await request('EliAccessRequest', undefined, regular, 404);
await request('EliAccessAttempt', undefined, regular, 404);
const initial = (await request(reviewPath, undefined, admin));
assert.ok(initial.roles[0] && initial.teams[0]);

const approved = account('approved');
const puzzle = await submit(approved);
await request(requestPath,{...approved,...puzzle}, {}, 400);
assert.ok(tokenFor(approved.email));
assert.equal((await review(approved)).status, 'Verification pending');
await login(approved, 401);
const verify = (person, status=200) => request(requestPath+'/verify',{token:tokenFor(person.email)}, {}, status);
await verify(approved);
await verify(approved,400);
let row = await review(approved);
assert.equal(row.status, 'Approval pending');
assert.ok(!Object.hasOwn(row,'pendingPasswordHash') && !Object.hasOwn(row,'verificationDigest'));
const decision = {id:row.id, proof:row.proof, decision:'approve', roleId:initial.roles[0].id, teamId:initial.teams[0].id};
await request(reviewPath,decision,regular,403);
await request(reviewPath,decision,{},401);
await login(approved,401);
for (const path of ['Contact','RealEstateProperty','User','EliWorkspace/summary','EliAccessRequest','Notification']) {
    await request(path,undefined,basic(approved.username,approved.password),401);
}
await request(reviewPath,decision,admin);
await request(reviewPath,decision,admin,409);
const done = await review(approved);
assert.equal(done.status,'Approved');
assert.ok(done.reviewedById && done.reviewedAt);
const loginData = await login(approved,200);
assert.equal(loginData.user.id,done.approvedUserId);
assert.equal(loginData.user.type,'regular');
const user = await request('User/'+done.approvedUserId,undefined,admin);
assert.deepEqual(user.rolesIds,[decision.roleId]);
assert.deepEqual(user.teamsIds,[decision.teamId]);
const notice = await request('Notification?maxSize=20',undefined,admin);
assert.ok(notice.list.some(item => item.message?.includes('verified access request')));

const rejected = account('rejected');
await submit(rejected);
await verify(rejected);
row = await review(rejected);
await request(reviewPath,{id:row.id,proof:row.proof,decision:'reject'},admin);
assert.equal((await review(rejected)).status,'Rejected');
await login(rejected,401);

const duplicate = {...account('duplicate'),email:approved.email};
const captured = mailbox().length;
await submit(duplicate);
assert.equal(mailbox().length,captured);
assert.equal((await review(approved)).approvedUserId,done.approvedUserId);

const expired = account('expired');
await submit(expired);
forceExpiry(expired.email);
await verify(expired,400);
assert.equal((await review(expired)).status,'Expired');
const reviewExpired = account('review-expired');
await submit(reviewExpired);
await verify(reviewExpired);
row = await review(reviewExpired);
forceExpiry(reviewExpired.email);
await request(reviewPath,{id:row.id,proof:row.proof,decision:'reject'},admin,409);
assert.equal((await review(reviewExpired)).status,'Expired');
await request(requestPath, {...account('limited'), ...await work()}, {}, 403);
assert.ok((await request('EliWorkspace/queue',undefined,admin)).every(row => row.status !== 'Sent'));
console.log('PASS: verify before approval, pending isolation, native role/team login, reject, duplicates, replay, expiry, administrator notification, submission quota and no Sent drafts.');
