<?php
namespace OpcMcp;

/**
 * Minimal MCP (Model Context Protocol) server over "Streamable HTTP", stateless.
 *
 * - Accepts one JSON-RPC 2.0 message or a batch (array) per POST body.
 * - Responds with application/json (no SSE stream; allowed by the spec).
 * - Tools come from OpcMcp\ToolRegistry. Write tools are hidden and refused for
 *   read-only keys.
 *
 * Compatible with PHP 7.0+.
 */
class Server {
	const VERSION = '1.4.0';
	const LATEST_PROTOCOL = '2025-06-18';

	private static $protocols = array('2025-06-18', '2025-03-26', '2024-11-05');

	/** @var ToolRegistry */
	private $tools;
	/** @var array key_id, key_name, permission, ip */
	private $context;
	/** @var callable|null function(array $entry) */
	private $logger;
	private $logReads;
	private $maxResponseBytes;
	/** @var callable|null function(bool $on) marks database writes as coming from this MCP key */
	private $actor;

	public function __construct(ToolRegistry $tools, array $context, $logger = null, array $options = array()) {
		$this->tools = $tools;
		$this->context = $context;
		$this->logger = $logger;
		$this->logReads = !empty($options['log_reads']);
		$this->actor = isset($options['actor']) && is_callable($options['actor']) ? $options['actor'] : null;
		$this->maxResponseBytes = isset($options['max_response_bytes']) ? (int)$options['max_response_bytes'] : 400000;
	}

	/**
	 * @param string $body raw POST body
	 * @return array array(int $httpStatus, string|null $jsonBody)
	 */
	public function handle($body) {
		$payload = json_decode($body, true);

		if ($payload === null && json_last_error() !== JSON_ERROR_NONE) {
			return array(400, self::encode(self::error(null, -32700, 'Parse error: body must be JSON')));
		}

		if (!is_array($payload) || !$payload) {
			return array(400, self::encode(self::error(null, -32600, 'Invalid Request')));
		}

		$isBatch = array_keys($payload) === range(0, count($payload) - 1);
		$messages = $isBatch ? $payload : array($payload);

		if (count($messages) > 20) {
			return array(400, self::encode(self::error(null, -32600, 'Batch too large (max 20 messages).')));
		}
		$responses = array();

		foreach ($messages as $message) {
			$response = $this->dispatch($message);

			if ($response !== null) {
				$responses[] = $response;
			}
		}

		if (!$responses) {
			// Only notifications / responses were received.
			return array(202, null);
		}

		return array(200, self::encode($isBatch ? $responses : $responses[0]));
	}

	private function dispatch($message) {
		if (!is_array($message) || !isset($message['jsonrpc']) || $message['jsonrpc'] !== '2.0') {
			return self::error(isset($message['id']) ? $message['id'] : null, -32600, 'Invalid Request');
		}

		$hasId = array_key_exists('id', $message);
		$id = $hasId ? $message['id'] : null;

		// A client response (to a server request) — nothing to do in a stateless server.
		if (!isset($message['method'])) {
			return null;
		}

		$method = (string)$message['method'];
		$params = isset($message['params']) && is_array($message['params']) ? $message['params'] : array();

		// Notifications never get a response.
		if (!$hasId) {
			return null;
		}

		try {
			switch ($method) {
				case 'initialize':
					return self::result($id, $this->initialize($params));
				case 'ping':
					return self::result($id, new \stdClass());
				case 'tools/list':
					return self::result($id, array('tools' => $this->tools->listTools($this->canWrite())));
				case 'tools/call':
					return self::result($id, $this->callTool($params));
				case 'resources/list':
					return self::result($id, array('resources' => array()));
				case 'resources/templates/list':
					return self::result($id, array('resourceTemplates' => array()));
				case 'prompts/list':
					return self::result($id, array('prompts' => array()));
				default:
					return self::error($id, -32601, 'Method not found: ' . $method);
			}
		} catch (\Exception $e) {
			return self::error($id, -32603, 'Internal error: ' . $e->getMessage());
		} catch (\Throwable $e) {
			return self::error($id, -32603, 'Internal error: ' . $e->getMessage());
		}
	}

	private function initialize(array $params) {
		$requested = isset($params['protocolVersion']) ? (string)$params['protocolVersion'] : '';
		$version = in_array($requested, self::$protocols, true) ? $requested : self::LATEST_PROTOCOL;

		return array(
			'protocolVersion' => $version,
			'capabilities'    => array('tools' => array('listChanged' => false)),
			'serverInfo'      => array('name' => 'opc-mcp-tools', 'title' => 'OpenCart OPC MCP Tools', 'version' => self::VERSION),
			'instructions'    => 'Tools for managing an OpenCart 3.0.x store (products, categories, orders, customers, SEO URLs, information pages, settings, reports). '
				. 'Access level of this key: ' . $this->context['permission'] . '. '
				. 'Monetary values are raw numbers in the store default currency unless currency_code says otherwise. '
				. 'Write tools support dry_run=true to preview the change; every write is recorded in the store audit log. '
				. 'Prefer specific tools over run_select_query.',
		);
	}

	private function callTool(array $params) {
		if (!isset($params['name']) || !is_string($params['name'])) {
			throw new \InvalidArgumentException('tools/call requires params.name');
		}

		$name = $params['name'];
		$args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
		$tool = $this->tools->get($name);

		if (!$tool) {
			return self::toolError('Unknown tool: ' . $name);
		}

		if ($tool['write'] && !$this->canWrite()) {
			$this->log($name, $args, 'denied', 'Key is read-only', null, 0);

			return self::toolError('This API key is read-only. Write tools are not allowed.');
		}

		$started = microtime(true);
		$audit = array('before' => null);

		try {
			$data = $this->callWithActor($tool['write'], $name, $args, $audit); // $args is coerced in place (e.g. "false" -> false)
			$ms = (int)round((microtime(true) - $started) * 1000);

			if ($tool['write'] || $this->logReads) {
				$dry = !empty($args['dry_run']);
				$this->log($name, $args, $dry ? 'dry_run' : 'ok', '', $audit['before'], $ms);
			}

			return array('content' => array(array('type' => 'text', 'text' => $this->encodeData($data))));
		} catch (ToolException $e) {
			$ms = (int)round((microtime(true) - $started) * 1000);
			$this->log($name, $args, 'error', $e->getMessage(), $audit['before'], $ms);

			return self::toolError($e->getMessage());
		} catch (\Exception $e) {
			$ms = (int)round((microtime(true) - $started) * 1000);
			$message = self::cleanDbError($e->getMessage());
			$this->log($name, $args, 'error', $message, $audit['before'], $ms);

			return self::toolError('Tool failed: ' . $message);
		} catch (\Throwable $e) {
			$ms = (int)round((microtime(true) - $started) * 1000);
			$message = get_class($e) . ': ' . self::cleanDbError($e->getMessage());
			$this->log($name, $args, 'error', $message, $audit['before'], $ms);

			return self::toolError('Tool failed: ' . $message);
		}
	}

	/** Write tools run with the MCP key named in the database session, so SQL triggers can say who changed a row. */
	private function callWithActor($write, $name, array &$args, array &$audit) {
		$on = $write && $this->actor;

		if ($on) {
			$this->markActor(true);
		}

		try {
			return $this->tools->call($name, $args, $audit);
		} finally {
			if ($on) {
				$this->markActor(false);
			}
		}
	}

	private function markActor($on) {
		try {
			call_user_func($this->actor, $on);
		} catch (\Exception $e) {
			// attribution is best effort
		}
	}

	private function encodeData($data) {
		$json = self::encodePretty($data);

		if (strlen($json) > $this->maxResponseBytes) {
			$json = substr($json, 0, $this->maxResponseBytes)
				. "\n... [TRUNCATED: response exceeded " . $this->maxResponseBytes . ' bytes. Use limit/offset or narrower filters.]';
		}

		return $json;
	}

	private function canWrite() {
		return isset($this->context['permission']) && $this->context['permission'] === 'write';
	}

	private function log($tool, array $args, $status, $message, $before, $ms) {
		if (!$this->logger) {
			return;
		}

		try {
			call_user_func($this->logger, array(
				'tool'        => $tool,
				'arguments'   => $args,
				'status'      => $status,
				'message'     => $message,
				'before'      => $before,
				'duration_ms' => $ms,
			));
		} catch (\Exception $e) {
			// Logging must never break a tool call.
		}
	}

	/** Keep "Error: ... | Error No: ..." and drop the SQL text OpenCart appends to DB exceptions. */
	public static function cleanDbError($message) {
		$parts = explode('<br />', (string)$message);
		$message = implode(' | ', array_slice($parts, 0, 2));

		return strlen($message) > 600 ? substr($message, 0, 600) . '...' : $message;
	}

	private static function result($id, $result) {
		return array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
	}

	public static function error($id, $code, $message) {
		return array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $message));
	}

	private static function toolError($message) {
		return array('content' => array(array('type' => 'text', 'text' => $message)), 'isError' => true);
	}

	private static function flags() {
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

		if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
			$flags |= JSON_INVALID_UTF8_SUBSTITUTE;
		} elseif (defined('JSON_PARTIAL_OUTPUT_ON_ERROR')) {
			$flags |= JSON_PARTIAL_OUTPUT_ON_ERROR;
		}

		return $flags;
	}

	public static function encode($value) {
		$json = json_encode($value, self::flags());

		return $json === false ? '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"JSON encode failed"}}' : $json;
	}

	public static function encodePretty($value) {
		$json = json_encode($value, self::flags() | JSON_PRETTY_PRINT);

		return $json === false ? '{"error":"JSON encode failed: ' . json_last_error_msg() . '"}' : $json;
	}
}
