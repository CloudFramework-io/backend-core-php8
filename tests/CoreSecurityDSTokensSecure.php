<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreSecurity, /cloud-development/frameworks/php
//   Activities: 6551569780965376
/**
 * Isolated tests of the protected DS tokens, since 8.5.38: with core.security.ds_tokens_secure (CF_DS_TOKENS_SECURE)
 * setDSToken() stores the entity of CloudFrameWorkAuthTokens under a hash of the token (dsTokenKey) and its JSONZIP
 * encrypted with the data keys; getDSToken(), getDSTokenInfo(), updateDSToken(), deactivateDSToken() and deleteDSToken()
 * read both formats whatever the switch; without data keys no token is created. Also CoreCache::getSensitive() no longer
 * leaves the gzuncompress warning for the shutdown handler.
 *
 * Self-contained: the DataStore of the tokens is an in-memory fake injected in CoreSecurity::$dsToken. No network.
 * Run from the repository root: php tests/CoreSecurityDSTokensSecure.php  (exit 0 when every check passes)
 */
foreach (['CF_DS_TOKENS_SECURE','CF_ENCRYPT_KEY','CF_ENCRYPT_SECRET','CF_CACHE_ENCRYPT_KEY','CF_CACHE_ENCRYPT_IV','CF_KMS_DATA_KEYS','CF_KMS_DATA_KEY_PRIMARY','PROJECT_ID','GAE_SERVICE','K_SERVICE','FUNCTION_TARGET','REDIS_HOST'] as $v) putenv($v);
$tmp = sys_get_temp_dir().'/cf-ds-tokens-secure-'.getmypid();
@mkdir($tmp,0700,true);
ini_set('session.save_path',$tmp);
ob_start();
set_error_handler(function () { return true; });
include_once __DIR__.'/../src/Core7.php';

$checks = 0; $failures = 0;
function check(string $name, bool $ok): void { global $checks,$failures; $checks++; if(!$ok) $failures++; echo ($ok?'  ok   ':'  FAIL ').$name."\n"; }
function section(string $t): void { echo "\n$t\n"; }

/** In-memory CloudFrameWorkAuthTokens: KeyName = the 'token' field, as the DataStore class does */
class FakeTokens {
    public $rows = []; public $error = false; public $errorMsg = [];
    function fetchByKeys($keys) { if(is_string($keys)) $keys = array_map('trim',explode(',',$keys)); $o=[]; foreach ($keys as $k) if(isset($this->rows[$k])) $o[] = $this->rows[$k]; return $o; }
    function createEntities($r) { $k = $r['KeyName'] ?? $r['token']; $r['KeyName'] = $k; $r['token'] = $k; $this->rows[$k] = $r; return [$r]; }
    function deleteByKeys($keys) { $o=[]; foreach ((array)$keys as $k) if(isset($this->rows[$k])) { $o[] = $this->rows[$k]; unset($this->rows[$k]); } return $o; }
}
$store = new FakeTokens();
$KEY = base64_encode(random_bytes(32)); $SEC = base64_encode(random_bytes(32));
$app = 0;
function core(array $cfg): Core7 {
    global $tmp,$app,$store;
    $root = $tmp.'/app-'.(++$app); @mkdir($root,0700,true);
    file_put_contents($root.'/config.json',json_encode($cfg+['DataStoreSpaceName'=>'acme']));
    $c = new Core7($root);
    $c->security->dsToken = $store;
    return $c;
}
$base = ['core.security.encrypt_key'=>$KEY,'core.security.encrypt_secret'=>$SEC];
$first = core($base);
if(ob_get_level()) ob_end_flush();
$SENT = 'SENTINEL-'.bin2hex(random_bytes(6));
$payload = ['KeyName'=>'user@acme.com','JSON'=>['UserVariables'=>['token'=>'eyJ'.$SENT]]];
$raw = function (string $k) use ($store) { return $store->rows[$k] ?? null; };
$readable = function ($row) { $z = @gzuncompress((string)base64_decode((string)($row['JSONZIP']??''),true)); return is_string($z) ? $z : ''; };

section('a) switch and key');
$off = core($base);
check('default: off', $off->security->dsTokensSecureEnabled()===false);
check('config true: on', core($base+['core.security.ds_tokens_secure'=>true])->security->dsTokensSecureEnabled()===true);
check('config false: off', core($base+['core.security.ds_tokens_secure'=>false])->security->dsTokensSecureEnabled()===false);
putenv('CF_DS_TOKENS_SECURE=on'); check('env on: on', core($base)->security->dsTokensSecureEnabled()===true); putenv('CF_DS_TOKENS_SECURE');
$t = 'acme__signin_in_userpassword_x__'.str_repeat('a',40);
check('dsTokenKey keeps {space}__{prefix}__ and hashes the token', $off->security->dsTokenKey($t)==='acme__signin_in_userpassword_x__h'.hash('sha256',$t));
check('dsTokenKey is not the token nor contains its random part', strpos($off->security->dsTokenKey($t),str_repeat('a',40))===false);

section('b) switch off: as before 8.5.38');
$t_off = $off->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400);
check('setDSToken returns a token', is_string($t_off) && strpos($t_off,'acme__signin_in_userpassword_u__')===0);
check('stored under the token itself, JSONZIP readable', $raw($t_off)!==null && strpos($readable($raw($t_off)),$SENT)!==false);
check('getDSToken reads it', ($off->security->getDSToken($t_off,'acme',86400,'fp')['KeyName']??null)==='user@acme.com');

section('c) switch on: neither the token nor the content can be read from the entity');
$on = core($base+['core.security.ds_tokens_secure'=>true]);
$t_on = $on->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400);
$row = $raw($on->security->dsTokenKey((string)$t_on));
check('setDSToken returns a token of the same format', is_string($t_on) && strpos($t_on,'acme__signin_in_userpassword_u__')===0);
check('no entity stored under the token', $raw((string)$t_on)===null);
check('the entity is stored under dsTokenKey(token)', is_array($row));
check('nothing in the entity carries the token or the content', $row && strpos(json_encode($row),$t_on)===false && strpos(json_encode($row),$SENT)===false && $readable($row)==='' && strncmp($row['JSONZIP'],'e1:',3)===0);
check('getDSToken reads it (switch on)', ($on->security->getDSToken($t_on,'acme',86400,'fp')['JSON']['UserVariables']['token']??null)==='eyJ'.$SENT);
check('reader first: getDSToken reads it with the switch off', ($off->security->getDSToken($t_on,'acme',86400,'fp')['KeyName']??null)==='user@acme.com');
check('and a plain token with the switch on', ($on->security->getDSToken($t_off,'acme',86400,'fp')['KeyName']??null)==='user@acme.com');
check('getDSTokenInfo finds it', ($on->security->getDSTokenInfo($t_on)['KeyName']??null)===$on->security->dsTokenKey($t_on));
$other = core(['core.security.encrypt_key'=>base64_encode(random_bytes(32)),'core.security.encrypt_secret'=>base64_encode(random_bytes(32))]);
check('other data keys: null and an error', $other->security->getDSToken($t_on,'acme',86400,'fp')===null && $other->errors->lines>0);
check('a wrong fingerprint is still refused', $on->security->getDSToken($t_on,'acme',86400,'other-fp')===null);
$hk = $on->security->dsTokenKey($t_on);
check('pass-the-hash: the KeyName of the protected entity is refused as a token (switch on)', $on->security->getDSToken($hk,'acme',86400,'fp')===null);
check('pass-the-hash: also with the switch off', $off->security->getDSToken($hk,'acme',86400,'fp')===null && $off->security->getDSTokenInfo($hk)===null);
$store->rows[$t_on] = $store->rows[$hk]; $store->rows[$t_on]['KeyName'] = $t_on; $store->rows[$t_on]['token'] = $t_on;
check('a protected entity stored under a plain KeyName is not read by that KeyName', $on->security->getDSTokenInfo($t_on)['KeyName']===$hk);
unset($store->rows[$t_on]);
check('isDSTokenKey', $on->security->isDSTokenKey($hk) && !$on->security->isDSTokenKey($t_on));
// each defence alone: (1) a hash-shaped token is refused even when an old-format entity has that KeyName
$hshape = 'acme__signin_in_userpassword_u__h'.hash('sha256','x');
$store->rows[$hshape] = ['KeyName'=>$hshape,'token'=>$hshape,'status'=>1,'fingerprint'=>'fp','dateInsert'=>date('Y-m-d H:i:s'),'JSONZIP'=>base64_encode(gzcompress(json_encode($payload)))];
check('defence 1: a hash-shaped token is refused before any lookup', $off->security->getDSTokenInfo($hshape)===null);
unset($store->rows[$hshape]);
// (2) an encrypted entity is never read through a plain KeyName, even if no protected entity exists for it
$plainkey = 'acme__signin_in_userpassword_u__'.str_repeat('b',40);
$store->rows[$plainkey] = ['KeyName'=>$plainkey,'token'=>$plainkey,'status'=>1,'fingerprint'=>'fp','dateInsert'=>date('Y-m-d H:i:s'),'JSONZIP'=>$store->rows[$hk]['JSONZIP']];
check('defence 2: an encrypted entity under a plain KeyName is not read by it', $off->security->getDSTokenInfo($plainkey)===null);
unset($store->rows[$plainkey]);
check('the secret part of the token is random (40 hex) and not derived from the entity', preg_match('/__[0-9a-f]{40}$/',$t_on)===1 && ($c2 = core($base+['core.security.ds_tokens_secure'=>true])) && is_string($x1 = $c2->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400)) && is_string($x2 = $c2->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400)) && $x1!==$x2);

section('d) update, deactivate and delete in both formats');
$upd = $off->security->updateDSToken($t_on,$payload+['extra'=>1]);
check('updateDSToken of a protected token (switch off) keeps it encrypted', ($upd['extra']??null)===1 && strncmp($raw($on->security->dsTokenKey($t_on))['JSONZIP'],'e1:',3)===0);
$t_old = core($base)->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400);
check('an old-format token to update', is_string($t_old) && isset($store->rows[$t_old]));
$on2 = core($base+['core.security.ds_tokens_secure'=>true]);
$on2->security->updateDSToken($t_old,$payload+['upd'=>2]);
check('updateDSToken of an old token with the switch on keeps it in the old format (KeyName and JSONZIP)', isset($store->rows[$t_old]) && strncmp($store->rows[$t_old]['JSONZIP'],'e1:',3)!==0 && !isset($store->rows[$on2->security->dsTokenKey($t_old)]));
check('... and it is still read and can be deactivated', ($on2->security->getDSToken($t_old,'acme',86400,'fp')['upd']??null)===2 && $on2->security->deactivateDSToken($t_old)===true && $store->rows[$t_old]['status']===0);
unset($store->rows[$t_old]);
check('deactivateDSToken of a protected token', $on->security->deactivateDSToken($t_on)===true && $raw($on->security->dsTokenKey($t_on))['status']===0);
$fresh = core($base+['core.security.ds_tokens_secure'=>true]);
check('a deactivated token is refused', $fresh->security->getDSToken($t_on,'acme',86400,'fp')===null);
$fresh->security->deleteDSToken($t_on);
check('deleteDSToken removes the protected entity', $raw($on->security->dsTokenKey($t_on))===null);
$on->security->deleteDSToken($t_off);
check('deleteDSToken removes a plain entity', $raw($t_off)===null);

section('e) switch on without data keys: no token');
$nokeys = core(['core.security.ds_tokens_secure'=>true]);
$n = count($store->rows);
check('setDSToken returns null and writes nothing', $nokeys->security->setDSToken($payload,'signin_in_userpassword_u','fp',86400)===null && count($store->rows)===$n);

section('f) getSensitive leaves no gzuncompress warning');
$cf = core(['core.gcp.secrets.cache_encrypt_key'=>base64_encode(random_bytes(32)),'core.gcp.secrets.cache_encrypt_iv'=>base64_encode(random_bytes(32)),'core.cache.encrypt_sensitive'=>true,'core.cache.cache_path'=>$tmp.'/cache']);
@mkdir($tmp.'/cache',0700,true);
if($cf->cache->type!=='directory') { $cf->cache->activateCacheFile($tmp.'/cache'); }
$cf->cache->setSensitive('s1',['v'=>1]);
restore_error_handler(); // with a handler that returns true PHP does not fill error_get_last()
error_clear_last();
$v = $cf->cache->getSensitive('s1');
$last = error_get_last();
set_error_handler(function () { return true; });
check('value read', $v===['v'=>1]);
check('error_get_last() is not the gzuncompress warning', !$last || strpos((string)$last['message'],'gzuncompress')===false);

echo "\n".($failures?"FAILURES: $failures of $checks checks\n":"ALL OK: $checks checks\n");
exit($failures?1:0);
