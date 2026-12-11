<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /php/classes/Core7/CoreCache, /cloud-development/frameworks/php
//   Activities: 5348689094901760
/**
 * Isolated tests of the cache space of a name, since 8.5.35: CoreCache::setNameSpace() keeps the digits.
 *
 * Contract under test: two names that differ only in their digits get two spaces, so an entry of one is never read,
 * listed nor deleted from the other; a name without digits keeps the space it had until 8.5.34 (its cache is not lost);
 * setSpaceName() is the same; an empty name changes nothing.
 *
 * Self-contained: a file cache in a temporary folder. No network, no Redis, no vendor/.
 *
 * Run from the repository root:
 *   php tests/CoreCacheNameSpaceDigits.php
 * Exit code 0 when every check passes, 1 otherwise.
 */
foreach (['GAE_SERVICE','K_SERVICE','FUNCTION_TARGET','REDIS_HOST','REDIS_PORT','GOOGLE_APPLICATION_CREDENTIALS','PROJECT_ID'] as $v) { putenv($v); unset($_SERVER[$v]); }
$tmp = sys_get_temp_dir().'/cf-cache-namespace-test-'.getmypid();
@mkdir($tmp.'/cache',0700,true);
ini_set('session.save_path',$tmp);
$_SERVER['HTTP_HOST'] = 'localhost';
ob_start();
include_once __DIR__.'/../src/Core7.php';
$core = new Core7($tmp);
ob_end_clean();

$total = 0; $failed = 0;
$ok = function (bool $cond, string $msg) use (&$total, &$failed) { $total++; if (!$cond) $failed++; echo ($cond ? '  ok   ' : '  FAIL ').$msg."\n"; };

$cache = new CoreCache($core,'namespace-test',$tmp.'/cache',false);
$space = function (string $name) use ($cache) { $cache->setNameSpace($name); return $cache->spacename; };
// the rule until 8.5.34
$before = fn(string $name) => preg_replace('/[^A-z_-]/', '_', 'CloudFrameWork_'.$cache->type.'_'.trim($name));

//region SPACES
$ok($space('cliente1') !== $space('cliente2'), 'A1: cliente1 and cliente2 have different spaces');
$ok($space('t2o') !== $space('t_o'), 'A2: t2o and t_o have different spaces');
$ok($space('directory-console_cliente1') !== $space('directory-console_cliente2'), 'A3: also behind a prefix');
$ok(str_ends_with($space('t2o'),'_t2o'), 'A4: the digits are in the space');
foreach (['cloudframework','cloudframework_dev','indra-mobility','CF_DATASTORE','all_spacenames','api.cloudframework.io'] as $name)
    $ok($space($name) === $before($name), "B: [$name] keeps the space it had until 8.5.34");
$ok($space('a b.c/d') === 'CloudFrameWork_'.$cache->type.'_a_b_c_d', 'C1: any other character is still replaced');
$kept = $space('cliente1'); $cache->setNameSpace('');
$ok($cache->spacename === $kept, 'C2: an empty name changes nothing');
$cache->setSpaceName('cliente2');
$ok($cache->spacename === $space('cliente2') && $cache->spacename !== $kept, 'C3: setSpaceName is the same');
//endregion

//region ENTRIES
$cache->setNameSpace('cliente1'); $cache->set('secret','of cliente1');
$cache->setNameSpace('cliente2');
$ok($cache->get('secret') === null, 'D1: cliente2 does not read the entry of cliente1');
$cache->set('secret','of cliente2');
$cache->setNameSpace('cliente1');
$ok($cache->get('secret') === 'of cliente1', 'D2: cliente2 does not overwrite the entry of cliente1');
$cache->setNameSpace('cliente2'); $cache->delete('secret');
$cache->setNameSpace('cliente1');
$ok($cache->get('secret') === 'of cliente1', 'D3: cliente2 does not delete the entry of cliente1');
//endregion

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
echo $failed ? "FAILED: $failed of $total\n" : "OK: $total checks\n";
exit($failed ? 1 : 0);
