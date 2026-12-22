<?php
/**
 * Admin module flow test with stubbed OpenCart admin services (loader, url, session, user, language).
 * Uses the same test DB as endpoint_test.php.  Run: OC_ROOT=<opencart root> php tests/opc_mcp_tools/admin_test.php
 */
require __DIR__ . '/harness/bootstrap.php';

$build = dirname(__DIR__) . '/upload';
define('HTTPS_CATALOG', 'https://shop.example.test/');
define('HTTP_CATALOG', 'http://shop.example.test/');

class StubLoader {
	private $registry;
	public $viewData;

	public function __construct($registry) { $this->registry = $registry; }

	public function model($route) {
		global $build;
		$key = 'model_' . str_replace('/', '_', $route);

		if ($this->registry->has($key)) return;

		if ($route === 'setting/setting') {
			$this->registry->set($key, new StubSettingModel($this->registry));
			return;
		}

		if ($route === 'setting/event') {
			$this->registry->set($key, new StubEventModel());
			return;
		}

		require_once $build . '/admin/model/' . $route . '.php';
		$class = 'Model' . str_replace(' ', '', ucwords(str_replace(array('/', '_'), ' ', $route)));
		$this->registry->set($key, new $class($this->registry));
	}

	public function language($route) {
		global $build;
		$_ = array();
		require $build . '/admin/language/en-gb/' . $route . '.php';
		$this->registry->get('language')->data = $_;
	}

	public function view($route, $data) { $this->viewData = $data; return 'VIEW:' . $route; }
	public function controller($route) { return ''; }
}

class StubSettingModel {
	private $db;
	public function __construct($registry) { $this->db = $registry->get('db'); }
	public function getSetting($code) {
		$out = array();
		foreach ($this->db->query("SELECT * FROM setting WHERE store_id = 0 AND code = '" . $this->db->escape($code) . "'")->rows as $r) { $out[$r['key']] = $r['value']; }
		return $out;
	}
	public function editSetting($code, $data) {
		$this->db->query("DELETE FROM setting WHERE store_id = 0 AND code = '" . $this->db->escape($code) . "'");
		foreach ($data as $k => $v) { $this->db->query("INSERT INTO setting SET store_id = 0, code = '" . $this->db->escape($code) . "', `key` = '" . $this->db->escape($k) . "', `value` = '" . $this->db->escape($v) . "', serialized = 0"); }
	}
	public function deleteSetting($code) { $this->db->query("DELETE FROM setting WHERE code = '" . $this->db->escape($code) . "'"); }
}

class StubEventModel {
	public static $events = array();
	public function getEventByCode($code) { return isset(self::$events[$code]) ? self::$events[$code] : array(); }
	public function addEvent($code, $trigger, $action) { self::$events[$code] = array($trigger, $action); }
	public function deleteEventByCode($code) { unset(self::$events[$code]); }
}

class StubLanguage { public $data = array(); public function get($k) { return isset($this->data[$k]) ? $this->data[$k] : $k; } }
class StubUrl { public function link($route, $args = '', $secure = false) { return 'admin/index.php?route=' . $route . '&' . $args; } }
class StubUser { public $modify = true; public function hasPermission($type, $route) { return $type === 'access' || $this->modify; } }
class StubDocument { public function setTitle($t) {} }
class RedirectException extends Exception {}
class StubResponse extends Response { public $redirected; public function redirect($url, $status = 302) { $this->redirected = $url; throw new RedirectException($url); } }
class Pagination { public $total; public $page; public $limit; public $url; public function render() { return ''; } }

$registry = mcp_test_registry();
$registry->set('load', new StubLoader($registry));
$registry->set('language', new StubLanguage());
$registry->set('url', new StubUrl());
$registry->set('user', new StubUser());
$registry->set('document', new StubDocument());
$registry->set('session', (object)array('data' => array('user_token' => 'tok')));
$registry->set('response', new StubResponse());

define('DIR_APPLICATION', sys_get_temp_dir() . '/opcmcp_admin/');
define('DIR_CATALOG', sys_get_temp_dir() . '/opcmcp_catalog/');
define('DIR_STORAGE', sys_get_temp_dir() . '/opcmcp_storage/');

require_once $build . '/admin/controller/extension/module/opc_mcp_tools.php';
$db = $registry->get('db');
$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label $detail\n"; } }
function run($registry, $method, $post = null) {
	$registry->set('request', (object)array('get' => array(), 'post' => $post ? $post : array(), 'server' => array('REQUEST_METHOD' => $post !== null ? 'POST' : 'GET')));
	$c = new ControllerExtensionModuleOpcMcpTools($registry);
	try { $c->$method(); } catch (RedirectException $e) { return 'redirect'; }
	return 'ok';
}

$db->query("DELETE FROM setting WHERE code IN ('module_opc_mcp_tools', 'opc_mcp_tools_update')");
$db->query("DROP TABLE IF EXISTS opc_mcp_tools_key");
$db->query("DROP TABLE IF EXISTS opc_mcp_tools_log");
run($registry, 'install');
check('install creates tables', (bool)$db->query("SHOW TABLES LIKE 'opc\\_mcp\\_tools\\_key'")->num_rows && (bool)$db->query("SHOW TABLES LIKE 'opc\\_mcp\\_tools\\_log'")->num_rows);
check('install writes default settings (endpoint on)', $db->query("SELECT value FROM setting WHERE `key` = 'module_opc_mcp_tools_status'")->row['value'] === '1');

$db->query("INSERT INTO setting SET store_id = 0, code = 'opc_mcp_tools_update', `key` = 'opc_mcp_tools_update_checked', `value` = '" . time() . "', serialized = 0");
run($registry, 'index');
$data = $registry->get('load')->viewData;
check('index renders with endpoint', $data['endpoint'] === 'https://shop.example.test/index.php?route=extension/opc_mcp_tools/server' && $data['tables_ok'] === true && $data['keys'] === array());

check('install registers the menu event', isset(StubEventModel::$events['opc_mcp_tools']));
function setting($db, $key) { $r = $db->query("SELECT value FROM setting WHERE `key` = 'module_opc_mcp_tools_" . $db->escape($key) . "'"); return $r->num_rows ? $r->row['value'] : null; }

check('save redirects', run($registry, 'save', array('module_opc_mcp_tools_status' => '1')) === 'redirect');
run($registry, 'saveSecurity', array('module_opc_mcp_tools_url_key' => '1', 'module_opc_mcp_tools_ip_allowlist' => "203.0.113.5\n10.0.0.0/8", 'module_opc_mcp_tools_log_days' => '30'));
check('each page keeps the other settings', setting($db, 'status') === '1' && setting($db, 'log_days') === '30');

run($registry, 'saveSecurity', array('module_opc_mcp_tools_ip_allowlist' => 'not-an-ip'));
check('invalid allowlist rejected', strpos($registry->get('session')->data['mcp_error'], 'not-an-ip') !== false && setting($db, 'ip_allowlist') === "203.0.113.5\n10.0.0.0/8");
unset($registry->get('session')->data['mcp_error']);

run($registry, 'saveTools', array('groups' => array('system', 'catalog', 'content')));
check('saveTools stores disabled groups', setting($db, 'disabled_groups') === 'sales,code,audit' && setting($db, 'optin_groups') === '');
run($registry, 'tools');
$groups = $registry->get('load')->viewData['groups'];
check('tools page lists groups', count($groups) === 6 && $groups[4]['enabled'] === false && $groups[5]['enabled'] === false && $groups[2]['enabled'] === false && count($groups[1]['tools']) > 3);
run($registry, 'saveTools', array('groups' => array('system', 'code')));
check('code group is opt-in', setting($db, 'optin_groups') === 'code');
$db->query("DELETE FROM modification WHERE code LIKE 'opcmcp\\_%'");
$db->query("INSERT INTO modification SET extension_install_id = '0', name = 'T', code = 'opcmcp_t', author = '', version = '1', link = '', xml = '<modification/>', status = '0', date_added = NOW()");
$modId = (int)$db->getLastId();
run($registry, 'code');
$mods = $registry->get('load')->viewData['mods'];
check('code page lists drafted modifications', count($mods) === 1 && $mods[0]['checksum'] === sha1('<modification/>'));
$status = function () use ($db, $modId) { return (int)$db->query("SELECT status FROM modification WHERE modification_id = '$modId'")->row['status']; };
run($registry, 'modification', array('modification_id' => $modId, 'modification_action' => 'enable', 'checksum' => sha1('other')));
check('enable refused when XML is not the one reviewed', $status() === 0);
run($registry, 'modification', array('modification_id' => $modId, 'modification_action' => 'enable', 'checksum' => sha1('<modification/>')));
check('enable with matching checksum', $status() === 1);
run($registry, 'modification', array('modification_id' => $modId, 'modification_action' => 'disable'));
check('disable', $status() === 0);
foreach (array('activity', 'security') as $p) { run($registry, $p); check("$p page renders", $registry->get('load')->viewData['page'] === $p); }

run($registry, 'addKey', array('name' => 'Claude Tina', 'permission' => 'read'));
$newKey = $registry->get('session')->data['mcp_new_key'];
check('addKey returns plain key once via session', preg_match('/^ocmcp_[0-9a-f]{48}$/', $newKey) === 1);
$row = $db->query("SELECT * FROM opc_mcp_tools_key")->row;
check('key stored hashed only', $row['key_hash'] === hash('sha256', $newKey) && strpos(json_encode($row), $newKey) === false && $row['permission'] === 'read');

run($registry, 'index');
$data = $registry->get('load')->viewData;
check('index shows new key once', $data['new_key'] === $newKey && count($data['keys']) === 1);
run($registry, 'index');
check('new key not shown again', $registry->get('load')->viewData['new_key'] === '');

run($registry, 'keyAction', array('key_id' => $row['key_id'], 'key_action' => 'write'));
check('keyAction write', $db->query("SELECT permission FROM opc_mcp_tools_key")->row['permission'] === 'write');
run($registry, 'keyAction', array('key_id' => $row['key_id'], 'key_action' => 'disable'));
check('keyAction disable', $db->query("SELECT status FROM opc_mcp_tools_key")->row['status'] === '0');

$registry->get('user')->modify = false;
run($registry, 'keyAction', array('key_id' => $row['key_id'], 'key_action' => 'delete'));
check('no modify permission -> refused', (int)$db->query("SELECT COUNT(*) AS n FROM opc_mcp_tools_key")->row['n'] === 1);
$registry->get('user')->modify = true;

check('GET to save refused', run($registry, 'save') === 'redirect' && !empty($registry->get('session')->data['mcp_error']));
unset($registry->get('session')->data['mcp_error']);

run($registry, 'keyAction', array('key_id' => $row['key_id'], 'key_action' => 'delete'));
check('keyAction delete', (int)$db->query("SELECT COUNT(*) AS n FROM opc_mcp_tools_key")->row['n'] === 0);

run($registry, 'uninstall');
check('uninstall removes the menu event', !StubEventModel::$events);
check('uninstall drops tables + settings', !$db->query("SHOW TABLES LIKE 'opc\\_mcp\\_tools\\_key'")->num_rows && !$db->query("SELECT * FROM setting WHERE code = 'module_opc_mcp_tools'")->num_rows);

// Restore state for endpoint tests.
$store = new \OpcMcp\KeyStore($db);
$store->install();
$db->query("INSERT INTO setting SET store_id = 0, code = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_status', `value` = '1', serialized = 0");
$db->query("INSERT INTO setting SET store_id = 0, code = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_url_key', `value` = '1', serialized = 0");

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
