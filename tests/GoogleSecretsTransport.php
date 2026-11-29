<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreSecurity, /cloud-development/frameworks/php
//   Activities: 4897043084738560
/**
 * Isolated tests of the transport used by GoogleSecrets to build SecretManagerServiceClient, since 8.5.31.
 *
 * Contract under test: GoogleSecrets must build the Secret Manager client with the REST transport by default and only
 * with gRPC when core.gcp.secrets.transport is explicitly 'grpc'. gRPC overflows the stack reading secrets in PHP 8.5
 * ("Maximum call stack size reached. Infinite recursion?"), the same reason the framework forces transport=rest for the
 * logger and datastore in dispatcher.php. Because the cache-keys secret is read on every request of a managed runtime,
 * a gRPC default makes the whole app 503 on php85 (INC-2026-002). Both instantiations are covered: the constructor and
 * the lazy one in getSecretByName().
 *
 * Self-contained: SecretManagerServiceClient and the request/response classes are replaced by stubs under their real
 * namespaces (no vendor/ autoload, no network, no credentials). The stub records the options it was built with, so the
 * test observes the exact transport passed to the real client's constructor. No secret value is ever used.
 *
 * Run from the repository root:
 *   php tests/GoogleSecretsTransport.php
 * Exit code 0 when every check passes, 1 otherwise.
 */

//region STUBS of the Google Secret Manager client (defined BEFORE GoogleSecrets.php so its `use` aliases resolve here)
namespace Google\Cloud\SecretManager\V1\Client {
    class SecretManagerServiceClient {
        public static array $built_with = [];        // options of every instance built in the run
        public array $options;
        public function __construct(array $options = []) {
            $this->options = $options;
            self::$built_with[] = $options;
        }
        public function projectName($project) { return 'projects/'.$project; }
        public function secretVersionName($project,$secret,$version) { return "projects/$project/secrets/$secret/versions/$version"; }
        public function accessSecretVersion($request) { return new \Google\Cloud\SecretManager\V1\AccessSecretVersionResponse(); }
    }
}
namespace Google\Cloud\SecretManager\V1 {
    class AccessSecretVersionRequest { public $name; public function setName($n){ $this->name=$n; return $this; } }
    class SecretPayloadStub { public function getData(){ return 'stub-secret-bytes'; } }
    class AccessSecretVersionResponse { public function getPayload(){ return new SecretPayloadStub(); } }
}
//endregion

namespace {

//region ENVIRONMENT
foreach (['PROJECT_ID','REDIS_HOST','REDIS_PORT','GOOGLE_APPLICATION_CREDENTIALS'] as $env_var) { putenv($env_var); unset($_SERVER[$env_var]); }
$_GET['_no_register_stream_wrapper'] = 1; // a project id is set in config, but we do not want Core7 to build a real StorageClient

$tmp_root = sys_get_temp_dir().'/cf-google-secrets-transport-test-'.getmypid();
@mkdir($tmp_root,0700,true);
ini_set('session.save_path',$tmp_root);
ob_start(); // Core7 starts a PHP session in terminal mode: no output may be sent before it

$php_warnings = [];
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$php_warnings) {
    $php_warnings[] = "[$errno] $errstr ($errfile:$errline)";
    return true;
});

include_once __DIR__.'/../src/Core7.php';
include_once __DIR__.'/../src/class/GoogleSecrets.php';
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

/** Build a Core7 rooted on a temp dir whose config.json carries the given config vars. */
function build_core(string $name, array $config): Core7 {
    global $tmp_root;
    $root = $tmp_root.'/'.$name;
    @mkdir($root,0700,true);
    $config['core.gcp.project_id'] = 'synthetic-project'; // so the constructor does not early-return on a missing project
    file_put_contents($root.'/config.json',json_encode($config,JSON_UNESCAPED_SLASHES));
    return new Core7($root);
}
function last_transport() { // transport of the most recently built client stub
    $all = \Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with;
    $last = end($all);
    return is_array($last) ? ($last['transport'] ?? '(none)') : '(no client built)';
}
const VERSION = 'projects/synthetic-project/secrets/synthetic-secret/versions/3';
//endregion

//region a) default: no config → the constructor builds the client with REST
section('a) default (no core.gcp.secrets.transport): constructor uses rest');
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$core = build_core('default',[]);
$gs = new GoogleSecrets($core);
check('GoogleSecrets->transport is rest by default', $gs->transport==='rest', "got: {$gs->transport}");
check('constructor built the client with transport=rest', last_transport()==='rest', 'got: '.last_transport());
check('no error on a valid project', !$gs->error, json_encode($gs->errorMsg));
//endregion

//region b) explicit rest
section('b) core.gcp.secrets.transport=rest: constructor uses rest');
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$core = build_core('rest',['core.gcp.secrets.transport'=>'rest']);
$gs = new GoogleSecrets($core);
check('transport resolved to rest', $gs->transport==='rest', "got: {$gs->transport}");
check('client built with transport=rest', last_transport()==='rest', 'got: '.last_transport());
//endregion

//region c) explicit grpc is honoured (opt-in only)
section('c) core.gcp.secrets.transport=grpc: constructor uses grpc (explicit opt-in)');
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$core = build_core('grpc',['core.gcp.secrets.transport'=>'grpc']);
$gs = new GoogleSecrets($core);
check('transport resolved to grpc', $gs->transport==='grpc', "got: {$gs->transport}");
check('client built with transport=grpc', last_transport()==='grpc', 'got: '.last_transport());
//endregion

//region d) any other value falls back to rest (never silently gRPC)
section('d) an unknown transport value falls back to rest');
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$core = build_core('weird',['core.gcp.secrets.transport'=>'tcp']);
$gs = new GoogleSecrets($core);
check('unknown value → rest', $gs->transport==='rest', "got: {$gs->transport}");
check('client built with transport=rest', last_transport()==='rest', 'got: '.last_transport());
//endregion

//region e) getSecretByName() builds its lazy client with the same transport (default rest)
section('e) getSecretByName() lazy client uses rest by default (the cache-keys read path)');
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$core = build_core('lazy-rest',[]);
$gs = new GoogleSecrets($core);
$gs->client = null; // force the lazy branch in getSecretByName()
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$data = $gs->getSecretByName(VERSION);
check('getSecretByName returned the stub payload without error', $data==='stub-secret-bytes' && !$gs->error, json_encode($gs->errorMsg));
check('lazy client built with transport=rest', last_transport()==='rest', 'got: '.last_transport());
//endregion

//region f) getSecretByName() lazy client honours an explicit grpc
section('f) getSecretByName() lazy client uses grpc when configured');
$core = build_core('lazy-grpc',['core.gcp.secrets.transport'=>'grpc']);
$gs = new GoogleSecrets($core);
$gs->client = null;
\Google\Cloud\SecretManager\V1\Client\SecretManagerServiceClient::$built_with = [];
$gs->getSecretByName(VERSION);
check('lazy client built with transport=grpc', last_transport()==='grpc', 'got: '.last_transport());
//endregion

//region SUMMARY
echo "\nversion: ".$core->_version."\n";
echo "PHP warnings/notices captured during the whole run: ".count($php_warnings)."\n";
foreach ($php_warnings as $w) echo "  - $w\n";
echo "\n{$checks} checks, {$failures} failures\n";
exec('rm -rf '.escapeshellarg($tmp_root));
exit($failures?1:0);
//endregion

}
