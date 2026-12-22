<?php
/**
 * OPC MCP Tools file and database monitor. COMMAND LINE ONLY (cron).
 *
 *   php system/library/opcmcp/monitor.php baseline          remember every file as it is now (run on a clean site)
 *   php system/library/opcmcp/monitor.php check             compare files with the baseline
 *   php system/library/opcmcp/monitor.php dbcheck           run the database checks of the Audit page
 *   php system/library/opcmcp/monitor.php run               check + dbcheck, e-mail only when the result changed
 *
 * Options: --mail=you@example.com  --since="2 days"  --state=/path/outside/webroot  --allow=host1,host2  --quiet
 * Exit code: 0 clean, 2 findings, 1 error. Over HTTP this file answers 404 and does nothing.
 */
namespace OpcMcp\Monitor;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once __DIR__ . '/audit.php';

const EXEC_EXT = 'php,phtml,php3,php4,php5,php7,php8,phar,pht,phps,inc,cgi,pl,py,sh,jsp,asp,aspx,exe';
const DATA_DIRS = 'image,system/storage/upload,system/storage/download,system/storage/cache,system/storage/logs,system/storage/session';
const SKIP_DIRS = 'system/storage/cache,system/storage/logs,system/storage/session,system/storage/vendor,.git,node_modules,image/cache';
const IOC = '/(eval\s*\(\s*(base64_decode|gzinflate|gzuncompress|str_rot13)|(assert|preg_replace)\s*\(.{0,40}\/e|base64_decode\s*\(\s*[\'"][A-Za-z0-9+\/=]{200,}|(system|shell_exec|passthru|popen|proc_open)\s*\(\s*\$_(GET|POST|REQUEST|COOKIE)|\$_(GET|POST|REQUEST|COOKIE)\s*\[[^\]]*\]\s*\(|FilesMan|c99shell|r57shell|WSO\s*\d|gzinflate\s*\(\s*base64_decode)/i';
const WEB_IOC = '/(<\s*script[^>]+src\s*=\s*[\'"]?(https?:)?\/\/(?!{hosts})[^\'"> ]+|document\.write\s*\(\s*unescape|String\.fromCharCode\s*\(\s*\d+\s*,\s*\d+|atob\s*\(\s*[\'"][A-Za-z0-9+\/=]{80,})/i';

function opts(array $argv) {
	$o = array('cmd' => isset($argv[1]) && $argv[1][0] !== '-' ? $argv[1] : 'help');

	foreach ($argv as $a) {
		if (strpos($a, '--') === 0) {
			$kv = explode('=', substr($a, 2), 2);
			$o[$kv[0]] = isset($kv[1]) ? $kv[1] : true;
		}
	}

	return $o;
}

function fail($msg) {
	fwrite(STDERR, $msg . "\n");
	exit(1);
}

function root() {
	return str_replace('\\', '/', dirname(__DIR__, 3));
}

function config($root) {
	$file = $root . '/config.php';

	if (!is_file($file)) {
		fail('config.php not found in ' . $root);
	}

	$text = file_get_contents($file);
	$c = array();

	foreach (array('DB_HOSTNAME', 'DB_USERNAME', 'DB_PASSWORD', 'DB_DATABASE', 'DB_PORT', 'DB_PREFIX', 'DIR_STORAGE', 'HTTPS_SERVER', 'HTTP_SERVER') as $k) {
		if (preg_match('/define\(\s*[\'"]' . $k . '[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/', $text, $m)) {
			$c[$k] = $m[1];
		}
	}

	return $c;
}

function stateDir($o, $c, $root) {
	$dir = isset($o['state']) && $o['state'] !== true ? (string)$o['state'] : (isset($c['DIR_STORAGE']) ? rtrim($c['DIR_STORAGE'], '/\\') . '/opc_mcp_monitor' : $root . '/system/storage/opc_mcp_monitor');

	if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
		fail('Cannot create the state folder ' . $dir . ' (use --state=)');
	}

	return $dir;
}

function inList($rel, $list) {
	foreach (explode(',', $list) as $d) {
		if ($rel === $d || strpos($rel, $d . '/') === 0) {
			return true;
		}
	}

	return false;
}

/** @return array rel path => array(sha1, size, mtime) */
function inventory($root) {
	$out = array();
	$it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), function ($f) use ($root) {
		$rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($root)), '/');

		return !($f->isDir() && inList($rel, SKIP_DIRS));
	}));

	foreach ($it as $f) {
		if (!$f->isFile() || $f->isLink()) {
			continue;
		}

		$rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($root)), '/');
		$ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
		$exec = in_array($ext, explode(',', EXEC_EXT), true);

		// Hash code and config files everywhere; in data folders hash everything so new files show up.
		if ($exec || in_array($ext, array('js', 'htaccess', 'ini', 'twig', 'tpl', 'html', 'htm'), true) || basename($rel) === '.htaccess' || inList($rel, DATA_DIRS)) {
			$out[$rel] = array('sha1' => @sha1_file($f->getPathname()), 'size' => $f->getSize(), 'mtime' => $f->getMTime());
		}
	}

	ksort($out);

	return $out;
}

function allowedHosts($o, $c) {
	$hosts = array('google.com', 'googletagmanager.com', 'google-analytics.com', 'gstatic.com', 'googleapis.com', 'youtube.com', 'facebook.net', 'facebook.com', 'paypal.com', 'paypalobjects.com', 'jsdelivr.net', 'cdnjs.cloudflare.com');

	foreach (array('HTTPS_SERVER', 'HTTP_SERVER') as $k) {
		if (!empty($c[$k])) {
			$h = parse_url($c[$k], PHP_URL_HOST);

			if ($h) {
				$hosts[] = $h;
			}
		}
	}

	if (!empty($o['allow']) && $o['allow'] !== true) {
		foreach (explode(',', $o['allow']) as $h) {
			$h = trim($h);

			if ($h !== '') {
				$hosts[] = $h;
			}
		}
	}

	return array_unique($hosts);
}

function scanFile($abs, $rel, $hostsRe) {
	$hits = array();

	// these two files hold the detection patterns themselves
	if (preg_match('#^system/library/opcmcp/(monitor|audit)\.php$#', $rel) || filesize($abs) > 2000000) {
		return $hits;
	}

	$text = @file_get_contents($abs);

	if ($text === false) {
		return $hits;
	}

	if (preg_match(IOC, $text, $m)) {
		$hits[] = 'code pattern: ' . substr(preg_replace('/\s+/', ' ', $m[0]), 0, 60);
	}

	$ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

	if (in_array($ext, array('js', 'html', 'htm', 'twig', 'tpl', 'php'), true) && preg_match(str_replace('{hosts}', $hostsRe, WEB_IOC), $text, $m)) {
		$hits[] = 'web pattern: ' . substr(preg_replace('/\s+/', ' ', $m[0]), 0, 60);
	}

	return $hits;
}

function checkFiles($root, $state, $o, $c) {
	$file = $state . '/baseline.json';

	if (!is_file($file)) {
		fail('No baseline yet. Run "baseline" on a clean site first.');
	}

	$base = json_decode(file_get_contents($file), true);
	$now = inventory($root);
	$hostsRe = implode('|', array_map(function ($h) { return preg_quote($h, '/'); }, allowedHosts($o, $c)));
	$f = array();

	foreach ($now as $rel => $i) {
		$isNew = !isset($base['files'][$rel]);

		if (!$isNew && $base['files'][$rel]['sha1'] === $i['sha1']) {
			continue;
		}

		$ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
		$exec = in_array($ext, explode(',', EXEC_EXT), true);
		$data = inList($rel, DATA_DIRS);
		$hits = $exec || $ext === 'js' || $ext === 'html' ? scanFile($root . '/' . $rel, $rel, $hostsRe) : array();
		$sev = 'LOW';

		if ($hits || ($exec && $data) || basename($rel) === '.htaccess') {
			$sev = 'HIGH';
		} elseif ($exec) {
			$sev = 'MEDIUM';
		}

		if (!$isNew && !$exec && !$hits && $ext !== 'js') {
			continue; // changed non-code file in a data folder: too noisy
		}

		$f[] = array($sev, $isNew ? 'FILE_NEW' : 'FILE_CHANGED', $rel, date('Y-m-d H:i:s', $i['mtime']) . ' ' . $i['size'] . ' bytes' . ($hits ? ' | ' . implode('; ', $hits) : ''));
	}

	foreach ($base['files'] as $rel => $i) {
		if (!isset($now[$rel]) && in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), explode(',', EXEC_EXT), true)) {
			$f[] = array('LOW', 'FILE_REMOVED', $rel, 'was in the baseline');
		}
	}

	usort($f, function ($a, $b) { $w = array('HIGH' => 0, 'MEDIUM' => 1, 'LOW' => 2); return $w[$a[0]] - $w[$b[0]]; });

	return array(array_slice($f, 0, 300), count($now), $base['time']);
}

function dbCheck($c, $since) {
	if (!isset($c['DB_DATABASE'])) {
		fail('Database settings not found in config.php');
	}

	mysqli_report(MYSQLI_REPORT_OFF);
	$m = @new \mysqli($c['DB_HOSTNAME'], $c['DB_USERNAME'], isset($c['DB_PASSWORD']) ? $c['DB_PASSWORD'] : '', $c['DB_DATABASE'], isset($c['DB_PORT']) && $c['DB_PORT'] !== '' ? (int)$c['DB_PORT'] : 3306);

	if ($m->connect_errno) {
		fail('Database connection failed: ' . $m->connect_error);
	}

	$m->set_charset('utf8');
	$q = function ($sql) use ($m) {
		$r = $m->query($sql);

		if ($r === false) {
			throw new \Exception($m->error);
		}

		return is_object($r) ? $r->fetch_all(MYSQLI_ASSOC) : array();
	};

	$p = isset($c['DB_PREFIX']) ? $c['DB_PREFIX'] : '';
	$days = preg_match('/^(\d+)\s*(day|hour)s?$/', (string)$since, $mm) ? (int)$mm[1] : 1;
	$unit = isset($mm[2]) ? strtoupper($mm[2]) : 'DAY';
	$from = $q("SELECT DATE_FORMAT(NOW() - INTERVAL " . $days . " " . $unit . ", '%Y-%m-%d %H:%i:%s') AS s")[0]['s'];
	$res = \OpcMcp\Audit::findings($q, $p, $from);

	return $res[0];
}

function render(array $findings, $title) {
	$lines = array('== ' . $title . ' (' . count($findings) . ' findings) ==');

	foreach ($findings as $x) {
		$lines[] = sprintf('[%s] %s %s  %s', $x[0], $x[1], $x[2], $x[3]);
	}

	return implode("\n", $lines) . "\n";
}

$o = opts($argv);
$root = root();
$c = config($root);

if ($o['cmd'] === 'help') {
	echo "Usage: php monitor.php baseline|check|dbcheck|run [--mail=addr] [--since=\"2 days\"] [--state=dir] [--allow=host,host] [--quiet]\n";
	exit(0);
}

$state = stateDir($o, $c, $root);
$report = '';
$all = array();

if ($o['cmd'] === 'baseline') {
	$inv = inventory($root);
	file_put_contents($state . '/baseline.json', json_encode(array('time' => date('Y-m-d H:i:s'), 'files' => $inv)), LOCK_EX);
	echo count($inv) . " files recorded in " . $state . "/baseline.json\n";
	exit(0);
}

if ($o['cmd'] === 'check' || $o['cmd'] === 'run') {
	list($files, $count, $when) = checkFiles($root, $state, $o, $c);
	$all = array_merge($all, $files);
	$report .= render($files, 'Files vs baseline of ' . $when . ', ' . $count . ' files');
}

if ($o['cmd'] === 'dbcheck' || $o['cmd'] === 'run') {
	$db = dbCheck($c, isset($o['since']) && $o['since'] !== true ? $o['since'] : '1 day');
	$all = array_merge($all, $db);
	$report .= render($db, 'Database and admin audit');
}

if (!in_array($o['cmd'], array('check', 'dbcheck', 'run'), true)) {
	fail('Unknown command. Use baseline, check, dbcheck or run.');
}

file_put_contents($state . '/last_report.json', json_encode(array('time' => date('Y-m-d H:i:s'), 'command' => $o['cmd'], 'count' => count($all), 'findings' => array_map(function ($x) { return array('severity' => strtolower($x[0]), 'code' => $x[1], 'subject' => $x[2], 'detail' => $x[3]); }, array_slice($all, 0, 200))), JSON_PRETTY_PRINT), LOCK_EX);

if (empty($o['quiet'])) {
	echo $report;
}

$sig = sha1(json_encode(array_map(function ($x) { return array($x[1], $x[2]); }, $all)));
$last = is_file($state . '/last.sig') ? trim(file_get_contents($state . '/last.sig')) : '';

if ($o['cmd'] === 'run') {
	file_put_contents($state . '/last.sig', $sig, LOCK_EX);
	// heartbeat: the admin page reads this to tell whether cron is really running
	file_put_contents($state . '/last_run.json', json_encode(array('time' => date('Y-m-d H:i:s'), 'count' => count($all), 'php' => PHP_VERSION, 'mail' => !empty($o['mail']) && $o['mail'] !== true)), LOCK_EX);

	if ($all && $sig !== $last && !empty($o['mail']) && $o['mail'] !== true) {
		@mail((string)$o['mail'], 'OPC MCP Tools monitor: ' . count($all) . ' findings on ' . (isset($c['HTTPS_SERVER']) ? parse_url($c['HTTPS_SERVER'], PHP_URL_HOST) : gethostname()), $report);
	}
}

exit($all ? 2 : 0);
