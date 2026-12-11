// Run with Node 20+ and PHP 8.1+ on PATH, or set PHP_BINARY to the PHP executable.
// The real Billing entry point runs on loopback with a synthetic Intuit service and no Joomla.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const net = require('node:net');
const { spawn } = require('node:child_process');
const { createHash } = require('node:crypto');
const { once: on } = require('node:events');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'billing-sign-in-'));
const root = path.join(dir, 'public_html');
const privateDir = path.join(dir, 'ace-billing');
const access = path.join(privateDir, 'access-' + createHash('sha256').update('sandbox/123').digest('hex') + '.json');
const writeAccess = () => fs.writeFileSync(access, JSON.stringify({employees:['employee@example.invalid']}));
const php = process.env.PHP_BINARY || 'php';

async function run() {
    fs.mkdirSync(privateDir);
    fs.cpSync(path.join(__dirname, '..', 'billing'), path.join(root, 'billing'), {recursive:true});
    fs.writeFileSync(path.join(privateDir, 'config.php'), `<?php
    return ['environment'=>'sandbox','id'=>'fixture','secret'=>'fixture','realm'=>'123',
        'callback'=>'https://portal.example.invalid/billing/?a=callback',
        'admin'=>'admin@example.invalid','employees'=>['admin@example.invalid']];`);
    writeAccess();
    const fixture = path.join(dir, 'fixture.php');
    fs.writeFileSync(fixture, `<?php
    if (PHP_SAPI !== 'cli-server' || extension_loaded('curl')) exit('Use an isolated PHP build without cURL.');
    foreach (['CURLOPT_RETURNTRANSFER','CURLOPT_TIMEOUT','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLINFO_RESPONSE_CODE'] as $k=>$key) define($key,$k+1);
    function curl_init($url) { return (object)['path'=>parse_url($url, PHP_URL_PATH)]; }
    function curl_setopt_array($ch,$options) {}
    function curl_setopt($ch,$key,$value) {}
    function curl_getinfo($ch,$key) { return 200; }
    function curl_exec($ch) {
        $case = $_GET['code'] ?? '';
        if ($ch->path === '/oauth2/v1/tokens/bearer') {
            if ($case === '' || $case === 'token-failure') throw new RuntimeException('private-response');
            if ($case === 'no-refresh') return json_encode(['access_token'=>'fixture-token','expires_in'=>3600]);
            return json_encode(['access_token'=>'fixture-token','refresh_token'=>'fixture-refresh','expires_in'=>3600]);
        }
        if ($ch->path !== '/v1/openid_connect/userinfo') throw new RuntimeException('Unexpected request');
        if ($case === 'profile-failure') throw new RuntimeException('private-response');
        if ($case === 'session-failure') session_write_close();
        return json_encode(match ($case) {
            'missing-email' => ['emailVerified'=>true],
            'unverified' => ['email'=>'employee@example.invalid','emailVerified'=>false],
            'unknown-verification' => ['email'=>'employee@example.invalid'],
            'other' => ['email'=>'other@example.invalid','emailVerified'=>true],
            'admin','no-refresh' => ['email'=>'admin@example.invalid','emailVerified'=>true],
            'employee' => ['email'=>'Employee@example.invalid','email_verified'=>true],
            default => ['email'=>'employee@example.invalid','emailVerified'=>'true']
        });
    }`);
    const probe = net.createServer();
    probe.listen(0, '127.0.0.1');
    await on(probe,'listening');
    const address = '127.0.0.1:' + probe.address().port;
    await new Promise(resolve => probe.close(resolve));
    const server = spawn(php, ['-n','-d','auto_prepend_file='+fixture,'-d','session.save_path='+dir,'-S',address,'-t',root], {windowsHide:true, stdio:'ignore'});
    const closed = on(server,'exit');
    let cookie = '';
    async function get(query) {
        const r = await fetch('http://'+address+'/billing/'+query, {redirect:'manual',headers:{cookie}});
        for (const c of r.headers.getSetCookie()) if (c.startsWith('AceBilling=')) cookie = c.split(';')[0];
        return {status:r.status, next:r.headers.get('location'), body:await r.text()};
    }
    async function attempt(code, opts={}) {
        cookie = '';
        const start = await get('?a='+(opts.flow || 'login')+(opts.disconnect?'&next=disconnect':''));
        assert.equal(start.status,303);
        const url = new URL(start.next);
        assert.equal(url.hostname,'appcenter.intuit.com');
        assert.equal(url.searchParams.get('scope'),opts.flow==='connect'?'openid email com.intuit.quickbooks.accounting':'openid email');
        const state = url.searchParams.get('state');
        assert.ok(state);
        if (opts.noCookie) cookie = '';
        const q = new URLSearchParams({a:'callback',state:opts.expired?'older-attempt':state,code,realmId:opts.realm||'123'});
        if (opts.error) { q.delete('code'); q.set('error',opts.error); q.set('error_description','private-response'); }
        const result = await get('?'+q);
        assert.equal(result.status,303);
        return result.next;
    }
    try {
        for (let i=0; i<80; ++i) {
            try { await get(''); break; } catch (e) { if (i===79) throw e; await new Promise(r=>setTimeout(r,30)); }
        }
        for (const example of ['employee','verified','admin']) {
            assert.equal(await attempt(example),'./');
            const page = await get('?a=calculator');
            assert.equal(page.body.includes('Billing access'),example==='admin');
            assert.match(page.body,/Billing workspace/);
            console.log('PASS verified sign-in',example);
        }
        assert.equal(await attempt('admin',{disconnect:true}),'?a=disconnect');
        console.log('PASS administrator return destination');
        for (const [reference, code, options] of [
            ['QB-01','verified',{noCookie:true}], ['QB-02','verified',{expired:true}],
            ['QB-03','',{error:'access_denied'}], ['QB-04','',{error:'temporarily_unavailable'}],
            ['QB-04',''], ['QB-05','token-failure'], ['QB-06','profile-failure'],
            ['QB-07','missing-email'], ['QB-08','unverified'], ['QB-09','other'],
            ['QB-10','unreadable-list'], ['QB-11','employee',{flow:'connect'}],
            ['QB-12','admin',{flow:'connect',realm:'456'}], ['QB-13','no-refresh',{flow:'connect'}],
            ['QB-14','session-failure'], ['QB-15','unknown-verification']
        ]) {
            if (reference==='QB-10') fs.writeFileSync(access,'{');
            const redirect = await attempt(code,options);
            writeAccess();
            assert.equal(redirect,'?a=callback-error&ref='+reference);
            const page = await get(redirect);
            assert.equal(page.status,400);
            assert.ok(page.body.includes(reference));
            assert.match(page.body,/href="\?a=login">Sign in with QuickBooks/);
            assert.doesNotMatch(page.body,/private-response|example\.invalid|fixture-token|fixture-refresh|older-attempt/);
            assert.match((await get('')).body,/Employee access/);
            console.log('PASS', reference, code || options?.error || 'missing code');
        }
        for (const suffix of ['', '&ref=private-response', '&ref[]=QB-05']) {
            const page = await get('?a=callback-error'+suffix);
            assert.equal(page.status,400);
            assert.match(page.body,/QB-00/);
            assert.doesNotMatch(page.body,/private-response/);
        }
        assert.ok(!fs.existsSync(path.join(privateDir,'connection.json')));
        console.log('PASS safe fallback, no company changes');
    } finally {
        server.kill();
        await closed;
    }
}
run().catch(e=>{ console.error(e); process.exitCode=1; })
    .finally(()=>{
        if (path.dirname(path.resolve(dir)) === path.resolve(os.tmpdir()) && path.basename(dir).startsWith('billing-sign-in-')) {
            fs.rmSync(dir,{recursive:true,force:true});
        }
    });
