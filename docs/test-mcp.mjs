// Run only against the local laboratory. Credentials are environment variables.
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
const base=process.env.MCP_TEST_URL || 'http://localhost/intern-local/versions/v7.14.0/public';
assert.equal(new URL(base).hostname,'localhost');
const password=process.env.MCP_TEST_PASSWORD;
assert.ok(password,'Set MCP_TEST_PASSWORD for test.medic');
const cookies=new Map();
async function req(path,options={}) {
    const r=await fetch(base+path,{...options,redirect:'manual',headers:{Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; '),...options.headers}});
    for (const raw of r.headers.getSetCookie()) { const [pair]=raw.split(';'); const split=pair.indexOf('='); cookies.set(pair.slice(0,split),pair.slice(split+1)); }
    return r;
}
const form=data=>({method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)});
const json=data=>({method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)});
assert.equal((await req('/mcp.php')).status,401);
assert.equal((await req('/.well-known/oauth-authorization-server')).status,200);
const client=await (await req('/mcp-oauth.php?action=register',json({client_name:'Local test MCP',redirect_uris:['http://localhost/callback']}))).json();
assert.ok(client.client_id);
async function grant(scope) {
    const verifier=randomBytes(32).toString('base64url');
    const q={response_type:'code',client_id:client.client_id,redirect_uri:client.redirect_uris[0],code_challenge:createHash('sha256').update(verifier).digest('base64url'),code_challenge_method:'S256',scope,state:'test',resource:base+'/mcp.php'};
    let html=await (await req('/mcp-oauth.php?action=authorize&'+new URLSearchParams(q))).text();
    const fields=()=>({flow:html.match(/name="flow" value="([^"]+)"/)[1],csrf_token:html.match(/name="csrf_token" value="([^"]+)"/)[1]});
    if (html.includes('name="username"')) html=await (await req('/mcp-oauth.php?action=authorize',form({...fields(),username:'test.medic',password,login:'1'}))).text();
    const allowed=await req('/mcp-oauth.php?action=authorize',form({...fields(),decision:'allow'}));
    assert.equal(allowed.status,302,await allowed.text());
    const code=new URL(allowed.headers.get('location')).searchParams.get('code');
    const exchange={grant_type:'authorization_code',code,code_verifier:verifier,client_id:client.client_id,redirect_uri:client.redirect_uris[0],resource:base+'/mcp.php'};
    assert.equal((await req('/mcp-oauth.php?action=token',form({...exchange,code_verifier:'bad'}))).status,400);
    const result=await (await req('/mcp-oauth.php?action=token',form(exchange))).json();
    assert.ok(result.access_token,JSON.stringify(result));
    assert.equal((await req('/mcp-oauth.php?action=token',form(exchange))).status,400,'Code replay rejected');
    return result;
}
async function rpc(token,method,params={}) {
    const r=await req('/mcp.php',{...json({jsonrpc:'2.0',id:1,method,params}),headers:{'Content-Type':'application/json',Authorization:'Bearer '+token}});
    assert.equal(r.status,200,await r.clone().text());
    return r.json();
}
const read=await grant('read');
assert.equal((await rpc(read.access_token,'initialize')).result.protocolVersion,'2025-03-26');
assert.ok(!(await rpc(read.access_token,'tools/list')).result.tools.some(t=>t.name==='add_booking'));
assert.ok((await rpc(read.access_token,'tools/call',{name:'add_booking',arguments:{}})).error);
const write=await grant('write');
const list=(await rpc(write.access_token,'tools/list')).result.tools;
assert.ok(list.some(t=>t.name==='add_booking'));
const context=JSON.parse((await rpc(write.access_token,'tools/call',{name:'context'})).result.content[0].text);
assert.ok(context.ok);
const date='2026-12-15'; const patient='TEST MCP '+randomBytes(6).toString('hex');
let operationId;
try {
    const created=await rpc(write.access_token,'tools/call',{name:'add_booking',arguments:{date,patientName:patient,doctorId:context.user.person_id,operationType:context.operation_types[0].name,diagnostic:'Test local'}});
    assert.equal(created.result.isError,false,JSON.stringify(created));
    const result=await rpc(write.access_token,'tools/call',{name:'schedule',arguments:{date_from:date,date_to:date}});
    const rows=JSON.parse(result.result.content[0].text).operations;
    operationId=rows.find(o=>o.patient_name===patient)?.id;
    assert.ok(operationId);
} finally {
    if (operationId) assert.equal((await rpc(write.access_token,'tools/call',{name:'delete_operation',arguments:{interventionId:Number(operationId)}})).result.isError,false);
}
const refreshed=await (await req('/mcp-oauth.php?action=token',form({grant_type:'refresh_token',client_id:client.client_id,refresh_token:write.refresh_token}))).json();
assert.ok(refreshed.access_token,JSON.stringify(refreshed));
assert.equal((await req('/mcp-oauth.php?action=token',form({grant_type:'refresh_token',client_id:client.client_id,refresh_token:write.refresh_token}))).status,400);
assert.equal((await req('/mcp.php',{...json({jsonrpc:'2.0',id:1,method:'ping'}),headers:{Authorization:'Bearer '+write.access_token,'Content-Type':'application/json'}})).status,401);
console.log('PASS: discovery, consent, PKCE, replay rejection, read-only isolation, create/read/delete booking, refresh rotation and old token revocation');
