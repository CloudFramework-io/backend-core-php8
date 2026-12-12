<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreSecurity, /php/classes/Core7/CoreCache, /cloud-development/frameworks/php
//   Activities: 4711077778817024
/**
 * Isolated tests of 8.5.36: the daily subkeys of readERPDeveloperEncryptedSubKeys() can be switched off
 * (core.security.cache_subkeys / CF_CACHE_SUBKEYS) and CoreCache::get() reads with the base cache keys an entry written
 * without the subkey (CoreSecurity::baseCacheKeysFor()), so services with and without subkeys can share a cache.
 * Self-contained: several Core7 share a file cache folder, the request to the subkeys endpoint is a double, no network.
 * Run from the repository root: php tests/CoreSecuritySubkeysSwitch.php   (exit 0 when every check passes)
 */
foreach (['CF_ENCRYPT_KEY','CF_ENCRYPT_SECRET','CF_KMS_DATA_KEYS','CF_KMS_DATA_KEY_PRIMARY','PROJECT_ID','REDIS_HOST','REDIS_PORT','GOOGLE_APPLICATION_CREDENTIALS',
          'CF_CACHE_ENCRYPT_KEY','CF_CACHE_ENCRYPT_IV','CF_CACHE_ENCRYPT_KEY_PREVIOUS','CF_CACHE_ENCRYPT_IV_PREVIOUS','CF_CACHE_SUBKEYS','GAE_SERVICE','K_SERVICE','FUNCTION_TARGET'] as $v) putenv($v);
foreach (['GAE_SERVICE','K_SERVICE','FUNCTION_TARGET'] as $v) unset($_SERVER[$v]);
$tmp_root = sys_get_temp_dir().'/cf-subkeys-switch-test-'.getmypid();
@mkdir($tmp_root.'/shared-cache',0700,true);
ini_set('session.save_path',$tmp_root);
ob_start();
$php_warnings = [];
set_error_handler(function ($no, $str, $file, $line) use (&$php_warnings) { if(!(error_reporting() & $no)) return true; $php_warnings[] = "[$no] $str ($file:$line)"; return true; });
include_once __DIR__.'/../src/Core7.php';

$checks = 0; $failures = 0;
function check(string $name, bool $ok): void { global $checks, $failures; $checks++; if(!$ok) $failures++; echo ($ok?'  ok   ':'  FAIL ').$name."\n"; }
function section(string $t): void { echo "\n$t\n"; }
function logs_text(Core7 $c): string { return json_encode($c->logs->data,JSON_UNESCAPED_SLASHES).json_encode($c->errors->data,JSON_UNESCAPED_SLASHES); }

$base = ['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))];
$other = ['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))];
$SUB = ['key'=>'synthetic-subkey-'.bin2hex(random_bytes(4)),'iv'=>'synthetic-subiv-'.bin2hex(random_bytes(4))];

/** The request to my-daily-encryption-subkeys: counts the calls and answers the synthetic subkey */
class SubkeysRequest { public $error = false; public $calls = 0; public $sub;
    function __construct($sub) { $this->sub = $sub; }
    function get_json_decode($url, $data = null, $headers = null) { $this->calls++; return ['data'=>$this->sub]; } }

$app_n = 0;
function service(array $current, array $extra = [], ?array $previous = null): Core7 {
    global $tmp_root, $app_n, $SUB;
    $root = $tmp_root.'/app-'.(++$app_n); @mkdir($root,0700,true);
    $config = ['core.cache.cache_path'=>$tmp_root.'/shared-cache','core.gcp.secrets.cache_encrypt_key'=>$current['key'],'core.gcp.secrets.cache_encrypt_iv'=>$current['iv'],
               'core.erp.platform_id'=>'acme','core.erp.user_id.acme'=>'svc@acme.test'];
    if($previous) { $config['core.gcp.secrets.cache_encrypt_key_previous'] = $previous['key']; $config['core.gcp.secrets.cache_encrypt_iv_previous'] = $previous['iv']; }
    file_put_contents($root.'/config.json',json_encode($extra+$config,JSON_UNESCAPED_SLASHES));
    $core = new Core7($root);
    if($core->cache->type!=='directory') { $core->cache->activateCacheFile($tmp_root.'/shared-cache'); $core->cache->setNameSpace('cloudframework'); }
    $core->request = new SubkeysRequest($SUB);
    return $core;
}
function put(Core7 $c, string $k, $v): bool { return $c->cache->set($k,$v,null,$c->security->cache_key,$c->security->cache_iv); }
function read(Core7 $c, string $k) { return $c->cache->get($k,-1,'',$c->security->cache_key,$c->security->cache_iv); }

$first = service($base);
if(ob_get_level()) ob_end_flush();

section('a) the switch');
foreach ([[null,true],[true,true],['1',true],['on',true],[false,false],[0,false],['0',false],['false',false],['OFF',false],['no',false]] as [$val,$exp]) {
    $c = service($base, $val===null ? [] : ['core.security.cache_subkeys'=>$val]);
    check('core.security.cache_subkeys='.var_export($val,true).' → '.($exp?'on':'off'), $c->security->cacheSubkeysEnabled()===$exp);
}
putenv('CF_CACHE_SUBKEYS=0'); $c = service($base);
check('CF_CACHE_SUBKEYS=0 switches them off', $c->security->cacheSubkeysEnabled()===false);
$c = service($base,['core.security.cache_subkeys'=>true]);
check('the config-var wins over the env var', $c->security->cacheSubkeysEnabled()===true);
putenv('CF_CACHE_SUBKEYS');

section('b) readERPDeveloperEncryptedSubKeys');
$on = service($base); $r = $on->security->readERPDeveloperEncryptedSubKeys();
check('on: requests the subkey once and appends it to the keys', $r===true && $on->request->calls===1 && $on->security->cache_key===$base['key'].'__'.$SUB['key'] && $on->security->cache_iv===$base['iv'].'__'.$SUB['iv']);
$on->security->readERPDeveloperEncryptedSubKeys();
check('on: a second call does not request it again', $on->request->calls===1);
$off = service($base,['core.security.cache_subkeys'=>false]); $r = $off->security->readERPDeveloperEncryptedSubKeys();
check('off: returns true without any request', $r===true && $off->request->calls===0 && !$off->security->error);
check('off: the keys stay the base keys', $off->security->cache_key===$base['key'] && $off->security->cache_iv===$base['iv']);
$off->security->readERPDeveloperEncryptedSubKeys();
check('off: note security-cache-subkeys-off once, without values', substr_count(logs_text($off),'security-cache-subkeys-off')===1 && strpos(logs_text($off),$base['key'])===false);

section('c) baseCacheKeysFor');
check('base + subkey → the base pair', $on->security->baseCacheKeysFor($base['key'].'__'.$SUB['key'],$base['iv'].'__'.$SUB['iv'])===[$base['key'],$base['iv']]);
check('the base pair itself → null', $on->security->baseCacheKeysFor($base['key'],$base['iv'])===null);
check('key with suffix and iv without → null', $on->security->baseCacheKeysFor($base['key'].'__x',$base['iv'])===null);
check('keys of an application → null', $on->security->baseCacheKeysFor('app-key','app-iv')===null);
check('a key that only starts like the base (no __) → null', $on->security->baseCacheKeysFor($base['key'].'x__y',$base['iv'].'__y')===null);
$missing = service($base); $missing->security->cache_keys_missing = true;
check('without cache keys → null', $missing->security->baseCacheKeysFor($base['key'].'__x',$base['iv'].'__y')===null);

section('d) a cache shared by a service with subkeys and one without');
put($off,'d-secrets',['s'=>'written without subkey']);
check('the service with subkeys reads the entry written without them', read($on,'d-secrets')===['s'=>'written without subkey']);
check('and does not delete it: the service without subkeys still reads it', read($off,'d-secrets')===['s'=>'written without subkey']);
check('note security-cache-base-key-read once', substr_count(logs_text($on),'security-cache-base-key-read')===1 && (read($on,'d-secrets')!==null) && substr_count(logs_text($on),'security-cache-base-key-read')===1);
put($on,'d-with-sub',['s'=>'written with subkey']);
check('with subkeys, its own entries as in 8.5.35', read($on,'d-with-sub')===['s'=>'written with subkey']);
check('without subkeys an entry written with them is a miss', read($off,'d-with-sub')===null);
put($off,'d-with-sub',['s'=>'rewritten without subkey']);
check('the rewrite without subkey is read by both: they converge', read($off,'d-with-sub')===['s'=>'rewritten without subkey'] && read($on,'d-with-sub')===['s'=>'rewritten without subkey']);
$stranger = service($other); $stranger->security->readERPDeveloperEncryptedSubKeys();
check('another base key never reads it, with or without subkey', read($stranger,'d-secrets')===null);
check('an application key never falls back to the base keys', $on->cache->get('d-secrets',-1,'','app-key__x','app-iv__y')===null);

section('e) rotation of the base keys while switching off');
$old_off = service($other,['core.security.cache_subkeys'=>false]); put($old_off,'e-entry',['e'=>1]);
$rot = service($base,[],$other); $rot->security->readERPDeveloperEncryptedSubKeys();
check('new base + subkey reads an entry of the previous base without subkey', read($rot,'e-entry')===['e'=>1]);

section('f) hygiene');
check('no PHP warnings', !$php_warnings);
foreach ([$on,$off,$rot] as $c) if(strpos(logs_text($c),$SUB['key'])!==false || strpos(logs_text($c),$base['iv'])!==false) check('no key in the logs', false);
check('no key in the logs', true);

exec('rm -rf '.escapeshellarg($tmp_root));
echo "\n".($failures ? "FAILED: $failures of $checks checks\n" : "OK: $checks checks\n");
exit($failures?1:0);
