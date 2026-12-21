<?php
/**
 * Minimal OpenCart-like bootstrap for OPC MCP Tools tests.
 *
 * Environment variables:
 *   OC_ROOT   OpenCart root containing system/engine and system/library (default: project root)
 *   MCP_DB_HOST, MCP_DB_USER, MCP_DB_PASS, MCP_DB_NAME, MCP_DB_PORT  test database (schema: fixtures/schema.sql + data.sql)
 *
 * The MCP library itself is always loaded from upload/system/library.
 */
$projectRoot = realpath(__DIR__ . '/../..');
$ocRoot = getenv('OC_ROOT') ? rtrim(getenv('OC_ROOT'), '/\\') : $projectRoot;
$build = $projectRoot . '/upload';
$storage = sys_get_temp_dir() . '/opc_mcp_tools_test_storage';

foreach (array($storage, $storage . '/cache', $storage . '/logs') as $dir) {
	if (!is_dir($dir)) {
		mkdir($dir, 0777, true);
	}
}

if (!defined('VERSION')) define('VERSION', '3.0.5.1');
if (!defined('DIR_SYSTEM')) define('DIR_SYSTEM', $ocRoot . '/system/');
if (!defined('DIR_CACHE')) define('DIR_CACHE', $storage . '/cache/');
if (!defined('DIR_LOGS')) define('DIR_LOGS', $storage . '/logs/');
if (!defined('DB_PREFIX')) define('DB_PREFIX', getenv('MCP_DB_PREFIX') !== false ? getenv('MCP_DB_PREFIX') : '');
if (!defined('HTTPS_SERVER')) define('HTTPS_SERVER', 'https://shop.example.test/');

spl_autoload_register(function ($class) use ($ocRoot, $build) {
	$rel = str_replace('\\', '/', strtolower($class)) . '.php';

	foreach (array($build . '/system/library/', $ocRoot . '/system/library/') as $base) {
		if (is_file($base . $rel)) {
			include_once $base . $rel;

			return true;
		}
	}

	return false;
});

require_once $ocRoot . '/system/engine/registry.php';
require_once $ocRoot . '/system/engine/controller.php';
require_once $ocRoot . '/system/engine/model.php';

if (!class_exists('Request')) {
	class Request {
		public $get = array();
		public $post = array();
		public $server = array();

		public function __construct() {
			$this->get = $_GET;
			$this->post = $_POST;
			$this->server = $_SERVER;
		}
	}
}

function mcp_test_registry() {
	$registry = new Registry();
	$db = new DB('mysqli', getenv('MCP_DB_HOST') ?: '127.0.0.1', getenv('MCP_DB_USER') ?: 'oc', (getenv('MCP_DB_PASS') !== false ? getenv('MCP_DB_PASS') : 'ocpass'), getenv('MCP_DB_NAME') ?: 'octest', getenv('MCP_DB_PORT') ?: '3306');
	$registry->set('db', $db);

	$config = new Config();

	foreach ($db->query("SELECT * FROM `" . DB_PREFIX . "setting` WHERE store_id = '0'")->rows as $setting) {
		$config->set($setting['key'], $setting['serialized'] ? json_decode($setting['value'], true) : $setting['value']);
	}

	$registry->set('config', $config);
	$registry->set('cache', new Cache('file', 3600));
	$registry->set('log', new Log('error.log'));
	$registry->set('request', new Request());
	$registry->set('response', new Response());

	return $registry;
}
