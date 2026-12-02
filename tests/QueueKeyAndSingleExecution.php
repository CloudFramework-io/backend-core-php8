<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   Process: /cloud-platform/threat-management
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 5125911624286208
/**
 * Isolated tests of /queue since 8.5.32 (src/api/queue.php, CoreRequest and RESTful):
 *  - only a call with X-CF-QUEUE-KEY equal to CF_QUEUE_KEY (or core.queue.key) creates a task; no key configured = fail
 *    closed; the interactive mode is gone and _extra_headers is ignored; only application X-* headers are forwarded;
 *  - the queue is core.queue.queue_id over QUEUE_ID, never _queue_id; a failure of Cloud Tasks is 503;
 *  - CoreRequest adds X-CF-QUEUE-KEY only to /queue/ of the hosts of the application (checked against a local HTTP
 *    server that echoes the headers, through call() and getCurl());
 *  - a task created by /queue with X-AppEngine-TaskExecutionCount > 0 is not run again (through Core7::dispatch()).
 *
 * Self-contained: Cloud Tasks is a stub (no vendor/ autoload, no network to Google), the only server is the PHP built-in
 * server on 127.0.0.1. Every key and value is synthetic (SYNTH_*), every IP is from the documentation ranges (RFC 5737).
 *
 * Run from the repository root:
 *   php tests/QueueKeyAndSingleExecution.php
 * Point it to another src/ (e.g. an older version, to see the suite fail) with:
 *   CF_TEST_SRC=/path/to/src php tests/QueueKeyAndSingleExecution.php
 * Exit code 0 when every check passes, 1 otherwise.
 */

//region ENVIRONMENT: clean env vars, temporary root
foreach (['CF_ENCRYPT_KEY','CF_ENCRYPT_SECRET','CF_CACHE_ENCRYPT_KEY','CF_CACHE_ENCRYPT_IV','PROJECT_ID','LOCATION_ID','QUEUE_ID','CF_QUEUE_KEY',
             'REDIS_HOST','REDIS_PORT','GAE_SERVICE','K_SERVICE','FUNCTION_TARGET','GOOGLE_APPLICATION_CREDENTIALS'] as $var) putenv($var);
unset($_SERVER['GAE_SERVICE'], $_SERVER['K_SERVICE'], $_SERVER['FUNCTION_TARGET']);
foreach (array_keys($_SERVER) as $key) if(strpos($key,'HTTP_') === 0) unset($_SERVER[$key]);

$tmp_root = sys_get_temp_dir().'/cf-core-queue-test-'.getmypid();
@mkdir($tmp_root.'/local_data/cache',0700,true);
@mkdir($tmp_root.'/api',0700,true);
file_put_contents($tmp_root.'/config.json','{}'); // app config.json included by src/config.json
ini_set('session.save_path',$tmp_root);
ob_start(); // Core7 starts a PHP session in terminal mode: no output may be sent before it
// RESTful::send() sends the response headers: in a terminal, after the first echo, PHP warns that they were already sent
set_error_handler(function ($errno, $errstr) { return str_contains($errstr, 'Cannot modify header information'); });

$src = rtrim(realpath(getenv('CF_TEST_SRC') ?: __DIR__.'/../src') ?: '', '/');
include_once $src.'/Core7.php';
include_once $src.'/class/RESTful.php';
//endregion

//region STUBS of Cloud Tasks: they record the task and can throw like the real client
$GLOBALS['tasks_created'] = [];
$GLOBALS['tasks_throw'] = false;
eval(<<<'PHP'
namespace Google\Cloud\Tasks\V2;
class HttpMethod { const GET=1; const POST=2; const PUT=3; const PATCH=4; const DELETE=5; const OPTIONS=6; }
class AppEngineRouting { public $service; function setService($s){ $this->service=$s; return $this; } }
class AppEngineHttpRequest {
    public $uri; public $method; public $body; public $headers=[]; public $routing;
    function setRelativeUri($u){ $this->uri=$u; return $this; }
    function setHttpMethod($m){ $this->method=$m; return $this; }
    function setBody($b){ $this->body=$b; return $this; }
    function setHeaders($h){ $this->headers=$h; return $this; }
    function setAppEngineRouting($r){ $this->routing=$r; return $this; }
}
class Task { public $request; public $schedule; function setAppEngineHttpRequest($r){ $this->request=$r; return $this; } function setScheduleTime($t){ $this->schedule=$t; return $this; } function getName(){ return 'projects/p/locations/l/queues/q/tasks/SYNTH_TASK'; } }
class CreateTaskRequest { public $parent; public $task; function setParent($p){ $this->parent=$p; return $this; } function setTask($t){ $this->task=$t; return $this; } function setResponseView($v){ return $this; } }
PHP);
eval(<<<'PHP'
namespace Google\Cloud\Tasks\V2\Task;
class View { const FULL = 2; }
PHP);
eval(<<<'PHP'
namespace Google\Cloud\Tasks\V2\Client;
class CloudTasksClient {
    static function queueName($p,$l,$q){ return "projects/$p/locations/$l/queues/$q"; }
    function createTask($request){
        if($GLOBALS['tasks_throw']) throw new \RuntimeException('SYNTH_INTERNAL_DETAIL permission denied on projects/SYNTH');
        $GLOBALS['tasks_created'][] = $request;
        return $request->task;
    }
}
PHP);
eval(<<<'PHP'
namespace Google\Protobuf;
class Timestamp { public $s; function setSeconds($s){ $this->s=$s; } function setNanos($n){} }
PHP);
include_once $src.'/api/queue.php';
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

const SYNTH_KEY = 'SYNTH_QUEUE_KEY_0123456789abcdef';

$core = new Core7($tmp_root);
ob_end_clean();

/**
 * Runs /queue once: resets the request, calls main() and send(), and returns what the caller would receive.
 * @param array $get query string params
 * @param array $headers HTTP_* entries of $_SERVER
 * @param array $config config-vars to set (null to unset)
 * @param array $env env vars to set ('' to unset)
 */
function run_queue(array $get = [], array $headers = [], array $config = [], array $env = [], string $uri = '/queue/synth/endpoint'): array {
    global $core;
    foreach (array_keys($_SERVER) as $key) if(strpos($key,'HTTP_') === 0) unset($_SERVER[$key]);
    foreach ($headers as $key => $value) $_SERVER[$key] = $value;
    $env += ['CF_QUEUE_KEY'=>SYNTH_KEY, 'PROJECT_ID'=>'synth-project', 'LOCATION_ID'=>'europe-west1', 'QUEUE_ID'=>'synth-env-queue'];
    foreach ($env as $var => $value) putenv($value === '' ? $var : "$var=$value");
    foreach (['core.queue.key','core.queue.queue_id','core.queue.hosts','core.queue.single_execution'] as $var) $core->config->set($var, null);
    foreach ($config as $var => $value) $core->config->set($var, $value);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $uri.($get ? '?'.http_build_query($get) : '');
    $_GET = $get;
    $core->system->url['url_uri'] = $_SERVER['REQUEST_URI'];
    $core->system->url['url'] = $uri;
    $core->errors->lines = 0; $core->errors->data = [];
    $core->logs->lines = 0; $core->logs->data = [];
    $GLOBALS['tasks_created'] = [];

    $api = new API($core);
    $api->main();
    $out = json_decode((string)$api->send(false, true), true) ?: [];
    return ['api'=>$api, 'out'=>$out, 'status'=>$out['status'] ?? null, 'code'=>$out['code'] ?? null,
        'tasks'=>$GLOBALS['tasks_created'], 'json'=>json_encode($out), 'logs'=>json_encode($core->logs->data)];
}
function task_headers(array $r): array { return $r['tasks'][0]->task->request->headers ?? []; }
//endregion

echo "/queue key, queue and single execution (".$core->_version.")\n";

//region a) the key of the queue
section('a) X-CF-QUEUE-KEY');
$r = run_queue(['a'=>'1'], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
check('right key: 200 and one task created', $r['status'] === 200 && count($r['tasks']) === 1, $r['json']);
check('the task calls the path without /queue', str_starts_with($r['tasks'][0]->task->request->uri ?? '', '/synth/endpoint?a=1&cloudframework_queued=1'));
check('the key is not in the response', !str_contains($r['json'], SYNTH_KEY));

$r = run_queue([], []);
check('missing header: 401 security-error', $r['status'] === 401 && $r['code'] === 'security-error' && !$r['tasks'], $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY.'x']);
check('wrong header: 401 and no task', $r['status'] === 401 && !$r['tasks'], $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'']);
check('empty header: 401', $r['status'] === 401 && !$r['tasks']);
check('the key of the server is not in the response nor the logs of a rejected call', !str_contains($r['json'], SYNTH_KEY) && !str_contains($r['logs'], SYNTH_KEY));
$r = run_queue(['cloudframework_queued'=>'1'], []);
check('a caller sending cloudframework_queued does not turn the 401 into a 200', $r['status'] === 401, $r['json']);

$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['CF_QUEUE_KEY'=>'']);
check('no key configured: fail closed, 503 queue-key-not-configured, no task', $r['status'] === 503 && $r['code'] === 'queue-key-not-configured' && !$r['tasks'], $r['json']);
check('the message tells the operator to set CF_QUEUE_KEY', str_contains($r['json'], 'CF_QUEUE_KEY'));
$r = run_queue([], [], [], ['CF_QUEUE_KEY'=>'']);
check('no key configured and no header: also 503 (an empty header never matches an empty key)', $r['status'] === 503 && !$r['tasks']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'short'], [], ['CF_QUEUE_KEY'=>'short']);
check('a key shorter than 16 characters is not used: 503', $r['status'] === 503 && !$r['tasks'], $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_CONFIG_KEY_0123456789'], ['core.queue.key'=>'SYNTH_CONFIG_KEY_0123456789'], ['CF_QUEUE_KEY'=>'']);
check('without CF_QUEUE_KEY the config-var core.queue.key is used', $r['status'] === 200 && count($r['tasks']) === 1, $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_CONFIG_KEY_0123456789'], ['core.queue.key'=>'SYNTH_CONFIG_KEY_0123456789']);
check('CF_QUEUE_KEY takes precedence over core.queue.key', $r['status'] === 401);
$core->config->data['env_vars'] = ['CF_QUEUE_KEY'=>'SYNTH_SECRET_ENV_KEY_0123456789'];
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_SECRET_ENV_KEY_0123456789'], [], ['CF_QUEUE_KEY'=>'']);
check('CF_QUEUE_KEY of the env_vars secret (CoreConfig::getEnvVar) is used when the process has none', $r['status'] === 200 && count($r['tasks']) === 1, $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_SECRET_ENV_KEY_0123456789']);
check('the process environment takes precedence over the env_vars secret', $r['status'] === 401);
unset($core->config->data['env_vars']);

// A copy of the env_vars secret cached before CF_QUEUE_KEY was added: getQueueKey() reads the secret again, once per request
$real_config = $core->config;
class SynthStaleEnvVarsConfig extends CoreConfig {
    public int $reloads = 0; public bool $secret_has_key = true;
    public function readEnvVarsFromGCPSecrets($gpc_project_id = '',$gpc_secret_id = '', $reload=false) {
        $this->reloads++;
        $this->data['env_vars'] = $this->secret_has_key ? ['CF_QUEUE_KEY'=>'SYNTH_RELOADED_KEY_0123456789'] : ['OTHER'=>'x'];
        return true;
    }
}
$stub = (new ReflectionClass('SynthStaleEnvVarsConfig'))->newInstanceWithoutConstructor();
$rc = new ReflectionClass('CoreConfig');
foreach ($rc->getProperties() as $prop) { if($prop->isInitialized($real_config)) $prop->setValue($stub, $prop->getValue($real_config)); }
$reset_flag = function () use ($core) { $p = new ReflectionProperty(get_class($core->security), 'queue_key_env_vars_reloaded'); $p->setValue($core->security, false); };
class SynthMemoryCache extends CoreCache {
    public array $store = [];
    function get($key, $expireTime = -1, $hash = '', $cache_secret_key = '', $cache_secret_iv = '') {
        if(!isset($this->store[$key])) return null;
        if($expireTime > 0 && time() - $this->store[$key]['t'] > $expireTime) return null;
        return $this->store[$key]['v'];
    }
    function set($key, $object, $hash = null, $cache_secret_key = '', $cache_secret_iv = '') { $this->store[$key] = ['v'=>$object, 't'=>time()]; return true; }
    function delete($key) { unset($this->store[$key]); return true; }
}
$real_cache = $core->cache;
$core->cache = (new ReflectionClass('SynthMemoryCache'))->newInstanceWithoutConstructor();
$core->config = $stub;
$stub->data['env_vars'] = ['OTHER'=>'stale-copy-without-the-key'];
$stub->data['core.gcp.secrets.env_vars'] = 'synth-env-vars-secret';
$core->cache->delete(CoreSecurity::QUEUE_KEY_RELOAD_MISS_CACHE);
$reset_flag();
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_RELOADED_KEY_0123456789'], [], ['CF_QUEUE_KEY'=>'']);
check('a stale cached env_vars without CF_QUEUE_KEY: the secret is read again and the key is found (200)', $r['status'] === 200 && count($r['tasks']) === 1 && $stub->reloads === 1, $r['json'].' reloads='.$stub->reloads);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_RELOADED_KEY_0123456789'], [], ['CF_QUEUE_KEY'=>'']);
check('the reload happens at most once per request (no second read in the same request)', $stub->reloads === 1, 'reloads='.$stub->reloads);
$stub->secret_has_key = false; $stub->data['env_vars'] = ['OTHER'=>'x']; $stub->reloads = 0; $reset_flag();
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['CF_QUEUE_KEY'=>'']);
check('the secret really has no key: one reload, then fail closed with 503', $r['status'] === 503 && $stub->reloads === 1 && !$r['tasks'], $r['json']);
$reset_flag();  // a new request
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['CF_QUEUE_KEY'=>'']);
check('after a reload that found no key, the next request does not read the secret again (miss marker)', $stub->reloads === 1 && $r['status'] === 503, 'reloads='.$stub->reloads);
$core->cache->store[CoreSecurity::QUEUE_KEY_RELOAD_MISS_CACHE]['t'] -= CoreSecurity::QUEUE_KEY_RELOAD_MISS_TTL + 1; $reset_flag();
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['CF_QUEUE_KEY'=>'']);
check('once the miss marker expires the secret is read again', $stub->reloads === 2, 'reloads='.$stub->reloads);
$core->cache->delete(CoreSecurity::QUEUE_KEY_RELOAD_MISS_CACHE); $stub->reloads = 0; $reset_flag();
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>'SYNTH_CONFIG_KEY_0123456789'], ['core.queue.key'=>'SYNTH_CONFIG_KEY_0123456789'], ['CF_QUEUE_KEY'=>'']);
check('with core.queue.key configured the secret is not read again', $stub->reloads === 0 && $r['status'] === 200, $r['json'].' reloads='.$stub->reloads);
$stub->data['core.gcp.secrets.env_vars'] = null; $stub->reloads = 0; $reset_flag();
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['CF_QUEUE_KEY'=>'']);
check('without core.gcp.secrets.env_vars no reload is attempted', $stub->reloads === 0 && $r['status'] === 503);
$core->config = $real_config; $core->cache = $real_cache; $reset_flag();
//endregion

//region b) _interactive and _extra_headers
section('b) _interactive and _extra_headers');
$r = run_queue(['_interactive'=>'1'], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
check('_interactive: 400 params-error "interactive mode has been removed", no task', $r['status'] === 400 && $r['code'] === 'params-error' && str_contains($r['json'], 'interactive mode has been removed') && !$r['tasks'], $r['json']);
$r = run_queue(['_interactive'=>'1'], []);
check('_interactive without key: 401 (the key is checked first)', $r['status'] === 401);

$platform_headers = [
    'HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY, 'HTTP_X_DS_TOKEN'=>'SYNTH_DS_TOKEN', 'HTTP_X_WEB_KEY'=>'SYNTH_WEB_KEY', 'HTTP_X_EXTRA_INFO'=>'SYNTH_EXTRA',
    'HTTP_X_APPENGINE_USER_IP'=>'198.51.100.7', 'HTTP_X_APPENGINE_QUEUENAME'=>'SYNTH_Q', 'HTTP_X_GOOGLE_INTERNAL'=>'SYNTH_G',
    'HTTP_X_FORWARDED_FOR'=>'198.51.100.8', 'HTTP_X_FORWARDED_PROTO'=>'https', 'HTTP_X_CLOUD_TRACE_CONTEXT'=>'SYNTH_TRACE',
    'HTTP_X_CLOUDTASKS_TASKNAME'=>'SYNTH_TN', 'HTTP_AUTHORIZATION'=>'Bearer SYNTH_BEARER', 'HTTP_COOKIE'=>'SYNTH_COOKIE=1',
];
$r = run_queue(['_extra_headers'=>'Authorization,Cookie,X-Cf-Queue-Key'], $platform_headers);
$h = task_headers($r);
check('the task is created', $r['status'] === 200 && count($r['tasks']) === 1, $r['json']);
check('application headers are forwarded (X-DS-TOKEN, X-WEB-KEY, X-EXTRA-INFO)', ($h['X-DS-TOKEN'] ?? null) === 'SYNTH_DS_TOKEN' && ($h['X-WEB-KEY'] ?? null) === 'SYNTH_WEB_KEY' && ($h['X-EXTRA-INFO'] ?? null) === 'SYNTH_EXTRA', json_encode($h));
check('X-CF-QUEUE-KEY is not forwarded', !array_key_exists('X-CF-QUEUE-KEY', $h) && !str_contains(json_encode($h), SYNTH_KEY));
$leaked = array_filter(array_keys($h), fn($k) => preg_match('/^X-(APPENGINE|GOOGLE|FORWARDED|CLOUD|CLOUDTASKS)-/', $k));
check('no X-AppEngine-*, X-Google-*, X-Forwarded-*, X-Cloud-*, X-CloudTasks-* forwarded', !$leaked, json_encode($leaked));
check('_extra_headers is ignored: no Authorization nor Cookie forwarded', !array_key_exists('Authorization', $h) && !array_key_exists('Cookie', $h) && !str_contains(json_encode($h), 'SYNTH_BEARER'), json_encode($h));
check('_extra_headers is not a parameter of the task', is_array($r['out']['data']['data_sent'] ?? null) && !array_key_exists('_extra_headers', $r['out']['data']['data_sent']));
//endregion

//region c) project, region and queue
section('c) queue from the server configuration');
$r = run_queue(['_queue_id'=>'SYNTH-attacker-queue', '_project_id'=>'attacker', '_location_id'=>'us-central1'], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
check('without core.queue.queue_id: the env var QUEUE_ID', ($r['tasks'][0]->parent ?? '') === 'projects/synth-project/locations/europe-west1/queues/synth-env-queue', $r['tasks'][0]->parent ?? $r['json']);
check('_queue_id, _project_id and _location_id are not parameters of the task', is_array($r['out']['data']['data_sent'] ?? null) && !array_intersect(['_queue_id','_project_id','_location_id'], array_keys($r['out']['data']['data_sent'])));
$r = run_queue(['_queue_id'=>'SYNTH-attacker-queue'], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], ['core.queue.queue_id'=>'synth-config-queue']);
check('core.queue.queue_id takes precedence over QUEUE_ID', ($r['tasks'][0]->parent ?? '') === 'projects/synth-project/locations/europe-west1/queues/synth-config-queue', $r['tasks'][0]->parent ?? $r['json']);
check('the response says the queue used', ($r['out']['data']['QUEUE_ID'] ?? null) === 'synth-config-queue');
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], ['core.queue.queue_id'=>'bad queue/../x']);
check('a wrong queue id in the configuration: error, no task', $r['status'] === 503 && !$r['tasks'], $r['json']);
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY], [], ['QUEUE_ID'=>'']);
check('no queue configured at all: error, no task', $r['status'] === 503 && !$r['tasks']);
$r = run_queue(['_appengine_service'=>'api7'], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
check('_appengine_service routes the task to the service', ($r['tasks'][0]->task->request->routing->service ?? null) === 'api7', $r['json']);
//endregion

//region d) Cloud Tasks errors
section('d) createTask fails');
$GLOBALS['tasks_throw'] = true;
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
$GLOBALS['tasks_throw'] = false;
check('503 queue-task-not-created', $r['status'] === 503 && $r['code'] === 'queue-task-not-created' && ($r['out']['success'] ?? true) === false, $r['json']);
check('the exception detail is not in the message nor the errors', !str_contains(json_encode([$r['out']['message'] ?? '', $r['out']['errors'] ?? []]), 'SYNTH_INTERNAL_DETAIL'), $r['json']);
check('the exception detail goes to the log of the server', str_contains($r['logs'], 'SYNTH_INTERNAL_DETAIL'));
$_SERVER['GAE_SERVICE'] = 'synth-service';   // in a managed runtime the logs are not returned (8.5.26)
$GLOBALS['tasks_throw'] = true;
$r = run_queue([], ['HTTP_X_CF_QUEUE_KEY'=>SYNTH_KEY]);
$GLOBALS['tasks_throw'] = false;
unset($_SERVER['GAE_SERVICE']);
check('in App Engine the exception detail is nowhere in the response', $r['status'] === 503 && !str_contains($r['json'], 'SYNTH_INTERNAL_DETAIL'), $r['json']);
//endregion

//region e) CoreRequest: X-CF-QUEUE-KEY only for /queue/ of our hosts
section('e) CoreRequest adds X-CF-QUEUE-KEY');
putenv('CF_QUEUE_KEY='.SYNTH_KEY);
putenv('PROJECT_ID=synth-project');
$core->config->set('core.queue.hosts', ['api.synth.example','API2.Synth.Example']);
$_SERVER['HTTP_HOST'] = 'current.synth.example:8443';
$targets = [
    'https://current.synth.example/queue/x' => false,         // HTTP_HOST is written by the caller: never trusted for a non-loopback host
    'http://current.synth.example:8443/queue/x' => false,
    'https://synth-project.appspot.com/queue/x' => true,
    'https://api7-dot-synth-project.appspot.com/queue/x?a=1' => true,
    'https://api.synth.example/queue/x' => true,
    'https://api2.synth.example/queue/x' => true,
    'http://api.synth.example/queue/x' => false,              // configured hosts only with https
    'https://api.synth.example/other/queue/x' => false,       // path does not start with /queue/
    'https://api.synth.example/queuex/x' => false,
    'https://api.synth.example/queue' => false,
    'https://evil.example/queue/x' => false,
    'https://api.synth.example.evil.example/queue/x' => false,
    'https://evilapi.synth.example/queue/x' => false,
    'https://synth-project.appspot.com.evil.example/queue/x' => false,
    'https://x.y-dot-synth-project.appspot.com/queue/x' => false,
    'https://other-project.appspot.com/queue/x' => false,
    'https://api.synth.example@evil.example/queue/x' => false,
    'https://evil.example\\@api.synth.example/queue/x' => false,
    'https://evil.example#@api.synth.example/queue/x' => false,
    "https://api.synth.example/queue/x\r\nX-A: b" => false,
];
foreach ($targets as $url => $expected)
    check(($expected ? 'target    ' : 'NOT target').' '.addcslashes($url, "\r\n"), $core->request->isQueueKeyTarget($url) === $expected);
unset($_SERVER['HTTP_HOST']);
check('without HTTP_HOST (a script) the current host does not match an empty host', $core->request->isQueueKeyTarget('https://current.synth.example/queue/x') === false);

// a caller-controlled Host header in a managed runtime
foreach (['GAE_SERVICE','K_SERVICE','FUNCTION_TARGET'] as $runtime_var) {
    $_SERVER[$runtime_var] = 'synth-service';
    $_SERVER['HTTP_HOST'] = 'evil.example';
    check("$runtime_var: Host: evil.example does not make https://evil.example/queue/ a target", $core->request->isQueueKeyTarget('https://evil.example/queue/x') === false);
    $_SERVER['HTTP_HOST'] = 'localhost:9999';
    check("$runtime_var: not even Host: localhost (the loopback exception is only for local development)", $core->request->isQueueKeyTarget('http://localhost:9999/queue/x') === false);
    check("$runtime_var: the configured hosts are still targets", $core->request->isQueueKeyTarget('https://api.synth.example/queue/x') === true && $core->request->isQueueKeyTarget('https://api7-dot-synth-project.appspot.com/queue/x') === true);
    unset($_SERVER[$runtime_var], $_SERVER['HTTP_HOST']);
}
$_SERVER['HTTP_HOST'] = 'localhost:9999';
check('local development: http://localhost:9999/queue/ with Host: localhost:9999 is a target', $core->request->isQueueKeyTarget('http://localhost:9999/queue/x') === true);
check('local development: a loopback target that is not the current host is not a target', $core->request->isQueueKeyTarget('http://127.0.0.1:9999/queue/x') === false);
$_SERVER['HTTP_HOST'] = 'evil.example';
check('local development: Host: evil.example is not trusted either', $core->request->isQueueKeyTarget('https://evil.example/queue/x') === false);
unset($_SERVER['HTTP_HOST']);

// a local HTTP server that echoes the request headers
$router = $tmp_root.'/echo.php';
file_put_contents($router, '<?php if(preg_match("#^/(queue/)?redirect#", $_SERVER["REQUEST_URI"])) { header("Location: http://localhost:".$_SERVER["SERVER_PORT"]."/landing", true, 302); exit; } header("Content-Type: application/json"); $h=[]; foreach($_SERVER as $k=>$v) if(strpos($k,"HTTP_")===0) $h[$k]=$v; echo json_encode(["uri"=>$_SERVER["REQUEST_URI"],"headers"=>$h]);');
$port = 0;
for ($try = 0; $try < 20 && !$port; $try++) {
    $candidate = random_int(20000, 60000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$candidate, $router], [1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
    for ($i = 0; $i < 40; $i++) { usleep(50000); if(@fsockopen('127.0.0.1', $candidate)) { $port = $candidate; break; } }
    if(!$port) proc_terminate($server);
}
register_shutdown_function(function () use (&$server, $tmp_root) {
    if(isset($server) && is_resource($server)) { proc_terminate($server); proc_close($server); }
    exec('rm -rf '.escapeshellarg($tmp_root));
});
if(!$port) { check('local echo server started', false); }
else {
    $core->request->sendSysLogs = false;
    $echo = function (string $how, string $path, array $extra = []) use ($core, $port) {
        $url = "http://127.0.0.1:{$port}{$path}";
        $core->request->error = false; $core->request->errorMsg = [];
        $raw = ($how === 'curl') ? $core->request->getCurl($url, null, 'GET', $extra ?: null) : $core->request->get($url, null, $extra ?: null);
        $json = json_decode((string)$raw, true);
        return $json['headers'] ?? [];
    };
    $_SERVER['HTTP_HOST'] = '127.0.0.1:'.$port;   // the echo server is "the current host"
    foreach (['call','curl'] as $how) {
        $h = $echo($how, '/queue/synth/x');
        check("$how(): /queue/ of the current host carries X-CF-QUEUE-KEY", ($h['HTTP_X_CF_QUEUE_KEY'] ?? null) === SYNTH_KEY, json_encode($h));
        $h = $echo($how, '/synth/x');
        check("$how(): a path that is not /queue/ does not carry it", !isset($h['HTTP_X_CF_QUEUE_KEY']), json_encode($h));
        $h = $echo($how, '/synth/x', ['X-CF-QUEUE-KEY'=>'SYNTH_FORWARDED_VALUE']);
        check("$how(): an X-CF-QUEUE-KEY passed by the caller is removed when the target is not a /queue/ of ours", !isset($h['HTTP_X_CF_QUEUE_KEY']), json_encode($h));
        $h = $echo($how, '/queue/synth/x', ['x-cf-queue-key'=>'SYNTH_FORWARDED_VALUE']);
        check("$how(): for /queue/ of ours the configured key replaces the one passed by the caller", ($h['HTTP_X_CF_QUEUE_KEY'] ?? null) === SYNTH_KEY, json_encode($h));
    }
    // redirects: never followed when the key is attached (call() follows them by default)
    $core->request->error = false;
    $raw = $core->request->get("http://127.0.0.1:{$port}/redirect");
    check('call(): without the key a redirect is still followed (default behaviour kept)', str_contains((string)$raw, '/landing'), (string)$raw);
    $raw = $core->request->get("http://127.0.0.1:{$port}/queue/redirect");
    check('call(): with the key attached the redirect is not followed', !str_contains((string)$raw, '/landing') && !str_contains((string)$raw, SYNTH_KEY), (string)$raw);
    check('call(): the 302 is returned as is', $core->request->getLastResponseCode() == 302, json_encode($core->request->responseHeaders));
    $raw = $core->request->getCurl("http://127.0.0.1:{$port}/queue/redirect");
    check('getCurl(): with the key attached the redirect is not followed', !str_contains((string)$raw, '/landing'), (string)$raw);

    $_SERVER['HTTP_HOST'] = 'other.synth.example';  // now 127.0.0.1 is a foreign host
    foreach (['call','curl'] as $how) {
        $h = $echo($how, '/queue/synth/x');
        check("$how(): /queue/ of a foreign host does not carry it", !isset($h['HTTP_X_CF_QUEUE_KEY']), json_encode($h));
    }
    $_SERVER['GAE_SERVICE'] = 'synth-service';      // managed runtime: the current host (127.0.0.1) is not trusted
    $_SERVER['HTTP_HOST'] = '127.0.0.1:'.$port;
    foreach (['call','curl'] as $how) {
        $h = $echo($how, '/queue/synth/x');
        check("$how(): in App Engine a Host header pointing to the target does not give it the key", !isset($h['HTTP_X_CF_QUEUE_KEY']), json_encode($h));
    }
    unset($_SERVER['GAE_SERVICE']);
    $_SERVER['HTTP_HOST'] = '127.0.0.1:'.$port;
    putenv('CF_QUEUE_KEY');
    $h = $echo('call', '/queue/synth/x');
    check('without a configured key nothing is added', !isset($h['HTTP_X_CF_QUEUE_KEY']), json_encode($h));
    putenv('CF_QUEUE_KEY='.SYNTH_KEY);
}
unset($_SERVER['HTTP_HOST']);
$core->config->set('core.queue.hosts', null);
//endregion

//region f) single execution through Core7::dispatch()
section('f) a task created by /queue runs once');
// RESTful::send() ends the process (die), so every dispatch runs in a child PHP process
file_put_contents($tmp_root.'/api/synth-task.php', '<?php $api_class = "SynthTaskAPI"; class SynthTaskAPI extends RESTful { function main() { touch(getenv("SYNTH_RAN_FILE")); $this->addReturnData(["ran"=>true]); } }');
$dispatcher = $tmp_root.'/dispatch.php';
file_put_contents($dispatcher, <<<'PHP'
<?php
[$self, $src, $root, $request] = $argv;
$request = json_decode($request, true);
foreach ($request['server'] as $key => $value) $_SERVER[$key] = $value;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/synth-task'.($request['get'] ? '?'.http_build_query($request['get']) : '');
$_GET = $request['get'];
@mkdir($root.'/child-sessions-'.getmypid(), 0700, true);   // the parent process holds the lock of its own session file
ini_set('session.save_path', $root.'/child-sessions-'.getmypid());
ob_start();
include_once $src.'/Core7.php';
$core = new Core7($root);
foreach ($request['config'] as $var => $value) $core->config->set($var, $value);
ob_end_clean();
register_shutdown_function(function () use ($core, $root) { file_put_contents($root.'/dispatch-logs.json', json_encode($core->logs->data)); });
$core->dispatch();
PHP);
/** dispatches /synth-task in a child process; returns [ran, decoded response, logs] */
function dispatch_task(array $get, array $headers, array $config = []): array {
    global $tmp_root, $src;
    $ran_file = $tmp_root.'/ran-'.uniqid();
    $env = getenv();
    unset($env['PROJECT_ID'], $env['CF_QUEUE_KEY']);   // no PROJECT_ID: no gs:// stream wrapper (no vendor/ here)
    $env['SYNTH_RAN_FILE'] = $ran_file;
    $env['PWD'] = $tmp_root;
    $process = proc_open([PHP_BINARY, $tmp_root.'/dispatch.php', $src, $tmp_root, json_encode(['get'=>$get,'server'=>$headers,'config'=>$config])],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file',$tmp_root.'/dispatch.err','a']], $pipes, $tmp_root, $env);
    $stdout = stream_get_contents($pipes[1]);
    proc_close($process);
    $ran = is_file($ran_file);
    return [$ran, json_decode($stdout, true) ?: ['raw'=>substr($stdout,0,300)], (string)@file_get_contents($tmp_root.'/dispatch-logs.json')];
}
$queued = ['cloudframework_queued'=>'1', 'cloudframework_queued_id'=>'SYNTH_QID'];
$task = ['HTTP_X_APPENGINE_QUEUENAME'=>'synth-queue', 'HTTP_X_APPENGINE_TASKNAME'=>'SYNTH_TASK'];

[$ran, $out] = dispatch_task($queued, $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'0']);
check('first execution (count 0, marker): the endpoint runs', $ran && ($out['data']['ran'] ?? null) === true, json_encode($out));
[$ran, $out, $logs] = dispatch_task($queued, $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'1']);
check('retry (count 1, marker): the endpoint does not run', !$ran, json_encode($out));
check('retry: 200 with code already-executed', ($out['status'] ?? null) === 200 && ($out['code'] ?? null) === 'already-executed' && ($out['success'] ?? null) === true, json_encode($out));
check('retry: a warning is logged', str_contains($logs, 'queue_task_already_executed') && str_contains($logs, 'SYNTH_QID'), $logs);
[$ran] = dispatch_task($queued, $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'3']);
check('retry (count 3): does not run', !$ran);
[$ran] = dispatch_task([], $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'1']);
check('a task without the marker (not created by /queue) runs', $ran);
[$ran] = dispatch_task($queued, ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'1']);
check('marker without X-AppEngine-QueueName: runs', $ran);
[$ran] = dispatch_task($queued, $task);
check('marker and queue without execution count: runs', $ran);
[$ran] = dispatch_task($queued, $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'1'], ['core.queue.single_execution'=>false]);
check('opt-out core.queue.single_execution = false: runs', $ran);
[$ran] = dispatch_task($queued, $task + ['HTTP_X_APPENGINE_TASKEXECUTIONCOUNT'=>'1'], ['core.queue.single_execution'=>'0']);
check('only the boolean false opts out ("0" does not)', !$ran);
//endregion

echo "\n{$checks} checks, ".($checks-$failures)." passed, {$failures} failed\n";
exit($failures ? 1 : 0);
