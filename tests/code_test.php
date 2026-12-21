<?php
/** Unit tests for the code tools' path rules and the OCMOD preview. No database. */
$lib = __DIR__ . '/../upload/system/library/opcmcp/';
require $lib . 'toolexception.php';
require $lib . 'ocmod.php';
require $lib . 'codefiles.php';

use OpcMcp\CodeFiles;
use OpcMcp\Ocmod;

$pass = 0;
$fail = 0;

function check($label, $ok) {
	global $pass, $fail;
	$ok ? $pass++ : $fail++;
	echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

function refused($fn) {
	try {
		$fn();
	} catch (\OpcMcp\ToolException $e) {
		return true;
	}

	return false;
}

$root = sys_get_temp_dir() . '/opcmcp_code_test_' . getmypid();
foreach (array('/catalog/controller', '/system/storage', '/secret') as $dir) {
	mkdir($root . $dir, 0777, true);
}
file_put_contents($root . '/catalog/controller/a.php', "<?php\n\$a = 1;\n");
file_put_contents($root . '/catalog/config.php', "<?php // secret\n");
file_put_contents($root . '/catalog/.env', "X=1\n");
file_put_contents($root . '/system/storage/s.php', "<?php\n");
file_put_contents($root . '/secret/x.php', "<?php\n");
symlink($root . '/secret/x.php', $root . '/catalog/link.php');

$files = new CodeFiles(array('catalog' => $root . '/catalog', 'system' => $root . '/system'), array($root . '/system/storage'));

check('reads a source file', strpos($files->read('catalog/controller/a.php'), '$a = 1') !== false);

foreach (array('catalog/config.php', 'catalog/.env', 'catalog/../secret/x.php', 'catalog/link.php', 'system/storage/s.php', 'image/x.php', '/etc/passwd', 'catalog//controller/a.php/..') as $path) {
	check('refuses ' . $path, refused(function () use ($files, $path) { $files->read($path); }));
}

$walked = array_keys(iterator_to_array($files->walk('catalog')));
check('walk hides config, hidden files and links', $walked === array('catalog/controller/a.php'));

foreach (array('admin/controller/marketplace/modification.php', 'admin/controller/common/login.php', 'system/startup.php', 'system/engine/loader.php', 'system/library/db.php', 'system/library/db/mysqli.php', 'system/library/cart/user.php', 'catalog/controller/extension/opc_mcp_tools/server.php', 'system/library/opcmcp/ocmod.php') as $path) {
	check('protected ' . $path, CodeFiles::isProtected($path));
}
foreach (array('catalog/controller/product/product.php', 'admin/controller/catalog/product.php', 'system/library/cart/cart.php') as $path) {
	check('modifiable ' . $path, !CodeFiles::isProtected($path));
}

function xml($operation, $code = 'opcmcp_t', $path = 'catalog/a.php', $extra = '') {
	return $extra . '<modification><name>T</name><code>' . $code . '</code><file path="' . $path . '">' . $operation . '</file></modification>';
}
function op($search, $add, $attrs = 'position="after"', $searchAttrs = '') {
	return "<operation><search $searchAttrs><![CDATA[$search]]></search><add $attrs><![CDATA[$add]]></add></operation>";
}
function run($source, $operation) {
	$meta = Ocmod::parse(xml($operation));
	list($out, $found) = Ocmod::operate($source, $meta['files'][0]['operations']->item(0));

	return $found ? $out : null;
}

check('after', run("a\nb\nc", op('b', 'X')) === "a\nb\nX\nc");
check('before', run("a\nb\nc", op('b', 'X', 'position="before"')) === "a\nX\nb\nc");
check('replace inside the line', run("a\nfoo b bar\nc", op('b b', 'X', 'position="replace"')) === "a\nfoo Xar\nc");
check('index picks one match', run("b\nb", op('b', 'X', 'position="replace"', 'index="1"')) === "b\nX");
check('regex', run("a1\na2", op('~a(\d)~', 'z$1', '', 'regex="true"')) === "z1\nz2");
check('missing search text is reported', run('a', op('zzz', 'X')) === null);
check('bad regex refused', refused(function () { run('a', op('~(~', 'X', '', 'regex="true"')); }));
check('code prefix required', refused(function () { Ocmod::parse(xml(op('a', 'b'), 'other')); }));
check('DOCTYPE refused', refused(function () { Ocmod::parse(xml(op('a', 'b'), 'opcmcp_t', 'catalog/a.php', '<!DOCTYPE modification [<!ENTITY x SYSTEM "file:///etc/passwd">]>')); }));
check('broken XML refused', refused(function () { Ocmod::parse('<modification>'); }));
check('PHP syntax error caught', Ocmod::lint('catalog/a.php', "<?php\n\$a = 1;\n", "<?php\n\$a = ;\n") !== '');
check('valid PHP passes', Ocmod::lint('catalog/a.php', "<?php\n\$a = 1;\n", "<?php\n\$a = 2;\n") === '');
check('glob paths match', Ocmod::pathMatches('catalog/controller/{a,b}/*.php', 'catalog/controller/b/x.php') && !Ocmod::pathMatches('catalog/*.php', 'catalog/x/y.php'));
$c = array('catalog/a.php' => "a\nb");
Ocmod::applyExisting(xml(op('a', 'X')), $c);
check('existing modification applied first', $c['catalog/a.php'] === "a\nX\nb");
check('diff', Ocmod::diff("a\nb\nc", "a\nb\nX\nc") === '+3: X');

exec('rm -rf ' . escapeshellarg($root));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
