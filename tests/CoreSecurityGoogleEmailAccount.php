<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   Solution: backend-core-php8
//   DevUnit: /php/classes/Core7/CoreSecurity, /cloud-development/frameworks/php
//   Activities: 6343560823832576
/**
 * Isolated tests of CoreSecurity::getGoogleEmailAccount() outside development (App Engine, Compute Engine...).
 *
 * Contract under test: the email of the service account of the instance is read from the LEAF path
 * 'instance/service-accounts/default/email' of the metadata server, never from the directory 'instance/service-accounts'
 * (without trailing slash the metadata server answers 301, and google/auth >= 1.56.1 disables redirects in the handler
 * used by Metadata: "Unexpected redirect response (HTTP 301); automatic redirects are disabled."). The value is returned
 * trimmed; an empty answer or any \Throwable of the read returns false with an error that names getGoogleEmailAccount().
 *
 * Also readMyERPSecretsVars(), which reaches getGoogleEmailAccount() for a platform that is not the configured one
 * (failure path only).
 *
 * Self-contained: Google\Cloud\Core\Compute\Metadata is replaced by a stub under its real namespace (no vendor/
 * autoload, no network, no credentials) that records every path it is asked for. The non-development branch is forced
 * by setting $_SERVER['GAE_SERVICE'] only around each call, after new Core7(), and removed afterwards; this file runs
 * in its own process, so nothing leaks to other suites. The service account email is synthetic.
 *
 * Run from the repository root:
 *   php tests/CoreSecurityGoogleEmailAccount.php
 * Exit code 0 when every check passes, 1 otherwise.
 */

//region STUB of the metadata client (defined BEFORE Core7.php is used)
namespace Google\Cloud\Core\Compute {
    class Metadata {
        public static array $paths = [];            // every path asked in the run
        /** @var callable(string):string */
        public static $answer = null;               // behaviour of get(): returns a string or throws
        public function get($path) {
            self::$paths[] = $path;
            return call_user_func(self::$answer,$path);
        }
    }
}
//endregion

namespace {

//region ENVIRONMENT
$runtime_vars = ['GAE_SERVICE','K_SERVICE','FUNCTION_TARGET'];
foreach (array_merge(['PROJECT_ID','REDIS_HOST','REDIS_PORT','GOOGLE_APPLICATION_CREDENTIALS'],$runtime_vars) as $env_var) { putenv($env_var); unset($_SERVER[$env_var]); }
$_GET['_no_register_stream_wrapper'] = 1; // a project id is set in config, but we do not want Core7 to build a real StorageClient

$tmp_root = sys_get_temp_dir().'/cf-google-email-account-test-'.getmypid();
@mkdir($tmp_root,0700,true);
ini_set('session.save_path',$tmp_root);
ob_start(); // Core7 starts a PHP session in terminal mode: no output may be sent before it

$php_warnings = [];
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$php_warnings) {
    if(!(error_reporting() & $errno)) return true; // silenced with @
    $php_warnings[] = "[$errno] $errstr ($errfile:$errline)";
    return true;
});

include_once __DIR__.'/../src/Core7.php';
//endregion

//region HELPERS
use Google\Cloud\Core\Compute\Metadata;

$checks = 0; $failures = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $checks, $failures;
    $checks++;
    if(!$ok) $failures++;
    echo ($ok?'  ok   ':'  FAIL ').$name.(($detail && !$ok)?"\n         ".$detail:'')."\n";
}
function section(string $title): void { echo "\n".$title."\n"; }

const LEAF_PATH = 'instance/service-accounts/default/email';
const SA_EMAIL = 'synthetic-sa@synthetic-project.iam.gserviceaccount.com';

$root = $tmp_root.'/app';
@mkdir($root,0700,true);
file_put_contents($root.'/config.json',json_encode(['core.gcp.project_id'=>'synthetic-project'],JSON_UNESCAPED_SLASHES));
$core = new Core7($root);

/** Call getGoogleEmailAccount() on a fresh error state with the non-development branch forced only during the call */
function call_outside_development(Core7 $core, callable $answer) {
    Metadata::$paths = [];
    Metadata::$answer = $answer;
    $core->security->error = false;
    $core->security->errorMsg = [];
    $_SERVER['GAE_SERVICE'] = 'synthetic-service';
    try {
        return $core->security->getGoogleEmailAccount();
    } finally {
        unset($_SERVER['GAE_SERVICE']);
    }
}
function last_error(Core7 $core): string {
    $last = end($core->security->errorMsg);
    return is_string($last) ? $last : json_encode($last);
}
//endregion

//region a) the email is read from the leaf path and returned trimmed
section('a) metadata answers the email (with surrounding whitespace): returned trimmed');
$ret = call_outside_development($core,function ($path) { return "  ".SA_EMAIL."\n"; });
check('the non-development branch was exercised (metadata was asked)', count(Metadata::$paths)===1, json_encode(Metadata::$paths));
check('asked exactly '.LEAF_PATH, Metadata::$paths===[LEAF_PATH], json_encode(Metadata::$paths));
check('never asks the directory instance/service-accounts (301 path)', !in_array('instance/service-accounts',Metadata::$paths,true));
check('returns the trimmed email', $ret===SA_EMAIL, json_encode($ret));
check('no error', !$core->security->error, json_encode($core->security->errorMsg));
//endregion

//region b) empty answer → error, not an empty user
section('b) metadata answers empty / only whitespace: false + error');
foreach (['empty string'=>'', 'whitespace'=>" \n\t "] as $label=>$value) {
    $ret = call_outside_development($core,function ($path) use ($value) { return $value; });
    check("$label: returns false", $ret===false, json_encode($ret));
    check("$label: error flag set", $core->security->error===true);
    check("$label: error names getGoogleEmailAccount() and the path", strpos(last_error($core),'getGoogleEmailAccount()')===0 && strpos(last_error($core),LEAF_PATH)!==false, last_error($core));
}
//endregion

//region c) the read throws (the 1.56.1 redirect exception and an Error) → false + error
section('c) metadata read throws: false + error with the message');
$cases = [
    'Exception (redirect disabled)' => new \Exception('Unexpected redirect response (HTTP 301); automatic redirects are disabled.'),
    'Error (not an Exception)'      => new \Error('synthetic error of the HTTP stack'),
];
foreach ($cases as $label=>$throwable) {
    $ret = call_outside_development($core,function ($path) use ($throwable) { throw $throwable; });
    check("$label: returns false (no fatal)", $ret===false, json_encode($ret));
    check("$label: error flag set", $core->security->error===true);
    check("$label: error names getGoogleEmailAccount(), not getGoogleUserEmailAccount()", strpos(last_error($core),'getGoogleEmailAccount()')===0 && strpos(last_error($core),'getGoogleUserEmailAccount')===false, last_error($core));
    check("$label: error carries the original message", strpos(last_error($core),$throwable->getMessage())!==false, last_error($core));
}
//endregion

//region e) readMyERPSecretsVars() reaches getGoogleEmailAccount() (it called the non-existent getGoogleUserEmailAccount())
// Only the failure path: with an email the method goes on to readPlatformSecretVars(), which needs the network.
section('e) readMyERPSecretsVars() for a platform not in config: failed metadata read → false, no fatal');
Metadata::$paths = [];
Metadata::$answer = function ($path) { throw new \Exception('Unexpected redirect response (HTTP 301); automatic redirects are disabled.'); };
$core->security->error = false;
$core->security->errorMsg = [];
$_SERVER['GAE_SERVICE'] = 'synthetic-service';
try {
    $ret = $core->security->readMyERPSecretsVars('synthetic-other-platform');
    $fatal = '';
} catch (\Throwable $e) {
    $ret = null;
    $fatal = get_class($e).': '.$e->getMessage();
} finally {
    unset($_SERVER['GAE_SERVICE']);
}
check('no fatal (no call to an undefined method)', $fatal==='', $fatal);
check('returns false', $ret===false, json_encode($ret));
check('metadata was asked the leaf path through getGoogleEmailAccount()', Metadata::$paths===[LEAF_PATH], json_encode(Metadata::$paths));
check('the error of getGoogleEmailAccount() is in the errors of CoreSecurity', strpos(json_encode($core->security->errorMsg),'getGoogleEmailAccount() has produced an error')!==false, json_encode($core->security->errorMsg));
//endregion

//region d) no state left behind
section('d) environment restored');
check('GAE_SERVICE is not left in $_SERVER', !array_key_exists('GAE_SERVICE',$_SERVER));
check('back in development after the calls', $core->is->development()===true);
//endregion

//region SUMMARY
echo "\nPHP warnings/notices captured during the whole run: ".count($php_warnings)."\n";
foreach ($php_warnings as $w) echo "  - $w\n";
check('no PHP warnings', count($php_warnings)===0);
echo "\n{$checks} checks, {$failures} failures\n";
exec('rm -rf '.escapeshellarg($tmp_root));
exit($failures?1:0);
//endregion
}
