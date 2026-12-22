<?php
/**
 * End-to-end tests for the MCP endpoint over real HTTP against a real MySQL/MariaDB
 * loaded with fixtures/schema.sql (live schema subset) + fixtures/data.sql.
 *
 *   1. Create an empty test DB and load fixtures/schema.sql then fixtures/data.sql
 *   2. Start the harness:  OC_ROOT=<opencart root> php -S 127.0.0.1:8765 tests/opc_mcp_tools/harness/index.php
 *   3. Run:                OC_ROOT=<opencart root> php tests/opc_mcp_tools/endpoint_test.php
 *
 * DB connection: MCP_DB_HOST / MCP_DB_USER / MCP_DB_PASS / MCP_DB_NAME (defaults 127.0.0.1 / oc / ocpass / octest).
 * Never point this at a production database: it writes.
 */
require __DIR__ . '/harness/bootstrap.php';

$base = getenv('MCP_TEST_URL') ?: 'http://127.0.0.1:8765/';
$registry = mcp_test_registry();
$db = $registry->get('db');
$store = new \OpcMcp\KeyStore($db);
$store->uninstall();
$store->install();
$readKey = $store->create('read key', 'read');
$writeKey = $store->create('write key', 'write');
$disabledKey = $store->create('disabled', 'write');
$db->query("UPDATE opc_mcp_tools_key SET status = 0 WHERE name = 'disabled'");

$pass = 0;
$fail = 0;

function check($label, $condition, $detail = '') {
	global $pass, $fail;

	if ($condition) {
		$pass++;
		echo "  PASS  $label\n";
	} else {
		$fail++;
		echo "  FAIL  $label" . ($detail !== '' ? "\n        " . substr(is_string($detail) ? $detail : json_encode($detail), 0, 800) : '') . "\n";
	}
}

function http($url, $body, array $headers = array(), $method = 'POST') {
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_CUSTOMREQUEST  => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => false,
		CURLOPT_HTTPHEADER     => array_merge(array('Content-Type: application/json', 'Accept: application/json, text/event-stream'), $headers),
	));

	if ($body !== null) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
	}

	$out = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);

	return array($code, $out, json_decode($out, true));
}

function rpc($key, $method, $params = array(), $id = 1, $viaUrl = false) {
	global $base;
	$url = $viaUrl ? $base . '?route=extension/opc_mcp_tools/server&key=' . urlencode($key) : $base;
	$headers = $viaUrl ? array() : array('Authorization: Bearer ' . $key);

	return http($url, array('jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ? $params : new stdClass()), $headers);
}

function tool($key, $name, $args = array()) {
	list($code, $raw, $json) = rpc($key, 'tools/call', array('name' => $name, 'arguments' => $args ? $args : new stdClass()));
	$result = isset($json['result']) ? $json['result'] : null;
	$text = isset($result['content'][0]['text']) ? $result['content'][0]['text'] : '';

	return array(
		'code'    => $code,
		'isError' => !empty($result['isError']),
		'text'    => $text,
		'data'    => json_decode($text, true),
		'raw'     => $raw,
	);
}

echo "Protocol & auth\n";
list($code, $raw) = http($base, null, array(), 'GET');
check('GET returns 405', $code === 405, $raw);

list($code, $raw, $json) = rpc('', 'initialize');
check('no key -> 401', $code === 401 && $json['error']['code'] === -32001, $raw);

list($code, $raw) = rpc('ocmcp_wrong', 'initialize');
check('wrong key -> 401', $code === 401, $raw);

list($code, $raw) = rpc($disabledKey, 'initialize');
check('disabled key -> 401', $code === 401, $raw);

list($code, $raw, $json) = rpc($readKey, 'initialize', array('protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => array('name' => 't', 'version' => '1')));
check('initialize ok (Bearer)', $code === 200 && $json['result']['protocolVersion'] === '2025-03-26' && isset($json['result']['capabilities']['tools']), $raw);

list($code, $raw, $json) = rpc($readKey, 'initialize', array('protocolVersion' => '2099-01-01'), 1, true);
check('initialize ok (key in URL), unknown version -> latest', $code === 200 && $json['result']['protocolVersion'] === '2025-06-18', $raw);

list($code, $raw) = http($base, array('jsonrpc' => '2.0', 'method' => 'notifications/initialized'), array('Authorization: Bearer ' . $readKey));
check('notification -> 202 empty', $code === 202 && $raw === '', $code . ' ' . $raw);

list($code, $raw, $json) = http($base, '{bad json', array('Authorization: Bearer ' . $readKey));
check('parse error -> -32700', $code === 400 && $json['error']['code'] === -32700, $raw);

list($code, $raw, $json) = rpc($readKey, 'nope/method');
check('unknown method -> -32601', $json['error']['code'] === -32601, $raw);

list($code, $raw, $json) = rpc($readKey, 'ping');
check('ping', $code === 200 && isset($json['result']), $raw);

list($code, $raw, $json) = http($base, array(array('jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'), array('jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list')), array('Authorization: Bearer ' . $readKey));
check('batch request', $code === 200 && count($json) === 2 && $json[1]['id'] === 2, $raw);

list($code, $raw, $json) = rpc($readKey, 'tools/list');
$readTools = array_map(function ($t) { return $t['name']; }, $json['result']['tools']);
check('read key lists no write tools', !in_array('update_product', $readTools) && in_array('search_products', $readTools), implode(',', $readTools));

list($code, $raw, $json) = rpc($writeKey, 'tools/list');
$writeTools = array_map(function ($t) { return $t['name']; }, $json['result']['tools']);
check('write key lists write tools', in_array('update_product', $writeTools) && in_array('upsert_seo_url', $writeTools), implode(',', $writeTools));
echo '        tools (' . count($writeTools) . '): ' . implode(', ', $writeTools) . "\n";

$annotated = true;

foreach ($json['result']['tools'] as $t) {
	if (!isset($t['inputSchema']['type']) || $t['inputSchema']['type'] !== 'object' || !isset($t['annotations']['readOnlyHint'])) {
		$annotated = false;
	}
}

check('every tool has object inputSchema + annotations', $annotated);

$r = tool($readKey, 'update_product', array('product_id' => 100, 'price' => 1));
check('read key cannot call write tool', $r['isError'] && strpos($r['text'], 'read-only') !== false, $r['raw']);

$r = tool($readKey, 'no_such_tool');
check('unknown tool -> isError', $r['isError'], $r['raw']);

$r = tool($readKey, 'search_products', array('bogus' => 1));
check('unknown argument rejected', $r['isError'] && strpos($r['text'], 'Unknown argument') !== false, $r['raw']);

$r = tool($readKey, 'search_products', array('limit' => 'abc'));
check('bad integer rejected', $r['isError'], $r['raw']);

echo "\nRead tools\n";
$r = tool($readKey, 'store_info');
check('store_info', !$r['isError'] && $r['data']['default_language_id'] === 1 && $r['data']['counts']['products'] === 3 && count($r['data']['stores']) === 2, $r['text']);

$r = tool($readKey, 'dashboard', array('days' => 30));
check('dashboard sales = processing+complete orders', !$r['isError'] && (int)$r['data']['period']['orders'] === 2 && abs($r['data']['period']['revenue'] - 245) < 0.01, $r['text']);
check('dashboard low stock', $r['data']['low_stock_count'] === 1 && $r['data']['missing_orders_in_period'] === 1, $r['text']);

$r = tool($readKey, 'search_products', array('search' => 'Pro'));
check('search_products by decoded name', !$r['isError'] && $r['data']['total'] === 1 && $r['data']['products'][0]['name'] === 'Blade "Pro" 450 Heli', $r['text']);
check('search_products special + seo', $r['data']['products'][0]['special_price'] == 179 && $r['data']['products'][0]['seo_keyword'] === 'blade-pro-450', $r['text']);

$r = tool($readKey, 'search_products', array('category_id' => 11));
check('search_products by category', $r['data']['total'] === 1 && $r['data']['products'][0]['product_id'] == 101, $r['text']);

$r = tool($readKey, 'search_products', array('status' => 0, 'sort' => 'price', 'order' => 'desc'));
check('search_products status filter', $r['data']['total'] === 1 && $r['data']['products'][0]['model'] === 'OLD-1', $r['text']);

$r = tool($readKey, 'get_product', array('model' => 'HEL-100'));
check('get_product by model', !$r['isError'] && $r['data']['product']['product_id'] == 100 && $r['data']['descriptions'][0]['description'] === '<p>Great heli</p>', $r['text']);
check('get_product relations', count($r['data']['specials']) === 1 && count($r['data']['images']) === 1 && $r['data']['categories'][0]['name'] === 'Helicopters' && $r['data']['seo_urls'][0]['keyword'] === 'blade-pro-450', $r['text']);

$r = tool($readKey, 'get_product', array('product_id' => 99999));
check('get_product not found -> isError', $r['isError'], $r['raw']);

$r = tool($readKey, 'stock_report', array('threshold' => 5, 'include_disabled' => true));
check('stock_report', $r['data']['total'] === 2 && $r['data']['products'][0]['quantity'] == 0, $r['text']);

$r = tool($readKey, 'list_categories');
check('list_categories path', !$r['isError'] && $r['data']['total'] === 2 && $r['data']['categories'][1]['path'] === 'Helicopters > Parts & Upgrades', $r['text']);

$r = tool($readKey, 'get_category', array('category_id' => 10));
check('get_category', !$r['isError'] && $r['data']['product_count'] === 1 && $r['data']['descriptions'][0]['description'] === '<p>All helis</p>', $r['text']);

$r = tool($readKey, 'list_orders');
check('list_orders excludes missing', $r['data']['total'] === 2, $r['text']);

$r = tool($readKey, 'list_orders', array('include_missing' => true, 'customer' => 'guest'));
check('list_orders include_missing + customer filter', $r['data']['total'] === 1 && $r['data']['orders'][0]['order_id'] == 9003, $r['text']);

$r = tool($readKey, 'list_orders', array('date_from' => '2026-13-45'));
check('bad date rejected', $r['isError'], $r['raw']);

$r = tool($readKey, 'get_order', array('order_id' => 9001));
check('get_order', !$r['isError'] && $r['data']['order']['order_status'] === 'Complete' && count($r['data']['products']) === 2 && count($r['data']['history']) === 2, $r['text']);

$r = tool($readKey, 'list_order_statuses');
check('list_order_statuses', count($r['data']['statuses']) === 5 && $r['data']['complete_status_ids'] === array(5), $r['text']);

$r = tool($readKey, 'search_customers', array('search' => 'jane'));
check('search_customers aggregates', $r['data']['total'] === 1 && (int)$r['data']['customers'][0]['order_count'] === 2 && abs($r['data']['customers'][0]['total_spent'] - 245) < 0.01, $r['text']);

$r = tool($readKey, 'get_customer', array('email' => 'JANE@example.test'));
check('get_customer hides secrets', !$r['isError'] && !isset($r['data']['customer']['password']) && !isset($r['data']['customer']['salt']) && !isset($r['data']['customer']['token']) && $r['data']['order_count'] === 2, $r['text']);

$r = tool($readKey, 'sales_report', array('group_by' => 'month', 'date_from' => date('Y-m-d', strtotime('-40 days'))));
check('sales_report', !$r['isError'] && (int)$r['data']['summary']['orders'] === 2 && $r['data']['top_products'][0]['model'] === 'BLD-7' && (int)$r['data']['top_products'][0]['quantity'] === 3, $r['text']);

$r = tool($readKey, 'list_coupons');
check('list_coupons', $r['data']['total'] === 1 && $r['data']['coupons'][0]['code'] === 'SAVE10', $r['text']);

$r = tool($readKey, 'list_seo_urls', array('type' => 'product'));
check('list_seo_urls type filter', $r['data']['total'] === 1, $r['text']);

$r = tool($readKey, 'list_information_pages');
check('list_information_pages', $r['data']['pages'][0]['title'] === 'About Us' && $r['data']['pages'][0]['seo_keyword'] === 'about-us', $r['text']);

$r = tool($readKey, 'get_information_page', array('information_id' => 4));
check('get_information_page decoded HTML', strpos($r['data']['descriptions'][0]['description'], '<p>We ship worldwide.') === 0, $r['text']);

$r = tool($readKey, 'get_settings');
$settings = array();
foreach ($r['data']['settings'] as $s) { $settings[$s['key']] = $s['value']; }
check('get_settings redacts secrets', $settings['config_mail_smtp_password'] === '[redacted]' && $settings['config_encryption'] === '[redacted]' && $settings['config_email'] === 'owner@example.test', $r['text']);

$r = tool($readKey, 'get_settings', array('code' => 'payment_paypal'));
$settings = array();
foreach ($r['data']['settings'] as $s) { $settings[$s['key']] = $s['value']; }
check('get_settings redacts merchant id', $settings['payment_paypal_merchant_id'] === '[redacted]' && $settings['payment_paypal_status'] === '1', $r['text']);

$r = tool($readKey, 'get_settings', array('code' => 'module_opc_mcp_tools'));
check('get_settings hides own module values', $r['data']['settings'][0]['value'] === '[redacted]', $r['text']);

$r = tool($readKey, 'list_extensions');
check('list_extensions status', !$r['isError'] && $r['data']['extensions'][1]['code'] === 'paypal' && $r['data']['extensions'][1]['status'] === 1, $r['text']);

$r = tool($readKey, 'list_modifications', array('search' => 'test'));
check('list_modifications', $r['data']['count'] === 1 && !isset($r['data']['modifications'][0]['xml']), $r['text']);

$r = tool($readKey, 'list_tables', array('search' => 'product'));
check('list_tables', !$r['isError'] && $r['data']['count'] >= 5, $r['text']);

$r = tool($readKey, 'describe_table', array('table' => 'seo_url'));
check('describe_table', !$r['isError'] && count($r['data']['columns']) === 5, $r['text']);

$r = tool($readKey, 'describe_table', array('table' => 'x; DROP'));
check('describe_table rejects bad name', $r['isError'], $r['raw']);

echo "\nrun_select_query guard\n";
$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT order_id, total FROM `order` ORDER BY order_id'));
check('select works + LIMIT added', !$r['isError'] && $r['data']['row_count'] === 3 && substr($r['data']['sql'], -9) === 'LIMIT 101', $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => "SELECT 'x' AS password, 'y' AS api_key, 'z' AS email"));
check('secret-looking columns redacted', !$r['isError'] && $r['data']['rows'][0]['password'] === '[redacted]' && $r['data']['rows'][0]['api_key'] === '[redacted]' && $r['data']['rows'][0]['email'] === 'z', $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => "SELECT keyword AS `key` FROM seo_url WHERE `query` = 'category_id=10'"));
check('column named key is not redacted', $r['data']['rows'][0]['key'] === 'helicopters', $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT order_id FROM `order`', 'max_rows' => 2));
check('truncated flag when more rows than max_rows', !$r['isError'] && $r['data']['row_count'] === 2 && $r['data']['truncated'] === true, $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT order_id FROM `order` LIMIT 2'));
check('explicit small LIMIT kept', !$r['isError'] && $r['data']['sql'] === 'SELECT order_id FROM `order` LIMIT 2', $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT product_id FROM product WHERE product_id IN (SELECT product_id FROM product_to_store) LIMIT 1000'));
check('outer LIMIT above max_rows rejected', $r['isError'] && strpos($r['text'], 'max_rows') !== false, $r['raw']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT p.product_id FROM product p WHERE p.product_id IN (SELECT product_id FROM product_to_store ORDER BY product_id)'));
check('subquery without outer LIMIT gets outer LIMIT', !$r['isError'] && substr($r['data']['sql'], -9) === 'LIMIT 101', $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SHOW TABLES'));
check('SHOW TABLES allowed', !$r['isError'], $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'SHOW CREATE TABLE product'));
check('SHOW CREATE TABLE allowed', !$r['isError'], $r['text']);

$r = tool($readKey, 'run_select_query', array('sql' => 'EXPLAIN SELECT * FROM product WHERE product_id = 100'));
check('EXPLAIN allowed', !$r['isError'], $r['text']);


$r = tool($readKey, 'run_select_query', array('sql' => "SELECT 'update; delete' AS s"));
check('semicolon inside a string literal is allowed', !$r['isError'] && $r['data']['rows'][0]['s'] === 'update; delete', $r['raw']);

$r = tool($readKey, 'run_select_query', array('sql' => "SELECT name FROM product_description WHERE name LIKE '%set%'"));
check('keywords inside string literals allowed', !$r['isError'], $r['text']);

$blocked = array(
	'UPDATE product SET price = 0',
	'DELETE FROM product',
	'SELECT * FROM product; DROP TABLE product',
	'SELECT * FROM user',
	'SELECT * FROM `user`',
	'SELECT * FROM opc_mcp_tools_key',
	'SELECT * FROM opc_mcp_tools_audit',
	'SELECT * FROM opc_mcp_tools_audit_db',
	'SELECT * FROM mysql.user',
	'SELECT * FROM information_schema.TABLES',
	'SELECT SLEEP(5)',
	'SELECT BENCHMARK(1000000, MD5(1))',
	'SELECT * FROM product INTO OUTFILE "/tmp/x"',
	'SELECT LOAD_FILE("/etc/passwd")',
	'SELECT * FROM product FOR UPDATE',
	'SELECT @@version',
	'SELECT 1 -- comment',
	'SELECT /*!50000 1 */',
	'SHOW GRANTS',
	'WITH x AS (SELECT 1) DELETE FROM product',
	'CALL something()',
	'SET @a = 1',
	'SELECT * FROM customer',
	'SELECT email AS e, password AS p FROM customer',
	'SELECT CONCAT(salt) AS s FROM `customer`',
	'SELECT * FROM setting',
	'SELECT `value` AS v FROM `setting`',
	'SELECT * FROM opc_mcp_tools_log',
	'SELECT * FROM customer_affiliate',
	"SELECT 1 AS `x'`, (SELECT password FROM user LIMIT 1) AS y",
	"SELECT `a'b` FROM (SELECT 1 AS `a'b`) t UNION SELECT password FROM user",
	"SELECT 1 AS `a'` INTO OUTFILE '/tmp/pwn' FROM product",
	"SELECT \"x\" AS a, LOAD_FILE('/etc/passwd') AS b",
	"SELECT 'unterminated FROM user",
	'SHOW PROCESSLIST',
	'SHOW FULL PROCESSLIST',
	'SHOW ENGINE INNODB STATUS',
	'SHOW VARIABLES',
	'SHOW CREATE TABLE customer',
	'DESCRIBE user',
	'SELECT 1 FROM product WHERE 1 = 1 LIMIT 1 PROCEDURE ANALYSE()',
	'SELECT (1',
);

foreach ($blocked as $sql) {
	$r = tool($readKey, 'run_select_query', array('sql' => $sql));
	check('blocked: ' . $sql, $r['isError'], $r['text']);
}

$count = $db->query("SELECT COUNT(*) AS n FROM product")->row['n'];
check('products untouched after blocked queries', (int)$count === 3);

$r = tool($readKey, 'run_select_query', array('sql' => 'SELECT nonexistent FROM product'));
check('SQL error -> isError without SQL echo', $r['isError'] && strpos($r['text'], 'Unknown column') !== false, $r['raw']);

echo "\nread_log\n";
file_put_contents(DIR_LOGS . 'error.log', "line one\nPHP Warning: foo\nline three\n");
$r = tool($readKey, 'read_log', array('lines' => 2));
check('read_log tail', !$r['isError'] && $r['data']['lines'] === array('PHP Warning: foo', 'line three'), $r['text']);
$r = tool($readKey, 'read_log', array('contains' => 'warning'));
check('read_log contains', $r['data']['lines'] === array('PHP Warning: foo'), $r['text']);
$r = tool($readKey, 'read_log', array('file' => '../../etc/passwd'));
check('read_log path traversal blocked', $r['isError'], $r['raw']);
$r = tool($readKey, 'read_log', array('list' => true));
check('read_log list', !$r['isError'] && count($r['data']['files']) >= 1, $r['text']);

echo "\nTool groups\n";
$db->query("INSERT INTO setting SET store_id = 0, code = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_disabled_groups', `value` = 'sales', serialized = 0");
$r = tool($readKey, 'list_orders', array());
check('tool of a disabled group is unavailable', $r['isError'] || strpos($r['raw'], 'Unknown tool') !== false, $r['raw']);
$r = tool($readKey, 'search_products', array());
check('other groups still work', !$r['isError'], $r['raw']);
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_disabled_groups'");

echo "\nWrite tools\n";
$r = tool($writeKey, 'update_product', array('product_id' => 100, 'price' => 189.5, 'quantity' => 7, 'dry_run' => true));
$price = $db->query("SELECT price FROM product WHERE product_id = 100")->row['price'];
check('update_product dry_run does not save', !$r['isError'] && $r['data']['dry_run'] === true && (float)$price === 199.0, $r['text']);

$r = tool($writeKey, 'update_product', array('product_id' => 100, 'price' => 189.5, 'quantity' => 7, 'descriptions' => array(array('language_id' => 1, 'name' => 'Blade "Pro" 450 Heli V2', 'meta_title' => 'Tom & Jerry'))));
$row = $db->query("SELECT p.price, p.quantity, pd.name, pd.meta_title FROM product p JOIN product_description pd ON pd.product_id = p.product_id WHERE p.product_id = 100")->row;
check('update_product saves', !$r['isError'] && (float)$row['price'] === 189.5 && (int)$row['quantity'] === 7, $r['text']);
check('update_product stores HTML-escaped text like admin', $row['name'] === 'Blade &quot;Pro&quot; 450 Heli V2' && $row['meta_title'] === 'Tom &amp; Jerry', json_encode($row));

$r = tool($writeKey, 'update_product', array('product_id' => 102, 'quantity' => 3, 'dry_run' => 'false'));
check('dry_run "false" string saves', !$r['isError'] && (int)$db->query("SELECT quantity FROM product WHERE product_id = 102")->row['quantity'] === 3, $r['raw']);
$lastStatus = $db->query("SELECT status FROM opc_mcp_tools_log ORDER BY log_id DESC LIMIT 1")->row['status'];
check('dry_run "false" string logged as ok (not dry_run)', $lastStatus === 'ok', $lastStatus);

$r = tool($writeKey, 'update_product', array('product_id' => 101, 'model' => 'BLD-7B'));
$row = $db->query("SELECT model, sku FROM product WHERE product_id = 101")->row;
check('update_product model leaves sku by default', $row['model'] === 'BLD-7B' && $row['sku'] !== 'BLD-7B', json_encode($row));

$db->query("INSERT INTO setting SET store_id = 0, code = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_sku_from_model', `value` = '1', serialized = 0");
$r = tool($writeKey, 'update_product', array('product_id' => 101, 'model' => 'BLD-7C'));
$row = $db->query("SELECT model, sku FROM product WHERE product_id = 101")->row;
check('update_product model also sets sku when option is on', $row['model'] === 'BLD-7C' && $row['sku'] === 'BLD-7C', json_encode($row));
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_sku_from_model'");

$r = tool($writeKey, 'update_product', array('product_id' => 100));
check('update_product with nothing -> error', $r['isError'], $r['raw']);

$r = tool($writeKey, 'update_product', array('product_id' => 100, 'descriptions' => array(array('language_id' => 1, 'image' => 'x'))));
check('update_product rejects non-editable field', $r['isError'], $r['raw']);

$r = tool($writeKey, 'update_product', array('product_id' => 100, 'price' => -1));
check('update_product rejects negative price', $r['isError'], $r['raw']);

$r = tool($writeKey, 'update_category', array('category_id' => 11, 'status' => 0, 'descriptions' => array(array('language_id' => 1, 'meta_title' => 'Parts <new>'))));
$row = $db->query("SELECT c.status, cd.meta_title FROM category c JOIN category_description cd ON cd.category_id = c.category_id WHERE c.category_id = 11")->row;
check('update_category', !$r['isError'] && (int)$row['status'] === 0 && $row['meta_title'] === 'Parts &lt;new&gt;', json_encode($row) . $r['raw']);

$r = tool($writeKey, 'upsert_seo_url', array('query' => 'product_id=101', 'keyword' => 'main-blades-7'));
check('upsert_seo_url insert', !$r['isError'] && $r['data']['action'] === 'insert', $r['text']);

$r = tool($writeKey, 'upsert_seo_url', array('query' => 'product_id=100', 'keyword' => 'main-blades-7'));
check('upsert_seo_url duplicate keyword rejected', $r['isError'] && strpos($r['text'], 'already used') !== false, $r['raw']);

$r = tool($writeKey, 'upsert_seo_url', array('query' => 'product_id=100', 'keyword' => 'blade-pro-450-v2'));
$kw = $db->query("SELECT keyword FROM seo_url WHERE `query` = 'product_id=100'")->rows;
check('upsert_seo_url update', !$r['isError'] && $r['data']['action'] === 'update' && count($kw) === 1 && $kw[0]['keyword'] === 'blade-pro-450-v2', $r['text']);

$r = tool($writeKey, 'upsert_seo_url', array('query' => 'product_id=424242', 'keyword' => 'ghost'));
check('upsert_seo_url missing entity rejected', $r['isError'], $r['raw']);

$r = tool($writeKey, 'upsert_seo_url', array('query' => 'product_id=100', 'keyword' => 'Bad Keyword!'));
check('upsert_seo_url invalid keyword rejected', $r['isError'], $r['raw']);

$r = tool($writeKey, 'update_information_page', array('information_id' => 4, 'find' => 'Free shipping over $100.', 'replace' => 'Free shipping over $150 & more.'));
$desc = $db->query("SELECT description FROM information_description WHERE information_id = 4")->row['description'];
check('update_information_page find/replace re-encodes HTML', !$r['isError'] && strpos($desc, 'Free shipping over $150 &amp; more.') !== false && strpos($desc, '&lt;p&gt;We ship') === 0, $desc . ' ' . $r['raw']);

$r = tool($writeKey, 'update_information_page', array('information_id' => 4, 'find' => 'not present', 'replace' => 'x'));
check('find not found -> error', $r['isError'], $r['raw']);

$r = tool($writeKey, 'update_information_page', array('information_id' => 4, 'find' => '<p>', 'replace' => '<div>'));
check('ambiguous find -> error', $r['isError'] && strpos($r['text'], 'occurs 2 times') !== false, $r['raw']);

$r = tool($writeKey, 'update_information_page', array('information_id' => 4, 'title' => 'About Our Shop', 'status' => 0, 'dry_run' => true));
$title = $db->query("SELECT title FROM information_description WHERE information_id = 4")->row['title'];
check('update_information_page dry_run', !$r['isError'] && $title === 'About Us', $r['text']);

file_put_contents(DIR_CACHE . 'cache.product.test.' . (time() + 3600), 'x');
file_put_contents(DIR_CACHE . 'cache.category.test.' . (time() + 3600), 'x');
$r = tool($writeKey, 'clear_cache', array('prefix' => 'category'));
check('clear_cache by prefix', !$r['isError'] && $r['data']['deleted'] === 1 && count(glob(DIR_CACHE . 'cache.product.*')) >= 1, $r['text']);

$r = tool($writeKey, 'clear_cache', array('prefix' => '../x'));
check('clear_cache rejects bad prefix', $r['isError'], $r['raw']);

echo "\nAudit log\n";
$logs = $db->query("SELECT tool, status, before_data FROM opc_mcp_tools_log ORDER BY log_id")->rows;
$byStatus = array();
foreach ($logs as $log) { $byStatus[$log['status']][] = $log['tool']; }
check('denied write logged', in_array('update_product', isset($byStatus['denied']) ? $byStatus['denied'] : array()), json_encode($byStatus));
check('dry run logged', in_array('update_product', isset($byStatus['dry_run']) ? $byStatus['dry_run'] : array()), json_encode($byStatus));
check('successful writes logged', count(isset($byStatus['ok']) ? $byStatus['ok'] : array()) >= 6, json_encode($byStatus));
$before = null;
foreach ($logs as $log) { if ($log['tool'] === 'update_product' && $log['status'] === 'ok') { $before = json_decode($log['before_data'], true); break; } }
check('before snapshot stored', $before && $before['product']['price'] === '199.0000', json_encode($before));
check('reads not logged by default', !in_array('search_products', isset($byStatus['ok']) ? $byStatus['ok'] : array()), json_encode($byStatus));
$lastUsed = $db->query("SELECT date_last_used FROM opc_mcp_tools_key WHERE name = 'read key'")->row['date_last_used'];
check('key last used updated', !empty($lastUsed));

echo "\nIP allow list\n";
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_ip_allowlist'");
$db->query("INSERT INTO setting SET store_id = 0, code = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_ip_allowlist', `value` = '10.9.9.9', serialized = 0");
list($code, $raw) = rpc($readKey, 'ping');
check('IP not in allow list -> 403', $code === 403, $raw);
$db->query("UPDATE setting SET `value` = '10.0.0.0/8\n127.0.0.0/8' WHERE `key` = 'module_opc_mcp_tools_ip_allowlist'");
list($code, $raw) = rpc($readKey, 'ping');
check('IP in CIDR allow list -> 200', $code === 200, $raw);
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_ip_allowlist'");
require_once dirname(__DIR__) . '/upload/catalog/controller/extension/opc_mcp_tools/server.php';
check('ipMatches IPv6 CIDR', ControllerExtensionOpcMcpToolsServer::ipMatches('2001:db8::1', '2001:db8::/32') && !ControllerExtensionOpcMcpToolsServer::ipMatches('2001:db9::1', '2001:db8::/32'));
check('ipMatches rejects bad masks', !ControllerExtensionOpcMcpToolsServer::ipMatches('1.2.3.4', '0.0.0.0/abc') && !ControllerExtensionOpcMcpToolsServer::ipMatches('1.2.3.4', '1.2.3.0/99'));
check('isCloudflare', ControllerExtensionOpcMcpToolsServer::isCloudflare('104.16.1.1') && ControllerExtensionOpcMcpToolsServer::isCloudflare('2606:4700::1') && !ControllerExtensionOpcMcpToolsServer::isCloudflare('50.28.10.50'));
check('ipMatches odd prefix', ControllerExtensionOpcMcpToolsServer::ipMatches('192.168.1.130', '192.168.1.128/25') && !ControllerExtensionOpcMcpToolsServer::ipMatches('192.168.1.100', '192.168.1.128/25'));

$db->query("UPDATE setting SET `value` = '0' WHERE `key` = 'module_opc_mcp_tools_status'");
list($code, $raw) = rpc($readKey, 'ping');
check('module disabled -> 404', $code === 404, $raw);
$db->query("UPDATE setting SET `value` = '1' WHERE `key` = 'module_opc_mcp_tools_status'");

echo "\nCode tools\n";
$names = function () use ($writeKey) {
	list(, , $json) = rpc($writeKey, 'tools/list');
	return array_column($json['result']['tools'], 'name');
};
check('code tools are off by default', !in_array('search_code', $names()));
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_optin_groups'");
$db->query("INSERT INTO setting SET store_id = '0', `code` = 'module_opc_mcp_tools', `key` = 'module_opc_mcp_tools_optin_groups', `value` = 'code', serialized = '0'");
$db->query("DELETE FROM modification WHERE code LIKE 'opcmcp\\_%'");
$on = $names();
check('opting in adds 4 tools, names unique', count(array_intersect(array('list_code_files', 'search_code', 'read_code_file', 'save_modification'), $on)) === 4 && count($on) === count(array_unique($on)) && count($on) === 33);

$r = tool($readKey, 'search_code', array('query' => 'class ControllerProductProduct', 'path' => 'catalog/controller'));
check('search_code', !$r['isError'] && $r['data']['matches'][0]['path'] === 'catalog/controller/product/product.php', $r['text']);
$r = tool($readKey, 'read_code_file', array('path' => 'catalog/controller/product/product.php', 'lines' => 5));
check('read_code_file', !$r['isError'] && strpos($r['data']['content'], 'ControllerProductProduct') !== false, $r['text']);
foreach (array('config.php', 'catalog/../config.php', 'system/storage') as $bad) {
	$r = tool($writeKey, 'read_code_file', array('path' => $bad));
	check('read_code_file refuses ' . $bad, $r['isError'], $r['text']);
}

$xml = function ($search, $add, $path = 'catalog/controller/product/product.php') {
	return '<modification><name>Test <script>x</script></name><code>opcmcp_test</code><version>1</version><author>a</author>'
		. '<file path="' . $path . '"><operation><search><![CDATA[' . $search . ']]></search><add position="after"><![CDATA[' . $add . ']]></add></operation></file></modification>';
};
$good = str_replace('<script>x</script>', '&lt;script&gt;x&lt;/script&gt;', $xml('public function index() {', '$mcp_test = 1;'));
$count = function () use ($db) { return (int)$db->query("SELECT COUNT(*) AS c FROM modification WHERE code = 'opcmcp_test'")->row['c']; };

$r = tool($readKey, 'save_modification', array('xml' => $good));
check('save_modification needs a write key', $r['isError'] || $r['text'] === '', $r['raw']);
$r = tool($writeKey, 'save_modification', array('xml' => $good, 'dry_run' => true));
check('dry run shows the diff and writes nothing', !$r['isError'] && strpos(implode('', $r['data']['diff']), '$mcp_test = 1;') !== false && $count() === 0, $r['text']);
$r = tool($writeKey, 'save_modification', array('xml' => $good));
$row = $db->query("SELECT * FROM modification WHERE code = 'opcmcp_test'")->row;
check('saved disabled, name escaped', !$r['isError'] && $row['status'] == 0 && strpos($row['name'], '<') === false, $r['text']);
$db->query("UPDATE modification SET status = 1 WHERE code = 'opcmcp_test'");
$r = tool($writeKey, 'save_modification', array('xml' => $good));
check('update disables again', !$r['isError'] && $count() === 1 && (int)$db->query("SELECT status FROM modification WHERE code = 'opcmcp_test'")->row['status'] === 0, $r['text']);

foreach (array(
	'syntax error'    => $xml('public function index() {', '$x = ;'),
	'missing search'  => $xml('no such line here', '$x = 1;'),
	'protected file'  => $xml('public function index() {', '$x = 1;', 'admin/controller/common/login.php'),
	'config.php'      => $xml('<?php', '$x = 1;', 'catalog/../config.php'),
	'wildcard path'   => $xml('<?php', '$x = 1;', 'catalog/controller/product/*.php'),
) as $label => $bad) {
	$r = tool($writeKey, 'save_modification', array('xml' => str_replace('<script>x</script>', '', $bad)));
	check('save_modification refuses ' . $label, $r['isError'], $r['text']);
}
$db->query("DELETE FROM modification WHERE code LIKE 'opcmcp\\_%'");
$db->query("DELETE FROM setting WHERE `key` = 'module_opc_mcp_tools_optin_groups'");

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
