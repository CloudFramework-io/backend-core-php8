<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 6082049928855552
/**
 * Isolated tests of how DataStore reads integer and float properties, since 8.5.34. A null stored in a field whose
 * validation declares allownull is read as null; a null in a field without allownull, and every other value, keeps
 * the historical cast (intval / floatval), so 0 stays 0 and a stored null without the marker still reads as 0.
 * An absent property is never added to the row.
 *
 * Self-contained: no external network, no Datastore, no vendor/ autoload and no config.json of an application.
 * transformResult() is exercised with fake entities that only offer get(), cursor() and key()->path().
 * Every value is synthetic (SYNTH_*).
 *
 * Run from the repository root:
 *   php tests/DataStoreNumericNull.php
 * Point it to another src/ (e.g. an older version, to see the suite fail) with:
 *   CF_TEST_SRC=/path/to/src php tests/DataStoreNumericNull.php
 * Exit code 0 when every check passes, 1 otherwise.
 */

//region ENVIRONMENT
$src = rtrim(getenv('CF_TEST_SRC') ?: __DIR__.'/../src', '/');
if (!function_exists('__warning_handler_datastore')) { function __warning_handler_datastore() { return true; } }
include_once $src.'/class/DataStore.php';
//endregion

//region HELPERS
$checks = 0; $failures = 0;
function check(string $label, $expected, $actual): void {
    global $checks, $failures;
    $checks++;
    if ($expected === $actual) { echo "  ok   {$label}\n"; return; }
    $failures++;
    echo "  FAIL {$label}: expected ".var_export($expected,true).", got ".var_export($actual,true)."\n";
}

/** A fake Datastore entity with the three methods transformResult() uses. */
function fakeEntity(array $props, string $keyName) {
    return new class($props, $keyName) {
        private $props; private $keyName;
        function __construct(array $props, string $keyName) { $this->props = $props; $this->keyName = $keyName; }
        function get() { return $this->props; }
        function cursor() { return null; }
        function key() { $n = $this->keyName; return new class($n) { private $n; function __construct($n) { $this->n = $n; } function path() { return [['name' => $this->n]]; } }; }
    };
}

/** A DataStore without constructor (no client, no core) and the given model, read through transformResult(). */
function readRows(array $model, array $entities): array {
    $ds = (new ReflectionClass('DataStore'))->newInstanceWithoutConstructor();
    $load = Closure::bind(function ($model) { return $this->loadSchema('SYNTH_Entity', $model); }, $ds, 'DataStore');
    $load($model);
    $transform = Closure::bind(function (&$result) { return $this->transformResult($result); }, $ds, 'DataStore');
    return $transform($entities);
}
//endregion

if (!method_exists('DataStore', 'allowsNull')) { $checks++; $failures++; echo "  FAIL DataStore::allowsNull and readNumericValue do not exist in this src\n"; } else {
echo "DataStore::allowsNull\n";
check('allownull alone', true, DataStore::allowsNull('allownull'));
check('allowNull among other rules', true, DataStore::allowsNull('float|allowNull|defaultvalue:null|description:SYNTH'));
check('index|allownull', true, DataStore::allowsNull('index|allownull'));
check('ALLOWNULL upper case', true, DataStore::allowsNull('index|ALLOWNULL'));
check('null validation', false, DataStore::allowsNull(null));
check('empty validation', false, DataStore::allowsNull(''));
check('index only', false, DataStore::allowsNull('index'));
check('allownull inside another word', false, DataStore::allowsNull('index|notallownullable'));
check('allownull inside a description', false, DataStore::allowsNull('index|description:SYNTH allownull text'));

echo "DataStore::readNumericValue\n";
check('float null with allownull -> null', null, DataStore::readNumericValue(null, 'float', 'allownull'));
check('integer null with allownull -> null', null, DataStore::readNumericValue(null, 'integer', 'index|allowNull'));
check('float null without allownull -> 0.0', 0.0, DataStore::readNumericValue(null, 'float', 'index'));
check('integer null without allownull -> 0', 0, DataStore::readNumericValue(null, 'integer', null));
check('float 0 with allownull -> 0.0', 0.0, DataStore::readNumericValue(0, 'float', 'allownull'));
check('integer 0 with allownull -> 0', 0, DataStore::readNumericValue(0, 'integer', 'allownull'));
check('float 2.5 with allownull -> 2.5', 2.5, DataStore::readNumericValue(2.5, 'float', 'allownull'));
check('integer 7 without allownull -> 7', 7, DataStore::readNumericValue(7, 'integer', ''));
check('float "3.25" -> 3.25', 3.25, DataStore::readNumericValue('3.25', 'float', 'allownull'));
check('empty string with allownull keeps the cast -> 0.0', 0.0, DataStore::readNumericValue('', 'float', 'allownull'));
}

echo "DataStore::transformResult (fake entities)\n";
$model = ['model' => [
    'SYNTH_DaysNull'  => ['float',   'float|allowNull|defaultvalue:null'],
    'SYNTH_CountNull' => ['integer', 'index|allownull'],
    'SYNTH_Legacy'    => ['float',   'index'],
    'SYNTH_LegacyInt' => ['integer', ''],
    'SYNTH_Title'     => ['string',  'index'],
]];
$rows = readRows($model, [
    fakeEntity(['SYNTH_DaysNull' => null, 'SYNTH_CountNull' => null, 'SYNTH_Legacy' => null, 'SYNTH_LegacyInt' => null, 'SYNTH_Title' => 'SYNTH_A'], 'SYNTH_K1'),
    fakeEntity(['SYNTH_DaysNull' => 0.0, 'SYNTH_CountNull' => 0, 'SYNTH_Legacy' => 1.5, 'SYNTH_LegacyInt' => 3], 'SYNTH_K2'),
    fakeEntity(['SYNTH_Title' => 'SYNTH_C'], 'SYNTH_K3'),
]);
check('three rows', 3, count($rows));
check('row 1 float null with allownull -> null', null, (array_key_exists('SYNTH_DaysNull', $rows[0]) ? $rows[0]['SYNTH_DaysNull'] : 'missing'));
check('row 1 integer null with allownull -> null', null, (array_key_exists('SYNTH_CountNull', $rows[0]) ? $rows[0]['SYNTH_CountNull'] : 'missing'));
check('row 1 float null without allownull -> 0.0', 0.0, $rows[0]['SYNTH_Legacy']);
check('row 1 integer null without allownull -> 0', 0, $rows[0]['SYNTH_LegacyInt']);
check('row 1 key present in the row', true, array_key_exists('SYNTH_DaysNull', $rows[0]));
check('row 2 float 0 with allownull -> 0.0', 0.0, $rows[1]['SYNTH_DaysNull']);
check('row 2 integer 0 with allownull -> 0', 0, $rows[1]['SYNTH_CountNull']);
check('row 2 float 1.5 -> 1.5', 1.5, $rows[1]['SYNTH_Legacy']);
check('row 2 integer 3 -> 3', 3, $rows[1]['SYNTH_LegacyInt']);
check('row 3 absent float is not added', false, array_key_exists('SYNTH_DaysNull', $rows[2]));
check('row 3 absent integer is not added', false, array_key_exists('SYNTH_LegacyInt', $rows[2]));
check('row 3 KeyName', 'SYNTH_K3', $rows[2]['KeyName']);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures ? 1 : 0);
