<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   Solution: backend-core-php8
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 4853987413327872
/**
 * Isolated tests of the direct access guard, since 8.5.44 (CoreEdgeGuard and its call in dispatcher.php).
 *
 * Contract under test:
 *   a. Only the key of the load balancer, a queue, a cron or an internal call of App Engine are allowed.
 *   b. log never blocks; enforce only blocks direct requests; a doubtful configuration or an exception never blocks.
 *   c. Neither the key nor its hash are in any output.
 *   d. dispatcher.php: off by default without any effect, only acts in App Engine (or forced in a local server), and a
 *      missing or broken CoreEdgeGuard.php never stops the request. The real dispatcher.php runs in its own process,
 *      with a fake Core7.php in a temporary folder.
 *   e. Mutations: the checks run again over copies with the logic broken, and they must fail in all of them.
 *
 * Self-contained: no network, no credentials, no vendor/.
 *
 * Run from the repository root:
 *   php tests/CoreEdgeGuard.php            checks and mutations
 *   php tests/CoreEdgeGuard.php --only     only the checks
 * Exit code 0 when every check passes, 1 otherwise. A PHP warning is a failure.
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
    if(!(error_reporting() & $no)) return false;
    throw new ErrorException("{$str} @ {$file}:{$line}", 0, $no);
});

$SRC = getenv('EDGE_GUARD_TEST_SRC') ?: realpath(__DIR__.'/../src');
$TMP = sys_get_temp_dir().'/cf-core-edge-guard-test-'.getmypid();
mkdir($TMP);
register_shutdown_function(function () use ($TMP) { remove($TMP); });
function remove(string $path): void
{
    if(is_dir($path) && !is_link($path)) { foreach (array_diff(scandir($path), ['.','..']) as $f) remove("{$path}/{$f}"); rmdir($path); }
    elseif(is_file($path)) unlink($path);
}

$total = $failed = 0;
function check(string $name, mixed $expected, mixed $got): void
{
    global $total, $failed;
    $total++;
    if($expected === $got) return;
    $failed++;
    echo "  FAIL {$name}\n       expected: ", json_encode($expected), "\n       got:      ", json_encode($got), "\n";
}

require $SRC.'/class/CoreEdgeGuard.php';

$KEY = 'synthetic-Key-0123456789abcdef';
$KEY2 = 'synthetic-New-Key-fedcba9876543210';
$H1 = hash('sha256', $KEY);
$H2 = hash('sha256', $KEY2);
$get = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/_version', 'HTTP_HOST' => 'api.example.com', 'HTTP_X_APPENGINE_USER_IP' => '203.0.113.7'];

//region applies()
foreach ([
    'nothing' => [[], [], false], 'App Engine in getenv()' => [[], ['GAE_SERVICE' => 'api'], true], 'App Engine in $_SERVER' => [['GAE_SERVICE' => 'api'], [], true],
    'Cloud Run' => [[], ['K_SERVICE' => 'x'], false], 'Cloud Functions' => [[], ['FUNCTION_TARGET' => 'x'], false],
    'local, forced' => [[], ['CF_EDGE_LOCAL_TEST' => '1'], true], 'local, 0' => [[], ['CF_EDGE_LOCAL_TEST' => '0'], false], 'local, true' => [[], ['CF_EDGE_LOCAL_TEST' => 'true'], false],
    'forced by a header' => [['HTTP_CF_EDGE_LOCAL_TEST' => '1', 'CF_EDGE_LOCAL_TEST' => '1'], ['HTTP_CF_EDGE_LOCAL_TEST' => '1'], false],
    'Cloud Run is never forced' => [[], ['K_SERVICE' => 'x', 'CF_EDGE_LOCAL_TEST' => '1'], false], 'Cloud Functions is never forced' => [['FUNCTION_TARGET' => 'x'], ['CF_EDGE_LOCAL_TEST' => '1'], false],
    'App Engine, forced or not' => [[], ['GAE_SERVICE' => 'api', 'CF_EDGE_LOCAL_TEST' => '0'], true],
] as $n => [$s, $e, $expected]) check("applies: {$n}", $expected, CoreEdgeGuard::applies($s, $e));
//endregion

//region config()
$cfg = fn($m, $h) => CoreEdgeGuard::config($m, $h);
$off = fn(array $c) => [$c['mode'], $c['problem']];
foreach ([false, null, '', 'off', 'OFF', 'false', []] as $m) check('mode '.json_encode($m).' is off without notice', ['off', null], $off($cfg($m, $H1)));
foreach (['on', 'true', '1', 'enforced', 'log enforce'] as $m) check("unknown mode {$m}", ['off', 'unknown-mode'], $off($cfg($m, $H1)));
foreach (['log', 'enforce'] as $m) {
    check("{$m} with a hash", ['mode' => $m, 'hashes' => [$H1], 'problem' => null], $cfg($m, $H1));
    check("{$m} with spaces and capitals", ['mode' => $m, 'hashes' => [$H1, $H2], 'problem' => null], $cfg(' '.strtoupper($m).' ', ' '.strtoupper($H1)." ,\t{$H2}\n"));
    foreach ([
        'missing' => false, 'empty' => '', 'spaces' => '  ', 'placeholder' => 'PUT-THE-HASH-HERE', 'short' => substr($H1, 1), 'long' => $H1.'a',
        'not hexadecimal' => 'g'.substr($H1, 1), 'array' => [$H1], 'the key itself' => $KEY, 'second wrong' => "{$H1},x", 'first wrong' => "x,{$H1}",
        'ending comma' => "{$H1},", 'three' => "{$H1},{$H2},{$H1}", 'semicolon' => "{$H1};{$H2}", 'hash of the empty string' => hash('sha256', ''), 'line breaks inside' => "{$H1}\n\n{$H2}",
    ] as $n => $h) check("{$m}, hash {$n}: off with notice", ['mode' => 'off', 'hashes' => [], 'problem' => 'invalid-key-hash'], $cfg($m, $h));
}
check('off with a malformed hash gives no notice', ['off', null], $off($cfg('off', 'x')));
//endregion

//region decide()
$one = $cfg('enforce', $H1);
$two = $cfg('enforce', "{$H1},{$H2}");
$decide = fn(array $s, $c = null) => array_values(CoreEdgeGuard::decide($s + $get, $c ?? $one));
check('right key', [true, 'edge-key', 'match-1'], $decide(['HTTP_CF_EDGE_KEY' => $KEY]));
check('two hashes, the first', [true, 'edge-key', 'match-1'], $decide(['HTTP_CF_EDGE_KEY' => $KEY], $two));
check('two hashes, the second', [true, 'edge-key', 'match-2'], $decide(['HTTP_CF_EDGE_KEY' => $KEY2], $two));
check('two hashes, another key', [false, 'direct-invalid-key', 'invalid'], $decide(['HTTP_CF_EDGE_KEY' => 'other'], $two));
check('a retired key is not valid', [false, 'direct-invalid-key', 'invalid'], $decide(['HTTP_CF_EDGE_KEY' => $KEY2]));
check('no key', [false, 'direct', 'absent'], $decide([]));
check('empty key', [false, 'direct', 'absent'], $decide(['HTTP_CF_EDGE_KEY' => '']));
foreach (['fake' => 'fake', 'only spaces' => '   ', 'space before' => " {$KEY}", 'space after' => "{$KEY} ", 'upper case' => strtoupper($KEY), 'lower case' => strtolower($KEY),
    'very long' => str_repeat('a', 100000), 'long with the right start' => $KEY.str_repeat('a', 600), 'array' => [$KEY], 'number' => 5, 'the hash' => $H1, 'the configuration' => "{$H1},{$H2}", 'null byte' => "{$KEY}\0"] as $n => $k)
    check("key {$n}", [false, 'direct-invalid-key', 'invalid'], $decide(['HTTP_CF_EDGE_KEY' => $k]));
$long = str_repeat('k', 513);
check('a key longer than 512 is not evaluated', [false, 'direct-invalid-key', 'invalid'], $decide(['HTTP_CF_EDGE_KEY' => $long], $cfg('log', hash('sha256', $long))));
check('no hash configured', [false, 'direct', 'unverified'], $decide(['HTTP_CF_EDGE_KEY' => $KEY], $cfg('off', '')));

check('queue', [true, 'queue', 'absent'], $decide(['HTTP_X_APPENGINE_QUEUENAME' => 'default']));
check('queue with a fake key', [true, 'queue', 'invalid'], $decide(['HTTP_X_APPENGINE_QUEUENAME' => 'default', 'HTTP_CF_EDGE_KEY' => 'x']));
check('cron', [true, 'cron', 'absent'], $decide(['HTTP_X_APPENGINE_CRON' => 'true']));
foreach (['empty queue' => ['HTTP_X_APPENGINE_QUEUENAME' => ''], 'queue array' => ['HTTP_X_APPENGINE_QUEUENAME' => ['default']], 'empty cron' => ['HTTP_X_APPENGINE_CRON' => ''], 'cron false' => ['HTTP_X_APPENGINE_CRON' => 'false'],
    'marks removed by App Engine' => ['HTTP_USER_AGENT' => 'AppEngine-Google; (+http://code.google.com/appengine)'], 'other queue headers' => ['HTTP_X_APPENGINE_TASKNAME' => 'a', 'HTTP_X_CLOUDSCHEDULER' => 'true', 'HTTP_X_CLOUDTASKS_QUEUENAME' => 'default'],
    'internal IP in a normal path' => ['HTTP_X_APPENGINE_USER_IP' => '0.1.0.3'], 'internal IP only in X-Forwarded-For' => ['REQUEST_URI' => '/_ah/warmup', 'HTTP_X_FORWARDED_FOR' => '0.1.0.3']] as $n => $s)
    check("not enough: {$n}", [false, 'direct', 'absent'], $decide($s));

$ah = fn(string $method, string $uri, string $ip) => $decide(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'HTTP_X_APPENGINE_USER_IP' => $ip])[1];
foreach ([['GET', '/_ah/warmup'], ['GET', '/_ah/start'], ['GET', '/_ah/stop'], ['GET', '/_ah/warmup?a=1'], ['POST', '/_ah/mail/ana@example.com'], ['POST', '/_ah/mail/ana%40example.com'], ['POST', '/_ah/bounce']] as [$m, $u]) {
    check("internal {$m} {$u}", 'appengine-internal', $ah($m, $u, '0.1.0.3'));
    foreach (['203.0.113.7', '0.0.0.0', '0.1.1.3', '10.1.0.3', '0.1.0.3, 1.2.3.4', '0.1.0.999', '', '::1'] as $ip) check("{$m} {$u} from '{$ip}'", 'direct', $ah($m, $u, $ip));
}
foreach ([['POST', '/_ah/warmup'], ['GET', '/_ah/mail/ana@example.com'], ['GET', '/_ah/bounce'], ['GET', '/_ah'], ['GET', '/_ah/health'], ['GET', '/_ah/warmup/x'], ['GET', '/_ah/warmupx'], ['GET', '//_ah/warmup'], ['GET', '/x/_ah/warmup'],
    ['GET', '/a?/_ah/warmup'], ['POST', '/_ah/mail/'], ['POST', '/_ah/mail/a/b'], ['GET', "/_ah/warmup\n"]] as [$m, $u]) check("not internal {$m} ".json_encode($u), 'direct', $ah($m, $u, '0.1.0.3'));
check('empty request', ['allow' => false, 'reason' => 'direct', 'key' => 'absent'], CoreEdgeGuard::decide([], $one));
check('values that are not strings', ['allow' => false, 'reason' => 'direct', 'key' => 'absent'], CoreEdgeGuard::decide(['REQUEST_METHOD' => [], 'REQUEST_URI' => [], 'HTTP_X_APPENGINE_USER_IP' => [], 'HTTP_X_APPENGINE_CRON' => []], $one));
//endregion

//region maskPath()
$token = str_repeat('aB3', 14);
foreach (['/a/b' => '/a/b', '' => '', '/a?x=1' => '/a', '/a#x' => '/a', '/u/ana@example.com/x' => '/u/***/x', '/u/ana%40example.com' => '/u/***', '/u/ana%2540example.com' => '/u/***', '/u/ana%252540example.com' => '/u/***',
    '/u/%61na%40example%2Ecom/y' => '/u/***/y', 'https://ana:pass@example.com/x?y' => 'https://***/x', "/t/{$token}/z" => '/t/***/z', "/a b\n\x80" => '/a?b??', "/\u{f1}" => '/??'] as $in => $out)
    check('path '.json_encode($in, JSON_INVALID_UTF8_SUBSTITUTE), $out, CoreEdgeGuard::maskPath($in));
check('path cut', 200, strlen(CoreEdgeGuard::maskPath(str_repeat('/abc', 500))));
//endregion

//region run()
$DIR = "{$TMP}/notice";
$run = function (array $s, $mode, $hashes) use ($get, $DIR) {
    if(is_dir($DIR)) remove($DIR);
    mkdir($DIR);
    $log = [];
    $r = CoreEdgeGuard::run($s + $get, $mode, $hashes, 'my-project', function (array $e) use (&$log) { $log[] = $e; }, $DIR);
    return [$r, $log];
};
$secret = ['HTTP_CF_EDGE_KEY' => 'key-never-shown', 'HTTP_AUTHORIZATION' => 'Bearer never-shown', 'HTTP_X_DS_TOKEN' => 'token-never-shown', 'HTTP_COOKIE' => 'cookie-never-shown',
    'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/core/signin/ana@example.com/in?password=never-shown', 'QUERY_STRING' => 'password=never-shown', 'HTTP_HOST' => 'API-dot-my-project.appspot.com', 'HTTP_X_CLOUD_TRACE_CONTEXT' => str_repeat('a1', 16).'/123;o=1'];
foreach (['off' => [0, false], 'log' => [1, false], 'enforce' => [1, true]] as $mode => [$lines, $block]) {
    [$r, $log] = $run($secret, $mode, $H1);
    check("{$mode}, direct: result", ['mode' => $mode, 'allow' => false, 'reason' => 'direct-invalid-key', 'key' => 'invalid', 'block' => $block], $r);
    check("{$mode}, direct: lines", $lines, count($log));
    if($lines) check("{$mode}, direct: entry", ['severity' => $block ? 'WARNING' : 'NOTICE', 'message' => 'CF_EDGE_DIRECT', 'component' => 'edge-guard', 'mode' => $mode, 'blocked' => $block, 'reason' => 'direct-invalid-key', 'method' => 'POST',
        'host' => 'api-dot-my-project.appspot.com', 'path' => '/core/signin/***/in', 'ip' => '203.0.113.7', 'logging.googleapis.com/trace' => 'projects/my-project/traces/'.str_repeat('a1', 16)], $log[0] ?? null);
    foreach ([['HTTP_CF_EDGE_KEY' => $KEY], ['HTTP_X_APPENGINE_QUEUENAME' => 'q'], ['HTTP_X_APPENGINE_CRON' => 'true'], ['HTTP_X_APPENGINE_USER_IP' => '0.1.0.3', 'REQUEST_URI' => '/_ah/warmup']] as $i => $s) {
        [$r, $log] = $run($s, $mode, $H1);
        check("{$mode}, allowed {$i}: neither blocked nor logged", [true, false, []], [$r['allow'], $r['block'], $log]);
    }
}
$out = json_encode([$run($secret, 'enforce', "{$H1},{$H2}"), $run(['HTTP_CF_EDGE_KEY' => $KEY], 'enforce', "{$H1},{$H2}"), $run(['HTTP_CF_EDGE_KEY' => $KEY], 'log', $KEY), $run($secret, 'on', $H1)]);
foreach (['never-shown', 'ana@', 'password', $KEY, substr($H1, 0, 8), substr($H2, 0, 8), substr(hash('sha256', 'key-never-shown'), 0, 8)] as $i => $needle) check("secret {$i} is in no output", false, str_contains($out, $needle));

foreach (['log' => 'x', 'enforce' => 'x', 'odd' => $H1] as $mode => $h) {
    [$r, $log] = $run([], $mode, $h);
    check("{$mode} misconfigured: not blocked, one notice", [false, 'off', 1, 'CF_EDGE_MISCONFIGURED'], [$r['block'], $r['mode'], count($log), $log[0]['message'] ?? null]);
    $again = [];
    $w = function (array $e) use (&$again) { $again[] = $e; };
    CoreEdgeGuard::run($get, $mode, $h, '', $w, $DIR);
    check("{$mode} misconfigured: the notice is not repeated", 0, count($again));
    foreach (glob("{$DIR}/*") as $f) touch($f, time() - 301);
    CoreEdgeGuard::run($get, $mode, $h, '', $w, $DIR);
    check("{$mode} misconfigured: another notice after 5 minutes", 1, count($again));
}
$calls = [];
$r = CoreEdgeGuard::run($get, 'enforce', $H1, '', function (array $e) use (&$calls, $KEY) { $calls[] = $e; if(count($calls) === 1) throw new RuntimeException("with {$KEY}"); }, $DIR);
check('exception: the request goes on', [true, false, 'error'], [$r['allow'], $r['block'], $r['reason']]);
check('exception: logged without its message', ['severity' => 'ERROR', 'message' => 'CF_EDGE_ERROR', 'component' => 'edge-guard', 'reason' => 'RuntimeException'], $calls[1] ?? null);
$r = CoreEdgeGuard::run($get, 'enforce', $H1, '', function () { throw new Error('always'); }, $DIR);
check('exception also when logging: the request goes on', false, $r['block']);

$bad = ['REQUEST_URI' => "/\"\\\x01\xff".str_repeat('/"\\', 400), 'HTTP_HOST' => str_repeat('h', 120), 'REQUEST_METHOD' => "GET\r\nX: 1", 'HTTP_X_CLOUD_TRACE_CONTEXT' => str_repeat('a', 32), 'HTTP_X_APPENGINE_USER_IP' => '2001:db8:1111:2222:3333:4444:5555:6666'];
$entry = $run($bad, 'enforce', $H1)[1][0] ?? [];
$line = json_encode($entry, JSON_UNESCAPED_SLASHES);
check('log line shorter than 1024 bytes', true, is_string($line) && strlen($line) < 1024);
check('made-up method', 'other', $entry['method'] ?? null);
check('made-up host', 'invalid', $run(['HTTP_HOST' => 'ana@example.com'], 'log', $H1)[1][0]['host'] ?? null);
check('made-up trace', false, isset($run(['HTTP_X_CLOUD_TRACE_CONTEXT' => 'x"y'], 'log', $H1)[1][0]['logging.googleapis.com/trace']));
//endregion

//region dispatcher.php in its own process, with a fake Core7.php
$ROOT = "{$TMP}/root";
mkdir("{$ROOT}/src/class", 0777, true);
mkdir("{$ROOT}/vendor");
file_put_contents("{$ROOT}/vendor/autoload.php", '<?php ');
copy("{$SRC}/dispatcher.php", "{$ROOT}/src/dispatcher.php");
file_put_contents("{$ROOT}/src/Core7.php", '<?php class Core7 { function __construct() { echo json_encode(["server" => isset($_SERVER["HTTP_CF_EDGE_KEY"]), "env" => isset($_ENV["HTTP_CF_EDGE_KEY"]), "loaded" => class_exists("CoreEdgeGuard", false),'
    .' "reason" => class_exists("CoreEdgeGuard", false) && property_exists("CoreEdgeGuard", "result") ? (CoreEdgeGuard::$result["reason"] ?? null) : null,'
    .' "globals" => array_values(array_diff(array_keys($GLOBALS), ["_GET","_POST","_COOKIE","_FILES","_SERVER","_ENV","_REQUEST","argv","argc","_root_path","__composer_autoload_files"]))]); exit; } }');
$guard = file_get_contents("{$SRC}/class/CoreEdgeGuard.php");
$dispatch = function (array $env, ?string $code) use ($ROOT) {
    $file = "{$ROOT}/src/class/CoreEdgeGuard.php";
    if(is_file($file)) unlink($file);
    if($code !== null) file_put_contents($file, $code);
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'variables_order=EGPCS', "{$ROOT}/src/dispatcher.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT,
        $env + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/x', 'PWD' => $ROOT, 'TMPDIR' => $ROOT, 'HTTP_CF_EDGE_KEY' => 'never-shown']);
    $o = stream_get_contents($pipes[1]);
    $e = stream_get_contents($pipes[2]);
    proc_close($p);
    return [$o, $e];
};
$core = fn(bool $header, bool $loaded, ?string $reason) => json_encode(['server' => $header, 'env' => $header, 'loaded' => $loaded, 'reason' => $reason, 'globals' => []]);
$body = '{"success":false,"status":403,"code":"forbidden"}';
$gae = ['GAE_SERVICE' => 'api'];
$enforce = ['CF_EDGE_MODE' => 'enforce', 'CF_EDGE_KEY_SHA256' => $H1];
foreach ([
    'off by default: not loaded, the header is untouched, nothing logged' => [$gae, $core(true, false, null), 0],
    'off by default with empty variables' => [$gae + ['CF_EDGE_MODE' => '', 'CF_EDGE_KEY_SHA256' => ''], $core(true, false, null), 0],
    'off by default in OPTIONS' => [$gae + ['REQUEST_METHOD' => 'OPTIONS'], '', 0],
    'local: skipped' => [$enforce, $core(true, true, null), 0],
    'local: skipped in OPTIONS' => [$enforce + ['REQUEST_METHOD' => 'OPTIONS'], '', 0],
    'Cloud Run: skipped' => [$enforce + ['K_SERVICE' => 'x', 'CF_EDGE_LOCAL_TEST' => '1'], $core(true, true, null), 0],
    'Cloud Functions: skipped' => [$enforce + ['FUNCTION_TARGET' => 'x', 'CF_EDGE_LOCAL_TEST' => '1'], $core(true, true, null), 0],
    'local, forced: 403' => [$enforce + ['CF_EDGE_LOCAL_TEST' => '1'], $body, 1],
    'App Engine, enforce: 403 before the framework' => [$gae + $enforce, $body, 1],
    'App Engine, enforce: 403 before OPTIONS' => [$gae + $enforce + ['REQUEST_METHOD' => 'OPTIONS'], $body, 1],
    'App Engine, enforce with the key' => [['HTTP_CF_EDGE_KEY' => $KEY] + $gae + $enforce, $core(false, true, 'edge-key'), 0],
    'App Engine, enforce from a cron' => [$gae + $enforce + ['HTTP_X_APPENGINE_CRON' => 'true'], $core(false, true, 'cron'), 0],
    'App Engine, enforce without a valid hash' => [$gae + ['CF_EDGE_MODE' => 'enforce', 'CF_EDGE_KEY_SHA256' => 'x'], $core(false, true, 'direct'), 1],
    'App Engine, log' => [$gae + ['CF_EDGE_MODE' => 'log', 'CF_EDGE_KEY_SHA256' => $H1], $core(false, true, 'direct-invalid-key'), 1],
    'App Engine, log in OPTIONS' => [$gae + ['CF_EDGE_MODE' => 'log', 'CF_EDGE_KEY_SHA256' => $H1, 'REQUEST_METHOD' => 'OPTIONS'], '', 1],
    'App Engine, off with a hash: the header is removed' => [$gae + ['CF_EDGE_MODE' => 'off', 'CF_EDGE_KEY_SHA256' => $H1], $core(false, true, 'direct-invalid-key'), 0],
] as $n => [$env, $expected, $lines]) {
    [$o, $e] = $dispatch($env, $guard);
    check("dispatcher, {$n}", [$expected, $lines], [$o, substr_count($e, "\n")]);
    check("dispatcher, {$n}: the key is in no output", false, str_contains($o.$e, 'never-shown'));
}
foreach (['missing file' => null, 'syntax error' => '<?php class {', 'file without the class' => '<?php ', 'the class throws' => '<?php class CoreEdgeGuard { static function dispatch() { throw new Exception("never-shown"); } }'] as $n => $code) {
    [$o, $e] = $dispatch($gae + $enforce, $code);
    check("dispatcher, {$n}: the request goes on without the key", $core(false, $n === 'the class throws', null), $o);
    check("dispatcher, {$n}: one log line", [1, 'CF_EDGE_ERROR', false], [substr_count($e, "\n"), json_decode($e, true)['message'] ?? null, str_contains($e, 'never-shown')]);
}
check('dispatcher, missing file and no variables: nothing happens', [$core(true, false, null), ''], $dispatch($gae, null));
//endregion

echo $failed ? "FAILED: {$failed} of {$total} checks\n" : "OK: {$total} checks\n";
if(in_array('--only', $argv, true) || $failed) exit($failed ? 1 : 0);

//region mutations, in parallel
$G = 'class/CoreEdgeGuard.php';
$D = 'dispatcher.php';
$mutations = [
    'any key is valid' => [$G, 'if(hash_equals($hash, $received))', 'if(true)'],
    'no key is valid' => [$G, 'if(hash_equals($hash, $received))', 'if(false)'],
    'only the first hash counts' => [$G, 'foreach (array_values($hashes) as', 'foreach (array_slice($hashes, 0, 1) as'],
    'the key is trimmed' => [$G, "hash('sha256', \$key)", "hash('sha256', trim(\$key))"],
    'no length limit' => [$G, ' || strlen($key) > self::MAX_KEY_LENGTH', ''],
    'an empty queue is valid' => [$G, "is_string(\$queue) && \$queue !== ''", 'is_string($queue)'],
    'no queue' => [$G, "is_string(\$queue) && \$queue !== ''", 'false'],
    'cron with any value' => [$G, "=== 'true') \$reason", '!== null) $reason'],
    'the internal path is enough' => [$G, "self::clientIP(\$server))) return false;", "self::clientIP(\$server)) && false) return false;"],
    'the internal IP is enough' => [$G, "return match (\$server['REQUEST_METHOD'] ?? '') {", "return true || match (\$server['REQUEST_METHOD'] ?? '') {"],
    'internal network too wide' => [$G, '/^0\.1\.0\.\d{1,3}$/D', '/^0\./'],
    'log blocks' => [$G, "'block' => \$config['mode'] === 'enforce'", "'block' => \$config['mode'] !== 'off'"],
    'enforce does not block' => [$G, "'block' => \$config['mode'] === 'enforce'", "'block' => false"],
    'enforce blocks the allowed' => [$G, "=== 'enforce' && !\$decision['allow']]", "=== 'enforce']"],
    'enforce without a hash blocks' => [$G, "'mode' => \$problem === null ? \$mode : 'off'", "'mode' => \$mode"],
    'the good hash of two is used' => [$G, 'if(!$well_formed) $valid = [];', ''],
    'hash of the empty string' => [$G, ' || $item === self::EMPTY_SHA256', ''],
    'the allowed is logged' => [$G, "!== 'off' && !\$decision['allow'])", "!== 'off')"],
    'a notice in each request' => [$G, 'if(time() - $last < self::NOTICE_SECONDS) return false;', ''],
    'the query is logged' => [$G, "\$path = substr(\$path, 0, strcspn(\$path, '?#'));\n        \$segments", '$segments'],
    'email not masked' => [$G, "str_contains(\$decoded, '@') || ", ''],
    'encoded email not masked' => [$G, '$decoded = rawurldecode($decoded);', ';'],
    'token not masked' => [$G, ' || strlen($segment) >= 40', ''],
    'the key is logged' => [$G, "'ip' => self::clientIP(\$server),", "'ip' => self::clientIP(\$server), 'k' => \$server['HTTP_CF_EDGE_KEY'] ?? '',"],
    'an exception blocks' => [$G, "'key' => 'unverified', 'block' => false", "'key' => 'unverified', 'block' => true"],
    'the message of the exception is logged' => [$G, "'reason' => get_class(\$e)", "'reason' => \$e->getMessage()"],
    'it acts everywhere' => [$G, 'if(!self::applies($_SERVER, getenv())) return;', ''],
    'forced in Cloud Run' => [$G, "!\$has('K_SERVICE') && ", ''],
    'forced in Cloud Functions' => [$G, "!\$has('FUNCTION_TARGET') && ", ''],
    'forced with any value' => [$G, "(\$env['CF_EDGE_LOCAL_TEST'] ?? '') === '1'", "isset(\$env['CF_EDGE_LOCAL_TEST'])"],
    'App Engine can be switched off with the local variable' => [$G, "if(\$has('GAE_SERVICE')) return true;", "if(\$has('GAE_SERVICE')) return (\$env['CF_EDGE_LOCAL_TEST'] ?? '1') === '1';"],
    'the header is not removed' => [$G, "unset(\$_SERVER['HTTP_CF_EDGE_KEY'], ", 'unset('],
    'the header is not removed from $_ENV' => [$G, ", \$_ENV['HTTP_CF_EDGE_KEY']", ''],
    'it does not stop' => [$G, "            exit;\n", ''],
    'dispatcher: loaded without variables' => [$D, "if(getenv('CF_EDGE_MODE') || getenv('CF_EDGE_KEY_SHA256')) {", 'if(true) {'],
    'dispatcher: never loaded' => [$D, "if(getenv('CF_EDGE_MODE') || getenv('CF_EDGE_KEY_SHA256')) {", 'if(false) {'],
    'dispatcher: nothing is caught' => [$D, 'catch (\Throwable)', 'catch (\DomainException)'],
    'dispatcher: a missing file prints a warning' => [$D, '@include_once', 'include_once'],
    'dispatcher: a failure leaves the header' => [$D, "        unset(\$_SERVER['HTTP_CF_EDGE_KEY'], \$_ENV['HTTP_CF_EDGE_KEY']);\n", ''],
    'dispatcher: after OPTIONS' => [$D, "if(getenv('CF_EDGE_MODE') || getenv('CF_EDGE_KEY_SHA256')) {", "if((\$_SERVER['REQUEST_METHOD']??'') !== 'OPTIONS' && getenv('CF_EDGE_MODE')) {"],
];
$procs = [];
$survivors = $i = 0;
foreach ($mutations as $name => [$file, $from, $to]) {
    $dir = "{$TMP}/mut".$i++;
    mkdir("{$dir}/class", 0777, true);
    foreach ([$G, $D] as $f) copy("{$SRC}/{$f}", "{$dir}/{$f}");
    $code = file_get_contents("{$dir}/{$file}");
    if(substr_count($code, $from) !== 1) { echo "  FAIL the mutation '{$name}' does not find its text exactly once\n"; $survivors++; continue; }
    file_put_contents("{$dir}/{$file}", str_replace($from, $to, $code));
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg("{$dir}/{$file}").' 2>&1', $lint, $rc);
    if($rc) { echo "  FAIL the mutation '{$name}' does not compile\n"; $survivors++; continue; }
    $p = proc_open([PHP_BINARY, __FILE__, '--only'], [1 => ['file', "{$dir}/out", 'w'], 2 => ['file', "{$dir}/err", 'w']], $pipes, null, ['EDGE_GUARD_TEST_SRC' => $dir] + getenv());
    $procs[$name] = [$p, "{$dir}/out"];
}
foreach ($procs as $name => [$p, $out]) {
    if(proc_close($p) === 0) { echo "  FAIL the mutation '{$name}' survives\n"; $survivors++; }
    // a fatal error is not a detection: a check has to fail
    elseif(!str_contains(file_get_contents($out), 'FAILED:')) { echo "  FAIL the mutation '{$name}' ends before the count\n"; $survivors++; }
}
echo $survivors ? "MUTATIONS: {$survivors} not detected of ".count($mutations)."\n" : 'OK: '.count($mutations)." mutations detected\n";
exit($survivors ? 1 : 0);
//endregion
