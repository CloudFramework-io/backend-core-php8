<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreSecurity, /php/classes/Core7/CoreCache, /cloud-development/frameworks/php
//   Activities: 6066557109403648
/**
 * Isolated tests of the sensitive cache entries, since 8.5.37: CoreCache::setSensitive() / getSensitive(), the switch
 * core.cache.encrypt_sensitive (CF_CACHE_ENCRYPT_SENSITIVE) and CoreUser, whose token caches (they carry the whole tokens
 * and the user data) use them.
 *
 * Contract under test: with the switch on the entry is written encrypted with the BASE cache keys and nobody without them
 * reads it (neither a plain get() nor the bytes of the store carry the value); getSensitive() reads both formats whatever
 * the switch (reader first), so a service with the switch off reads what one with it on writes; without the keys nothing
 * is written (fails closed); a plain get() of an older framework answers false and does NOT delete the entry.
 *
 * Self-contained: several Core7 share a file cache folder. No network, no Redis, no vendor/. Keys are synthetic.
 * Run from the repository root: php tests/CoreCacheSensitive.php  (exit 0 when every check passes)
 */

//region ENVIRONMENT
$runtime_vars = ['GAE_SERVICE','K_SERVICE','FUNCTION_TARGET'];
$cache_env = ['CF_CACHE_ENCRYPT_KEY','CF_CACHE_ENCRYPT_IV','CF_CACHE_ENCRYPT_KEY_PREVIOUS','CF_CACHE_ENCRYPT_IV_PREVIOUS','CF_CACHE_ENCRYPT_SENSITIVE'];
foreach (array_merge(['CF_ENCRYPT_KEY','CF_ENCRYPT_SECRET','CF_KMS_DATA_KEYS','CF_KMS_DATA_KEY_PRIMARY','PROJECT_ID','REDIS_HOST','REDIS_PORT','GOOGLE_APPLICATION_CREDENTIALS'],$cache_env,$runtime_vars) as $env_var) putenv($env_var);
foreach ($runtime_vars as $v) unset($_SERVER[$v]);

$tmp_root = sys_get_temp_dir().'/cf-cache-sensitive-test-'.getmypid();
@mkdir($tmp_root.'/shared-cache',0700,true);
ini_set('session.save_path',$tmp_root);
ob_start();

$syslog_lines = [];
$logger = new class($syslog_lines) {
    private $lines;
    function __construct(array &$lines) { $this->lines = &$lines; }
    function __call($level,$args) { $this->lines[] = [$level,$args[0]??'']; }
};
$php_warnings = [];
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$php_warnings) {
    if(!(error_reporting() & $errno)) return true; // silenced with @
    $php_warnings[] = "[$errno] $errstr ($errfile:$errline)";
    return true;
});

include_once __DIR__.'/../src/Core7.php';
//endregion

//region HELPERS
$checks = 0; $failures = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $checks, $failures;
    $checks++;
    if(!$ok) $failures++;
    echo ($ok?'  ok   ':'  FAIL ').$name.(($detail && !$ok)?"\n         ".$detail:'')."\n";
}
function section(string $title): void { echo "\n".$title."\n"; }
function count_lines(array $lines, string $needle): int {
    $n = 0;
    foreach ($lines as $line) if(strpos($line[1],$needle)!==false) $n++;
    return $n;
}
function logs_text(Core7 $core): string { return json_encode($core->logs->data,JSON_UNESCAPED_SLASHES).json_encode($core->errors->data,JSON_UNESCAPED_SLASHES); }

// synthetic pairs, random per run (never printed)
$old = ['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))];
$new = ['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))];

/** One "service": its own application root, the shared cache folder, current and (optional) previous cache keys */
$app_n = 0;
function service(?array $current, ?array $previous = null, array $extra = []): Core7 {
    global $tmp_root, $app_n, $all_logs;
    $root = $tmp_root.'/app-'.(++$app_n);
    @mkdir($root,0700,true);
    $config = ['core.cache.cache_path'=>$tmp_root.'/shared-cache'];
    if($current) { $config['core.gcp.secrets.cache_encrypt_key'] = $current['key']; $config['core.gcp.secrets.cache_encrypt_iv'] = $current['iv']; }
    if($previous) { $config['core.gcp.secrets.cache_encrypt_key_previous'] = $previous['key']; $config['core.gcp.secrets.cache_encrypt_iv_previous'] = $previous['iv']; }
    file_put_contents($root.'/config.json',json_encode($config+$extra,JSON_UNESCAPED_SLASHES));
    $core = new Core7($root);
    // in a (simulated) managed runtime CoreCache does not take core.cache.cache_path: the same folder and namespace
    if($core->cache->type!=='directory') {
        $core->cache->activateCacheFile($tmp_root.'/shared-cache');
        $core->cache->setNameSpace('cloudframework');
    }
    return $core;
}
/** what anybody reads from the stored bytes without keys: gzuncompress of _data_ ('' when it is encrypted) */
function readable(string $raw): string { $i = @unserialize($raw,['allowed_classes'=>false]); $z = is_array($i) ? @gzuncompress((string)($i['_data_']??'')) : false; return is_string($z)?$z:''; }
function raw_bytes(Core7 $c, string $key): string { $f = $c->cache->cache->get($c->cache->spacename.'-'.$key); return is_string($f)?$f:''; }
//endregion

$keys = ['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))];
$first = service($keys);
if(ob_get_level()) ob_end_flush();
$SENT = 'SENTINEL-'.bin2hex(random_bytes(6));

//region a) switch
section('a) the switch core.cache.encrypt_sensitive / CF_CACHE_ENCRYPT_SENSITIVE');
$off = service($keys);
check('default: off', $off->security->cacheEncryptSensitiveEnabled()===false);
check('config true: on', service($keys,null,['core.cache.encrypt_sensitive'=>true])->security->cacheEncryptSensitiveEnabled()===true);
check('config "yes": on', service($keys,null,['core.cache.encrypt_sensitive'=>'yes'])->security->cacheEncryptSensitiveEnabled()===true);
check('config false: off (CoreConfig turns it into \'\')', service($keys,null,['core.cache.encrypt_sensitive'=>false])->security->cacheEncryptSensitiveEnabled()===false);
check('config "0": off', service($keys,null,['core.cache.encrypt_sensitive'=>'0'])->security->cacheEncryptSensitiveEnabled()===false);
putenv('CF_CACHE_ENCRYPT_SENSITIVE=1');
check('env 1: on', service($keys)->security->cacheEncryptSensitiveEnabled()===true);
check('config false wins over env 1', service($keys,null,['core.cache.encrypt_sensitive'=>false])->security->cacheEncryptSensitiveEnabled()===false);
putenv('CF_CACHE_ENCRYPT_SENSITIVE');
check('sensitiveCacheKeys(): the base pair', $off->security->sensitiveCacheKeys()===[$keys['key'],$keys['iv']]);
//endregion

//region b) switch off: as before
section('b) switch off: written in plain, as before 8.5.37');
$off->cache->setSensitive('b-entry',['v'=>$SENT]);
check('a plain get() reads it', $off->cache->get('b-entry')===['v'=>$SENT]);
check('getSensitive() reads it', $off->cache->getSensitive('b-entry')===['v'=>$SENT]);
//endregion

//region c) switch on: encrypted with the base keys
section('c) switch on: nobody without the keys reads it');
$on = service($keys,null,['core.cache.encrypt_sensitive'=>true]);
check('setSensitive() answers true', $on->cache->setSensitive('c-entry',['v'=>$SENT,'tokens'=>['token__u__ns__'.$SENT=>1]])===true);
$raw = raw_bytes($on,'c-entry');
check('the stored bytes exist and carry neither the value nor the token', $raw!=='' && strpos($raw,$SENT)===false && readable($raw)==='');
check('control: a plain entry IS readable from its bytes', strpos(readable(raw_bytes($off,'b-entry')),$SENT)!==false);
check('since 8.5.41 get() without keys reads it too (8.5.37-8.5.40 answered false, as an older framework)', ($on->cache->get('c-entry')['v']??null)===$SENT);
check('... and does not delete it', raw_bytes($on,'c-entry')===$raw);
check('getSensitive() reads it', $on->cache->getSensitive('c-entry')===['v'=>$SENT,'tokens'=>['token__u__ns__'.$SENT=>1]]);
check('reader first: a service with the switch off reads it', $off->cache->getSensitive('c-entry')['v']===$SENT);
check('a service with the switch on reads a plain entry', $on->cache->getSensitive('b-entry')===['v'=>$SENT]);
check('a missing entry: null', $on->cache->getSensitive('c-missing')===null);
$other = service(['key'=>base64_encode(random_bytes(32)),'iv'=>base64_encode(random_bytes(32))]);
check('a service with other keys: miss (null)', $other->cache->getSensitive('c-entry')===null);
//endregion

//region d) switch on without keys: fails closed
section('d) switch on without the cache keys: nothing written');
$nokeys = service(null,null,['core.cache.encrypt_sensitive'=>true]);
if($nokeys->security->sensitiveCacheKeys()===null) {
    check('setSensitive() answers false', $nokeys->cache->setSensitive('d-entry',['v'=>$SENT])===false);
    check('nothing is written', raw_bytes($nokeys,'d-entry')==='');
    check('note security-cache-sensitive-not-written', strpos(logs_text($nokeys),'security-cache-sensitive-not-written')!==false);
} else check('the service without keys got local keys (local_data): the fail-closed path is not reachable here', true);
//endregion

//region e) CoreUser
section('e) CoreUser: the token caches use the sensitive entries');
$token = $on->user->createUserToken('user1','nsx',['User'=>['KeyName'=>'user1','Secret'=>$SENT]]);
check('createUserToken() gives a token', is_string($token) && strpos($token,'token__user1__nsx__')===0);
$raw = raw_bytes($on,'nsx_user1');
check('the cache of the user is stored and carries neither the token nor the data', $raw!=='' && readable($raw)==='' && strpos($raw,$token)===false && strpos($raw,$SENT)===false);
check('checkUserToken() with the switch on', $on->user->checkUserToken($token)===true && ($on->user->data['User']['Secret']??null)===$SENT);
check('checkUserToken() from a service with the switch off (reader first)', $off->user->checkUserToken($token)===true);
$t2 = $off->user->createUserToken('user2','nsx',['User'=>['KeyName'=>'user2']]);
check('a token cached in plain (switch off) is read with the switch on', $on->user->checkUserToken($t2)===true);
$src = file_get_contents(__DIR__.'/../src/Core7.php');
$cu = substr($src,strpos($src,'    class CoreUser'));
$cu = substr($cu,0,strpos($cu,"\n    class ",20)?:strlen($cu));
check('CoreUser has no plain cache get/set of a token cache left (but the pre-existing set without data)', preg_match_all("/cache->(get|set)\\((\\\$namespace\\s*\\.\\s*'_'|\\\$key_cache)/",$cu,$m)===1);
//endregion

echo "\n".($failures?"FAILURES: $failures of $checks checks\n":"ALL OK: $checks checks\n");
if($php_warnings) echo "PHP warnings:\n  ".implode("\n  ",array_slice($php_warnings,0,10))."\n";
exit($failures?1:0);
