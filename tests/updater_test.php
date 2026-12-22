<?php
/** Updater: signature, package contents, backup and rollback. No network, no database. */
$lib = dirname(__DIR__) . '/upload/system/library/opcmcp/';
require $lib . 'server.php';
require $lib . 'updater.php';

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label $detail\n"; } }

$tmp = sys_get_temp_dir() . '/opcmcp_updater_' . getmypid() . '/';
$roots = array('admin' => $tmp . 'admin/', 'catalog' => $tmp . 'catalog/', 'system' => $tmp . 'system/');
mkdir($roots['system'] . 'library/opcmcp', 0777, true);
mkdir($roots['admin'], 0777, true);
mkdir($roots['catalog'], 0777, true);
$server = $roots['system'] . 'library/opcmcp/server.php';
file_put_contents($server, "<?php // old\nconst VERSION = '1.0.0';");

$key = openssl_pkey_new(array('private_key_bits' => 2048));
$details = openssl_pkey_get_details($key);

function package(array $files) {
	$path = tempnam(sys_get_temp_dir(), 'pkg');
	$zip = new ZipArchive();
	$zip->open($path, ZipArchive::OVERWRITE);
	foreach ($files as $name => $content) { $zip->addFromString($name, $content); }
	$zip->close();
	return file_get_contents($path);
}

function attempt($files, $version = '2.0.0', $tamper = false, $current = '1.0.0') {
	global $key, $details, $roots, $tmp;
	$zip = package($files);
	openssl_sign($zip, $signature, $key, OPENSSL_ALGO_SHA256);
	if ($tamper) { $zip .= 'x'; }
	$prefix = 'https://github.com/haitruonginfotech/opc-mcp-tools/releases/download/v' . $version . '/';
	$name = 'opc-mcp-tools-' . $version . '.ocmod.zip';
	$api = json_encode(array('tag_name' => 'v' . $version, 'assets' => array(
		array('name' => $name, 'browser_download_url' => $prefix . $name),
		array('name' => $name . '.sig', 'browser_download_url' => $prefix . $name . '.sig'),
	)));
	$updater = new OpcMcp\Updater($roots, $tmp . 'backup', $details['key'], function ($url) use ($api, $zip, $signature) {
		if (substr($url, -4) === '.sig') { return base64_encode($signature); }
		return substr($url, -4) === '.zip' ? $zip : $api;
	});
	try { return array($updater->apply($updater->latest(), $current), $updater); } catch (RuntimeException $e) { return array('error: ' . $e->getMessage(), $updater); }
}

$good = array(
	'upload/system/library/opcmcp/server.php' => "<?php // new\nconst VERSION = '2.0.0';",
	'upload/system/library/opcmcp/added.php'  => '<?php',
);
$old = file_get_contents($server);

echo "Updater\n";
list($r) = attempt($good, '2.0.0', true);
check('tampered package refused', strpos($r, 'Signature') !== false && file_get_contents($server) === $old, $r);
list($r) = attempt($good + array('upload/config.php' => 'x'));
check('file outside the module refused', strpos($r, 'Unexpected file') !== false && !is_file($tmp . 'config.php'), $r);
list($r) = attempt($good + array('upload/system/library/opcmcp/../evil.php' => 'x'));
check('path traversal refused', strpos($r, 'Unexpected file') !== false, $r);
list($r) = attempt($good, '2.0.1');
check('version mismatch refused', strpos($r, 'version does not match') !== false && file_get_contents($server) === $old, $r);
list($r) = attempt($good, '2.0.0', false, '2.0.0');
check('no reinstall or downgrade', strpos($r, 'up to date') !== false, $r);
list($r, $updater) = attempt($good);
check('signed update installs', $r === '2.0.0' && strpos(file_get_contents($server), '// new') !== false && is_file($roots['system'] . 'library/opcmcp/added.php'), $r);
check('rollback restores old files and removes added ones', $updater->rollback() === '1.0.0' && file_get_contents($server) === $old && !is_file($roots['system'] . 'library/opcmcp/added.php'));
check('nothing left to roll back', $updater->lastBackup() === null);

// release by version, changelog parsing, rollback to an older release
$md = "# Changelog\n\n## 1.4.1 - 2026-12-22\n- File monitor: **Copy** buttons.\n- See [docs](https://x.y/z) now\n\n## 1.4.0 - 2026-12-21\n- Audit menu.\n";
$n = OpcMcp\Updater::parseChangelog($md);
check('changelog parsed per version', isset($n['1.4.1'], $n['1.4.0']) && $n['1.4.0'] === '- Audit menu.');
check('markdown stripped from notes', $n['1.4.1'] === "- File monitor: Copy buttons.\n- See docs now");
$up = new OpcMcp\Updater($roots, $tmp . 'backup', $details['key'], function ($url) { return strpos($url, 'tags/v') !== false ? json_encode(array('tag_name' => 'v1.0.0', 'assets' => array())) : ''; });
check('release by version', $up->release('1.0.0')['version'] === '1.0.0');
try { $up->release('1.0.0/../x'); $bad = false; } catch (RuntimeException $e) { $bad = true; }
check('bad version refused', $bad);

// installed 2.0.0 (with added.php); roll back to 1.5.0, which has no added.php
file_put_contents($server, "<?php // two\nconst VERSION = '2.0.0';");
file_put_contents($roots['system'] . 'library/opcmcp/added.php', '<?php // added by 2.0.0');
file_put_contents($roots['system'] . 'library/opcmcp/release-public.pem', 'pem');
$older = array('upload/system/library/opcmcp/server.php' => "<?php // one-five\nconst VERSION = '1.5.0';", 'upload/system/library/opcmcp/release-public.pem' => 'pem');
$zip = package($older);
openssl_sign($zip, $sig, $key, OPENSSL_ALGO_SHA256);
$pre = 'https://github.com/haitruonginfotech/opc-mcp-tools/releases/download/v1.5.0/';
$api = json_encode(array('tag_name' => 'v1.5.0', 'assets' => array(array('name' => 'opc-mcp-tools-1.5.0.ocmod.zip', 'browser_download_url' => $pre . 'opc-mcp-tools-1.5.0.ocmod.zip'), array('name' => 'opc-mcp-tools-1.5.0.ocmod.zip.sig', 'browser_download_url' => $pre . 'opc-mcp-tools-1.5.0.ocmod.zip.sig'))));
$up = new OpcMcp\Updater($roots, $tmp . 'backup2', $details['key'], function ($url) use ($api, $zip, $sig) { if (substr($url, -4) === '.sig') { return base64_encode($sig); } return substr($url, -4) === '.zip' ? $zip : $api; });
$rel = $up->release('1.5.0');
try { $up->apply($rel, '2.0.0'); $r = 'installed'; } catch (RuntimeException $e) { $r = $e->getMessage(); }
check('plain update still refuses an older version', strpos($r, 'up to date') !== false, $r);
try { $up->apply($rel, '1.5.0', true); $r = 'installed'; } catch (RuntimeException $e) { $r = $e->getMessage(); }
check('same version refused', strpos($r, 'already installed') !== false, $r);
check('rollback to an older release installs it', $up->apply($rel, '2.0.0', true) === '1.5.0' && strpos(file_get_contents($server), 'one-five') !== false);
check('files only newer versions had are removed', !is_file($roots['system'] . 'library/opcmcp/added.php'));
check('public key is never removed', is_file($roots['system'] . 'library/opcmcp/release-public.pem'));
check('the backup can undo the rollback', $up->rollback() === '2.0.0' && strpos(file_get_contents($server), '// two') !== false && is_file($roots['system'] . 'library/opcmcp/added.php'));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
