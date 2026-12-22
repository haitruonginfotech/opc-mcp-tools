<?php
/** Audit library against a real MySQL/MariaDB database: tables, triggers, actor tag, findings. */
require __DIR__ . '/../upload/system/library/opcmcp/audit.php';

use OpcMcp\Audit;

$pass = 0;
$fail = 0;

function check($label, $ok) {
	global $pass, $fail;
	$ok ? $pass++ : $fail++;
	echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

$m = new mysqli(getenv('MCP_DB_HOST'), getenv('MCP_DB_USER'), getenv('MCP_DB_PASS') === false ? '' : getenv('MCP_DB_PASS'), getenv('MCP_DB_NAME'));
$m->set_charset('utf8');
$p = defined('DB_PREFIX') ? DB_PREFIX : '';
$m->query("CREATE TABLE IF NOT EXISTS `{$p}event` (`event_id` int AUTO_INCREMENT PRIMARY KEY, `code` varchar(64), `trigger` text, `action` text, `status` tinyint, `sort_order` int DEFAULT 0)");
$m->query("CREATE TABLE IF NOT EXISTS `{$p}user` (`user_id` int AUTO_INCREMENT PRIMARY KEY, `user_group_id` int, `username` varchar(20), `password` varchar(255), `salt` varchar(9), `firstname` varchar(32), `lastname` varchar(32), `email` varchar(96), `image` varchar(255), `code` varchar(40), `ip` varchar(40), `status` tinyint, `date_added` datetime)");

$q = function ($sql) use ($m) {
	$r = $m->query($sql);

	if ($r === false) {
		throw new Exception($m->error);
	}

	return is_object($r) ? $r->fetch_all(MYSQLI_ASSOC) : array();
};

$db = new class($q) {
	private $q;
	public function __construct($q) { $this->q = $q; }
	public function query($sql) {
		$rows = ($this->q)($sql);
		$o = new stdClass();
		$o->rows = $rows;
		$o->row = $rows ? $rows[0] : array();
		$o->num_rows = count($rows);
		return $o;
	}
	public function escape($v) { return addslashes($v); }
	public function countAffected() { return 0; }
};

check('47 hook definitions', count(Audit::eventDefs()) === 47);
check('39 trigger names for all tables', count(Audit::triggerNames()) === 39);
check('14 watched tables', count(Audit::watchedTables()) === 14);

$registry = new class($db) {
	private $d;
	public function __construct($d) { $this->d = $d; }
	public function get($k) { return $k === 'db' ? $this->d : null; }
};
if (!defined('DB_PREFIX')) { define('DB_PREFIX', $p); }

$a = new Audit($registry);
$a->installTables();
check('tables created', $a->tablesExist());

$a->addEvents();
check('hooks added', $a->activeEvents() === 47);
$a->addEvents();
check('hooks not duplicated', $a->activeEvents() === 47);
$a->removeEvents();
check('hooks removed', $a->activeEvents() === 0);

$res = $a->installTriggers();
$have = array_column($q("SELECT TRIGGER_NAME n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'opcaud\\_%'"), 'n');
check('triggers installed (' . count($have) . ')', count($have) > 0 && !empty($res['ok']));

$m->query("INSERT INTO `{$p}user` (user_group_id,username,password,salt,firstname,lastname,email,image,code,ip,status,date_added) VALUES (1,'evil','x','x','a','b','e@x.y','','','',1,NOW())");
$row = $q("SELECT * FROM `{$p}opc_mcp_tools_audit_db` WHERE tbl='user' ORDER BY id DESC LIMIT 1");
check('direct insert recorded with empty actor', $row && $row[0]['actor'] === '' && strpos($row[0]['detail'], 'evil') === 0);

$m->query("SET @opcmcp_actor = 'mcp:key#1 test'");
$m->query("UPDATE `{$p}user` SET status = 0 WHERE username = 'evil'");
$row = $q("SELECT * FROM `{$p}opc_mcp_tools_audit_db` WHERE tbl='user' AND action='UPDATE' ORDER BY id DESC LIMIT 1");
check('actor tag stored', $row && $row[0]['actor'] === 'mcp:key#1 test');
$m->query("SET @opcmcp_actor = NULL");

$m->query("UPDATE `{$p}user` SET status = 0 WHERE username = 'evil'");
$n = (int)$q("SELECT COUNT(*) n FROM `{$p}opc_mcp_tools_audit_db` WHERE action='UPDATE'")[0]['n'];
check('unchanged UPDATE not recorded', $n === 1);

$m->query("INSERT INTO `{$p}setting` (store_id,code,`key`,value,serialized) VALUES (0,'module_opc_mcp_tools','module_opc_mcp_tools_x','1',0)");
$n = (int)$q("SELECT COUNT(*) n FROM `{$p}opc_mcp_tools_audit_db` WHERE tbl='setting'")[0]['n'];
check('own module settings are not logged', $n === 0);
$m->query("INSERT INTO `{$p}setting` (store_id,code,`key`,value,serialized) VALUES (0,'config','config_google_analytics','<script>x</script>',0)");
$row = $q("SELECT flags FROM `{$p}opc_mcp_tools_audit_db` WHERE tbl='setting' ORDER BY id DESC LIMIT 1");
check('script-like setting flagged', $row && $row[0]['flags'] === 'script');

list($f) = Audit::findings($q, $p, '2000-01-01 00:00:00');
$codes = array_column($f, 1);
check('finding: DB change without admin action', in_array('DB_CHANGE_WITHOUT_ADMIN_ACTION', $codes, true));
check('finding: script content', in_array('DB_SCRIPT_CONTENT', $codes, true));

$m->query("INSERT INTO `{$p}opc_mcp_tools_audit` (date_added,username,ip,event,target,flags,old_preview,new_preview) VALUES (NOW(),'a','1.1.1.1','user.edit','x','','','')");
list($f) = Audit::findings($q, $p, '2000-01-01 00:00:00');
$n = 0;
foreach ($f as $x) { if ($x[1] === 'DB_CHANGE_WITHOUT_ADMIN_ACTION' && strpos($x[2], 'user') === 0) { $n++; } }
check('admin row within 120 s explains the user change', $n === 0);

$a->removeTriggers();
$have = $q("SELECT TRIGGER_NAME n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'opcaud\\_%'");
check('triggers removed', count($have) === 0);

$a->uninstall();
check('uninstall drops tables', !$a->tablesExist());

// cron plan and state
$p = Audit::cronPlan(array('system_dir' => '/home/nexrc/public_html/system/', 'php_bindir' => '/opt/cpanel/ea-php83/root/usr/bin', 'php_cli_exists' => true, 'email' => 'me@shop.com', 'has' => array()));
check('cPanel detected from the PHP bin dir', $p['panel'] === 'cpanel' && $p['php'] === '/opt/cpanel/ea-php83/root/usr/bin/php');
check('cron command has script, mail and quiet', $p['command'] === '/opt/cpanel/ea-php83/root/usr/bin/php /home/nexrc/public_html/system/library/opcmcp/monitor.php run --mail=me@shop.com --quiet' && $p['schedule'] === '0 * * * *');
$p = Audit::cronPlan(array('system_dir' => '/home/u123456789/domains/x.com/public_html/system/', 'php_bindir' => '/usr/bin', 'php_cli_exists' => false, 'email' => '', 'has' => array()));
check('Hostinger hPanel detected, no mail when empty', $p['panel'] === 'hpanel' && !$p['has_mail'] && strpos($p['command'], '--mail') === false);
$p = Audit::cronPlan(array('system_dir' => '/var/www/vhosts/x.com/httpdocs/system/', 'php_bindir' => '/usr/bin', 'php_cli_exists' => true, 'email' => 'a;rm@x.com', 'has' => array()));
check('Plesk detected, unsafe e-mail is dropped', $p['panel'] === 'plesk' && strpos($p['command'], 'rm') === false);
$p = Audit::cronPlan(array('system_dir' => '/srv/shop/system/', 'php_bindir' => '/usr/bin', 'php_cli_exists' => true, 'email' => '', 'has' => array()));
check('unknown host is generic', $p['panel'] === 'generic');
$p = Audit::cronPlan(array('system_dir' => '/srv/shop/system/', 'php_bindir' => '/usr/bin', 'php_cli_exists' => true, 'email' => '', 'has' => array('directadmin' => true)));
check('DirectAdmin detected from its folder', $p['panel'] === 'directadmin');
$now = 1000000;
check('no baseline warns', Audit::cronState(0, 0, 0, null, $now)['state'] === 'nobaseline');
check('baseline without cron warns', Audit::cronState($now - 100, 0, 0, false, $now)['level'] === 'warn');
check('listed cron waits', Audit::cronState($now - 100, 0, 0, true, $now)['state'] === 'waiting');
check('recent run is ok', Audit::cronState($now - 9999, $now - 1800, 2, null, $now)['state'] === 'ok');
check('old run is stale', Audit::cronState($now - 99999, $now - 4 * 3600, 0, null, $now)['state'] === 'stale');

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
