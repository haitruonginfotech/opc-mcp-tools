<?php
/**
 * MCP endpoint: index.php?route=extension/opc_mcp_tools/server
 *
 * Auth: "Authorization: Bearer <key>", "X-MCP-Key: <key>", or "&key=<key>" in the URL
 * (URL keys can be disabled in admin). Configure keys in Admin > Extensions > Modules > OPC MCP Tools.
 */
class ControllerExtensionOpcMcpToolsServer extends Controller {
	const MAX_BODY_BYTES = 1048576;

	public function index() {
		if (!$this->config->get('module_opc_mcp_tools_status')) {
			return $this->plain(404, 'Not Found');
		}

		$method = isset($this->request->server['REQUEST_METHOD']) ? strtoupper($this->request->server['REQUEST_METHOD']) : 'GET';

		if ($method === 'OPTIONS') {
			if (!headers_sent()) {
				header('Allow: POST, OPTIONS');
			}

			return $this->plain(204, '');
		}

		if ($method !== 'POST') {
			// Stateless server: no SSE stream (GET) and no sessions to DELETE.
			$this->response->addHeader('Allow: POST');

			return $this->json(405, \OpcMcp\Server::error(null, -32000, 'Method not allowed. This MCP endpoint accepts POST (Streamable HTTP, JSON responses).'));
		}

		$ip = $this->clientIp();

		if (!$this->ipAllowed($ip)) {
			return $this->json(403, \OpcMcp\Server::error(null, -32001, 'Forbidden: IP ' . $ip . ' is not in the allow list.'));
		}

		$keys = new \OpcMcp\KeyStore($this->db);
		$key = null;

		try {
			$key = $keys->authenticate($this->presentedKey(), $ip);
		} catch (\Exception $e) {
			return $this->json(500, \OpcMcp\Server::error(null, -32603, 'OPC MCP Tools tables are missing. Re-install the module in Admin > Extensions > Modules.'));
		}

		if (!$key) {
			return $this->json(401, \OpcMcp\Server::error(null, -32001, 'Unauthorized: missing or invalid API key.'));
		}

		$body = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);

		if (strlen($body) > self::MAX_BODY_BYTES) {
			return $this->json(413, \OpcMcp\Server::error(null, -32600, 'Request body too large.'));
		}

		$registry = $this->registry;
		$tools = new \OpcMcp\ToolRegistry(\OpcMcp\Groups::instances($registry, $this->config->get('module_opc_mcp_tools_disabled_groups'), $this->config->get('module_opc_mcp_tools_optin_groups')));

		$context = array('key_id' => (int)$key['key_id'], 'key_name' => $key['name'], 'permission' => $key['permission'], 'ip' => $ip);
		$logger = function (array $entry) use ($keys, $key, $ip) {
			$keys->log($key, $ip, $entry);
		};

		$options = array('log_reads' => (bool)$this->config->get('module_opc_mcp_tools_log_reads'));

		if ($this->config->get('module_opc_mcp_tools_audit_triggers')) {
			$db = $this->db;
			$keyId = (int)$key['key_id'];
			$keyName = $key['name'];
			$options['actor'] = function ($on) use ($db, $keyId, $keyName) {
				$db->query(\OpcMcp\Audit::actorSql($db, $on ? $keyId : 0, $keyName));
			};
		}

		$server = new \OpcMcp\Server($tools, $context, $logger, $options);

		// Keep PHP notices/warnings out of the JSON body; write them to the OpenCart error log instead.
		$log = $this->log;
		set_error_handler(function ($code, $message, $file, $line) use ($log) {
			if (error_reporting() & $code) {
				$log->write('OPC MCP Tools PHP notice: ' . $message . ' in ' . $file . ' on line ' . $line);
			}

			return true;
		});

		ob_start();

		try {
			list($status, $json) = $server->handle($body);
		} catch (\Exception $e) {
			$status = 500;
			$json = \OpcMcp\Server::encode(\OpcMcp\Server::error(null, -32603, 'Internal error'));
			$this->log->write('OPC MCP Tools error: ' . $e->getMessage());
		} catch (\Throwable $e) {
			$status = 500;
			$json = \OpcMcp\Server::encode(\OpcMcp\Server::error(null, -32603, 'Internal error'));
			$this->log->write('OPC MCP Tools error: ' . get_class($e) . ': ' . $e->getMessage());
		}

		$stray = ob_get_clean();
		restore_error_handler();

		if ($stray !== '' && $stray !== false) {
			$this->log->write('OPC MCP Tools discarded stray output: ' . substr($stray, 0, 500));
		}

		if (mt_rand(1, 200) === 1) {
			$keys->purgeLogs($this->config->get('module_opc_mcp_tools_log_days') ? (int)$this->config->get('module_opc_mcp_tools_log_days') : 90);
		}

		if ($json === null) {
			return $this->plain($status, '');
		}

		$this->status($status);
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($json);
	}

	private function presentedKey() {
		$auth = '';

		foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $name) {
			if (!empty($_SERVER[$name])) {
				$auth = $_SERVER[$name];
				break;
			}
		}

		if ($auth === '' && function_exists('getallheaders')) {
			foreach (getallheaders() as $name => $value) {
				if (strtolower($name) === 'authorization') {
					$auth = $value;
					break;
				}
			}
		}

		if ($auth !== '' && preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m)) {
			return $m[1];
		}

		if (!empty($_SERVER['HTTP_X_MCP_KEY'])) {
			return trim($_SERVER['HTTP_X_MCP_KEY']);
		}

		if ($this->config->get('module_opc_mcp_tools_url_key') && isset($_GET['key'])) {
			return trim((string)$_GET['key']);
		}

		return '';
	}

	private function clientIp() {
		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

		// Only trust CF-Connecting-IP when the TCP peer really is Cloudflare; otherwise the header can be forged.
		if ($this->config->get('module_opc_mcp_tools_trust_cf') && !empty($_SERVER['HTTP_CF_CONNECTING_IP']) && self::isCloudflare($ip)) {
			$cf = trim($_SERVER['HTTP_CF_CONNECTING_IP']);

			if (filter_var($cf, FILTER_VALIDATE_IP)) {
				$ip = $cf;
			}
		}

		return $ip;
	}

	private function ipAllowed($ip) {
		$list = trim((string)$this->config->get('module_opc_mcp_tools_ip_allowlist'));

		if ($list === '') {
			return true;
		}

		foreach (preg_split('/[\s,]+/', $list) as $entry) {
			$entry = trim($entry);

			if ($entry !== '' && self::ipMatches($ip, $entry)) {
				return true;
			}
		}

		return false;
	}

	/** Published Cloudflare edge ranges (https://www.cloudflare.com/ips/). */
	private static $cloudflare = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	public static function isCloudflare($ip) {
		foreach (self::$cloudflare as $range) {
			if (self::ipMatches($ip, $range)) {
				return true;
			}
		}

		return false;
	}

	/** Exact IP or CIDR match (IPv4 and IPv6). Invalid rules never match. */
	public static function ipMatches($ip, $rule) {
		if (strpos($rule, '/') === false) {
			$a = @inet_pton($ip);
			$b = @inet_pton($rule);

			return $a !== false && $b !== false && $a === $b;
		}

		list($subnet, $bits) = explode('/', $rule, 2);
		$ipBin = @inet_pton($ip);
		$subnetBin = @inet_pton($subnet);

		if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin) || !ctype_digit($bits) || (int)$bits > strlen($ipBin) * 8) {
			return false;
		}

		$bits = (int)$bits;
		$bytes = intdiv($bits, 8);
		$rest = $bits % 8;

		if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
			return false;
		}

		if ($rest === 0) {
			return true;
		}

		$mask = chr((0xff << (8 - $rest)) & 0xff);

		return (ord($ipBin[$bytes]) & ord($mask)) === (ord($subnetBin[$bytes]) & ord($mask));
	}

	private function status($code) {
		$texts = array(200 => 'OK', 202 => 'Accepted', 204 => 'No Content', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 413 => 'Payload Too Large', 500 => 'Internal Server Error');
		$protocol = isset($_SERVER['SERVER_PROTOCOL']) && $_SERVER['SERVER_PROTOCOL'] ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';

		$this->response->addHeader($protocol . ' ' . $code . ' ' . (isset($texts[$code]) ? $texts[$code] : ''));
	}

	private function json($code, array $payload) {
		$this->status($code);
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');

		if ($code === 401) {
			$this->response->addHeader('WWW-Authenticate: Bearer realm="opencart-mcp"');
		}

		$this->response->setOutput(\OpcMcp\Server::encode($payload));
	}

	private function plain($code, $text) {
		if ($text === '') {
			// OpenCart's Response::output() sends no headers when the body is empty, so set the status directly.
			if (!headers_sent()) {
				http_response_code($code);
			}

			$this->response->setOutput('');

			return;
		}

		$this->status($code);
		$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
		$this->response->setOutput($text);
	}
}
