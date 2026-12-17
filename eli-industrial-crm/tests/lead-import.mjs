import assert from 'node:assert/strict';
assert.equal(process.env.ELI_DISPOSABLE_IMPORT_FIXTURE, '1');
const port=Number(process.env.ELI_FIXTURE_PORT), passwords={admin:process.env.ELI_FIXTURE_PASSWORD,'broker.fixture':process.env.ELI_BROKER_PASSWORD};
async function call(path,body,{user='admin',status=200}={}) {
 const r=await fetch(`http://127.0.0.1:${port}/api/v1/${path}`,{method:body?'POST':'GET',headers:{'Espo-Authorization':Buffer.from(user+':'+passwords[user]).toString('base64'),'Content-Type':'application/json'},body:body&&JSON.stringify(body)});
 assert.equal(r.status,status,`${path}: ${r.headers.get('X-Status-Reason')}`);return r.ok?r.json():null;
}
const suffix=Date.now(), input={kind:'leads',file:'fake-leads.csv',contents:`First Name,Last Name,Email\nFAKE,Lead ${suffix},lead${suffix}@example.invalid\n`};
await call('EliSpreadsheetImport/preview',input,{user:'broker.fixture',status:403});
const preview=await call('EliSpreadsheetImport/preview',input);
assert.equal(preview.rows.length,1);assert.deepEqual(preview.rows[0].errors,[]);
const result=await call('EliSpreadsheetImport/apply',{...input,token:preview.token,reviewId:preview.reviewId,expires:preview.expires,confirmed:true});
assert.equal(result.counts.created,1);assert.equal(result.counts.errors,0);
const query='Lead?maxSize=100&'+new URLSearchParams({'where[0][type]':'equals','where[0][attribute]':'lastName','where[0][value]':`Lead ${suffix}`});
assert.equal((await call(query)).list.length,1);
const duplicate=await call('EliSpreadsheetImport/preview',input);
assert.ok(duplicate.rows[0].duplicate);assert.equal(duplicate.rows[0].action,'skip');
await call('EliSpreadsheetImport/undo',{id:result.id});
assert.equal((await call(query)).list.length,0);
assert.equal((await call('Email')).list.length,0);
console.log('PASS: synthetic Lead preview, permission denial, one import, undo, and no Email rows.');
