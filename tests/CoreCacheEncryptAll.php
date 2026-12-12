<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreCache, /cloud-development/frameworks/php
//   Activities: 6066557109403648
/**
 * Isolated tests of core.cache.encrypt_all (CF_CACHE_ENCRYPT_ALL), since 8.5.41: with the switch on, CoreCache::set()
 * without keys encrypts with the base cache keys and writes nothing without them; get() without keys reads those entries
 * whatever the switch (also the ones of setSensitive()), never deletes them, and leaves the plain entries and the keys of
 * the callers exactly as before.
 * Self-contained: several Core7 share a file cache folder. No network. Run: php tests/CoreCacheEncryptAll.php
 */
foreach (['CF_CACHE_ENCRYPT_ALL','CF_CACHE_ENCRYPT_SENSITIVE','CF_CACHE_ENCRYPT_KEY','CF_CACHE_ENCRYPT_IV','CF_CACHE_ENCRYPT_KEY_PREVIOUS','CF_CACHE_ENCRYPT_IV_PREVIOUS','CF_ENCRYPT_KEY','CF_ENCRYPT_SECRET','PROJECT_ID','GAE_SERVICE','K_SERVICE','FUNCTION_TARGET','REDIS_HOST','REDIS_PORT'] as $v) putenv($v);
$tmp = sys_get_temp_dir().'/cf-cache-encrypt-all-'.getmypid();
@mkdir($tmp.'/cache',0700,true);
ini_set('session.save_path',$tmp);
ob_start();
set_error_handler(function () { return true; });
include_once __DIR__.'/../src/Core7.php';
$checks = 0; $failures = 0;
function check(string $n, bool $ok): void { global $checks,$failures; $checks++; if(!$ok) $failures++; echo ($ok?'  ok   ':'  FAIL ').$n."\n"; }
function section(string $t): void { echo "\n$t\n"; }
$app = 0;
function core(?array $keys, array $cfg = []): Core7 {
    global $tmp,$app;
    $root = $tmp.'/app-'.(++$app); @mkdir($root,0700,true);
    $c = ['core.cache.cache_path'=>$tmp.'/cache'];
    if($keys) { $c['core.gcp.secrets.cache_encrypt_key'] = $keys[0]; $c['core.gcp.secrets.cache_encrypt_iv'] = $keys[1]; }
    file_put_contents($root.'/config.json',json_encode($cfg+$c));
    $core = new Core7($root);
    if($core->cache->type!=='directory') { $core->cache->activateCacheFile($tmp.'/cache'); $core->cache->setNameSpace('cloudframework'); }
    return $core;
}
function raw(Core7 $c, string $k): string { $f = $c->cache->cache->get($c->cache->spacename.'-'.$k); return is_string($f)?$f:''; }
function readable(string $raw): string { $i = @unserialize($raw,['allowed_classes'=>false]); $z = is_array($i) ? @gzuncompress((string)($i['_data_']??'')) : false; return is_string($z)?$z:''; }
$K = [base64_encode(random_bytes(32)),base64_encode(random_bytes(32))];
$first = core($K);
if(ob_get_level()) ob_end_flush();
$SENT = 'SENTINEL-'.bin2hex(random_bytes(6));

section('a) switch');
$off = core($K);
$on = core($K,['core.cache.encrypt_all'=>true]);
check('default off', $off->cache->encryptAllEnabled()===false);
check('config true: on', $on->cache->encryptAllEnabled()===true);
check('config false: off', core($K,['core.cache.encrypt_all'=>false])->cache->encryptAllEnabled()===false);
putenv('CF_CACHE_ENCRYPT_ALL=yes'); check('env yes: on', core($K)->cache->encryptAllEnabled()===true); putenv('CF_CACHE_ENCRYPT_ALL');

section('b) switch off: as before');
$off->cache->set('b1',['v'=>$SENT]);
check('written in plain (control)', strpos(readable(raw($off,'b1')),$SENT)!==false);
check('read', $off->cache->get('b1')===['v'=>$SENT]);

section('c) switch on: every entry without keys is encrypted');
check('set() answers true', $on->cache->set('c1',['v'=>$SENT,'token'=>'cloudframework__x__'.$SENT])===true);
$r = raw($on,'c1');
check('the bytes exist and nothing can be read from them', $r!=='' && readable($r)==='' && strpos($r,$SENT)===false);
check('get() without keys reads it (switch on)', $on->cache->get('c1')['v']===$SENT);
check('reader first: get() without keys reads it with the switch off', $off->cache->get('c1')['v']===$SENT);
check('and the entry is not deleted', raw($on,'c1')===$r);
check('getSensitive() reads it too', $off->cache->getSensitive('c1')['v']===$SENT);
$on->cache->set('c1x',['v'=>1]);
check('expiration still applies', $on->cache->get('c1x',0)===null);
$on->cache->set('c2',['h'=>1],'myhash');
check('hash still applies', $off->cache->get('c2',-1,'myhash')===['h'=>1] && $off->cache->get('c2',-1,'other')===null);
check('a plain entry is read with the switch on', $on->cache->get('b1')===['v'=>$SENT]);
$off->cache->setSensitive('c3',['s'=>1]);
$onS = core($K,['core.cache.encrypt_sensitive'=>true]); $onS->cache->setSensitive('c4',['s'=>2]);
check('an entry of setSensitive() (encrypted) is read by get() without keys', $off->cache->get('c4')===['s'=>2]);

section('d) keys of the callers are untouched');
$ck = ['callerkeycallerkeycallerkey1234','calleriv-calleriv-calleriv-12345'];
$on->cache->set('d1',['c'=>1],null,$ck[0],$ck[1]);
check('an entry written with the keys of the caller is read with them', $on->cache->get('d1',-1,'',$ck[0],$ck[1])===['c'=>1]);
check('and NOT with the base keys (get() without keys)', $off->cache->get('d1')===false || $off->cache->get('d1')===null);
check('it is still there afterwards (never deleted by a read without keys)', $on->cache->get('d1',-1,'',$ck[0],$ck[1])===['c'=>1]);

section('e) other cache keys and missing keys');
$other = core([base64_encode(random_bytes(32)),base64_encode(random_bytes(32))]);
$ov = $other->cache->get('c1');
check('a service with other cache keys does not read it', $ov===false || $ov===null);
check('and does not delete it', raw($on,'c1')!=='');
$nokeys = core(null,['core.cache.encrypt_all'=>true]);
if($nokeys->security->sensitiveCacheKeys()===null) {
    check('switch on without cache keys: set() writes nothing and answers false', $nokeys->cache->set('e1',['x'=>1])===false && raw($nokeys,'e1')==='');
    // a previous value (written by a service with keys) is removed, never left in place: e.g. a revoked token
    $plainsvc = core(null); $plainsvc->cache->set('e2',['old'=>1]);
    check('control: the previous value exists', raw($nokeys,'e2')!=='');
    check('switch on without cache keys: set() removes the previous value', $nokeys->cache->set('e2',['new'=>1])===false && raw($nokeys,'e2')==='');
    $plainsvc->cache->set('e3',['old'=>1]);
    $nokeysS = core(null,['core.cache.encrypt_sensitive'=>true]);
    check('setSensitive() without cache keys removes the previous value too', $nokeysS->cache->setSensitive('e3',['new'=>1])===false && raw($nokeysS,'e3')==='');
} else check('(local cache keys generated: fail-closed path not reachable here)', true);

section('f) no gzuncompress warning left for the shutdown handler');
restore_error_handler(); error_clear_last();
$off->cache->get('c1');
$last = error_get_last();
check('error_get_last() is not the gzuncompress warning', !$last || strpos((string)$last['message'],'gzuncompress')===false);
set_error_handler(function () { return true; });

echo "\n".($failures?"FAILURES: $failures of $checks checks\n":"ALL OK: $checks checks\n");
exit($failures?1:0);
