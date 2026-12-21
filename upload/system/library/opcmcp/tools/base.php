<?php
namespace OpcMcp\Tools;

use OpcMcp\ToolException;

/**
 * Shared helpers for tool groups. Uses the OpenCart registry (db, config, cache).
 *
 * Text conventions: OpenCart admin stores text fields HTML-escaped
 * (Request::clean -> htmlspecialchars ENT_COMPAT). Tools decode on read (dec)
 * and encode on write (enc) so values round-trip exactly like admin edits.
 */
abstract class Base {
	protected $registry;
	protected $db;
	protected $config;
	protected $p; // DB_PREFIX

	private static $columnCache = array();
	private static $tableCache = array();
	private static $defaultLanguageId = null;

	public function __construct($registry) {
		$this->registry = $registry;
		$this->db = $registry->get('db');
		$this->config = $registry->get('config');
		$this->p = defined('DB_PREFIX') ? DB_PREFIX : '';
	}

	/** @return array list of tool definitions */
	abstract public function definitions();

	// ---------------------------------------------------------------- DB helpers

	protected function rows($sql) {
		$query = $this->db->query($sql);

		return is_object($query) && isset($query->rows) ? $query->rows : array();
	}

	protected function row($sql) {
		$query = $this->db->query($sql);

		return is_object($query) && isset($query->row) ? $query->row : array();
	}

	protected function value($sql, $column) {
		$row = $this->row($sql);

		return isset($row[$column]) ? $row[$column] : null;
	}

	protected function exec($sql) {
		$this->db->query($sql);

		return $this->db->countAffected();
	}

	protected function esc($value) {
		return $this->db->escape((string)$value);
	}

	/** Quoted, escaped table name with prefix. */
	protected function t($table) {
		return '`' . $this->p . $table . '`';
	}

	protected function hasTable($table) {
		$key = $this->p . $table;

		if (!isset(self::$tableCache[$key])) {
			self::$tableCache[$key] = (bool)$this->rows("SHOW TABLES LIKE '" . $this->esc(addcslashes($key, '%_')) . "'");
		}

		return self::$tableCache[$key];
	}

	protected function columns($table) {
		$key = $this->p . $table;

		if (!isset(self::$columnCache[$key])) {
			$cols = array();

			if ($this->hasTable($table)) {
				foreach ($this->rows('SHOW COLUMNS FROM ' . $this->t($table)) as $row) {
					$cols[] = $row['Field'];
				}
			}

			self::$columnCache[$key] = $cols;
		}

		return self::$columnCache[$key];
	}

	protected function hasColumn($table, $column) {
		return in_array($column, $this->columns($table), true);
	}

	// ---------------------------------------------------------------- text helpers

	public static function dec($value) {
		// Exact inverse of enc(): only &amp; &quot; &lt; &gt; are decoded, so other entities round-trip unchanged.
		return $value === null ? null : htmlspecialchars_decode((string)$value, ENT_COMPAT);
	}

	public static function charLen($value) {
		return function_exists('mb_strlen') ? mb_strlen((string)$value, 'UTF-8') : strlen((string)$value);
	}

	public static function enc($value) {
		return htmlspecialchars((string)$value, ENT_COMPAT, 'UTF-8');
	}

	protected function decodeFields(array $row, array $fields) {
		foreach ($fields as $field) {
			if (isset($row[$field])) {
				$row[$field] = self::dec($row[$field]);
			}
		}

		return $row;
	}

	protected function truncate($text, $max) {
		$text = (string)$text;

		if ($max > 0 && strlen($text) > $max) {
			return substr($text, 0, $max) . '... [truncated, ' . strlen($text) . ' bytes total]';
		}

		return $text;
	}

	/** Redact columns whose names look secret. */
	public static function redactRow(array $row) {
		foreach ($row as $key => $value) {
			if (self::isSecretKey($key) && $value !== '' && $value !== null) {
				$row[$key] = '[redacted]';
			}
		}

		return $row;
	}

	public static function isSecretKey($key) {
		return (bool)preg_match('/(^|_)(password|passwd|pass|pwd|salt|secret|token|api_?key|apikey|private_?key|signature|key_hash|license|licence|encryption)($|_)/i', (string)$key);
	}

	/** Stricter check for setting keys: also treats *_key / *_id credentials of payment/shipping/API modules as secret. */
	public static function isSecretSettingKey($key) {
		return self::isSecretKey($key)
			|| (bool)preg_match('/(^|_)(key|merchant|merchant_id|account|username|user|login|vendor|partner|client_id|client_secret|access|auth)($|_)/i', (string)$key)
				&& (bool)preg_match('/^(payment|shipping|fraud|feed|captcha|analytics|module|total|config_mail|config_smtp|advertise|dashboard|openbay|report)_/i', (string)$key);
	}

	// ---------------------------------------------------------------- store context

	protected function defaultLanguageId() {
		if (self::$defaultLanguageId === null) {
			$code = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = 'config_language'", 'value');
			$id = null;

			if ($code !== null) {
				$id = $this->value("SELECT language_id FROM " . $this->t('language') . " WHERE code = '" . $this->esc($code) . "'", 'language_id');
			}

			if (!$id) {
				$id = $this->value("SELECT language_id FROM " . $this->t('language') . " WHERE status = '1' ORDER BY sort_order, language_id LIMIT 1", 'language_id');
			}

			self::$defaultLanguageId = $id ? (int)$id : 1;
		}

		return self::$defaultLanguageId;
	}

	protected function lang(array $args) {
		return !empty($args['language_id']) ? (int)$args['language_id'] : $this->defaultLanguageId();
	}

	protected function languageIds() {
		$ids = array();

		foreach ($this->rows("SELECT language_id FROM " . $this->t('language') . " ORDER BY sort_order, language_id") as $row) {
			$ids[] = (int)$row['language_id'];
		}

		return $ids;
	}

	protected function defaultCurrency() {
		$code = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = 'config_currency'", 'value');

		return $code ? $code : '';
	}

	/** Order status IDs counted as "sales" (processing + complete settings). */
	protected function saleStatusIds() {
		$ids = array();

		foreach (array('config_processing_status', 'config_complete_status') as $key) {
			$value = $this->config ? $this->config->get($key) : null;

			if ($value === null) {
				$raw = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = '" . $this->esc($key) . "'", 'value');
				$value = $raw ? json_decode($raw, true) : array();
			}

			if (is_array($value)) {
				foreach ($value as $id) {
					$ids[] = (int)$id;
				}
			}
		}

		$ids = array_values(array_unique(array_filter($ids)));

		return $ids ? $ids : array(-1);
	}

	protected function seoKeywords($query, $storeId = null) {
		$sql = "SELECT store_id, language_id, keyword FROM " . $this->t('seo_url') . " WHERE `query` = '" . $this->esc($query) . "'";

		if ($storeId !== null) {
			$sql .= " AND store_id = '" . (int)$storeId . "'";
		}

		return $this->rows($sql . " ORDER BY store_id, language_id");
	}

	protected function storeUrl() {
		$url = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = 'config_url'", 'value');

		if (!$url && defined('HTTPS_SERVER')) {
			$url = HTTPS_SERVER;
		}

		return $url ? rtrim($url, '/') . '/' : '';
	}

	// ---------------------------------------------------------------- argument helpers

	protected function arg(array $args, $name, $default = null) {
		return array_key_exists($name, $args) && $args[$name] !== null ? $args[$name] : $default;
	}

	protected function limit(array $args, $default = 20, $max = 100) {
		$limit = isset($args['limit']) ? (int)$args['limit'] : $default;

		return max(1, min($max, $limit));
	}

	protected function offset(array $args) {
		return isset($args['offset']) ? max(0, (int)$args['offset']) : 0;
	}

	protected function dateArg(array $args, $name) {
		if (empty($args[$name])) {
			return null;
		}

		$value = (string)$args[$name];

		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !strtotime($value)) {
			throw new ToolException($name . ' must be a date in YYYY-MM-DD format.');
		}

		return $value;
	}

	protected function dryRun(array $args) {
		return !empty($args['dry_run']);
	}

	/**
	 * Light validation against the tool's inputSchema: required keys, types, enums, bounds.
	 * Unknown keys are rejected so typos do not silently do nothing.
	 */
	public function validate(array $schema, array &$args) {
		$props = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : array();

		foreach (isset($schema['required']) ? $schema['required'] : array() as $req) {
			if (!array_key_exists($req, $args) || $args[$req] === null || $args[$req] === '') {
				throw new ToolException('Missing required argument: ' . $req);
			}
		}

		foreach ($args as $key => $value) {
			if (!isset($props[$key])) {
				throw new ToolException('Unknown argument: ' . $key . '. Allowed: ' . implode(', ', array_keys($props)));
			}

			if ($value === null) {
				continue;
			}

			$args[$key] = $this->coerce($key, $value, $props[$key]);
		}
	}

	private function coerce($key, $value, array $spec) {
		$type = isset($spec['type']) ? $spec['type'] : null;

		switch ($type) {
			case 'integer':
				if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
					$value = (int)$value;
				}

				if (!is_int($value) && !(is_float($value) && floor($value) == $value)) {
					throw new ToolException($key . ' must be an integer.');
				}

				$value = (int)$value;

				if (isset($spec['minimum']) && $value < $spec['minimum']) {
					throw new ToolException($key . ' must be >= ' . $spec['minimum'] . '.');
				}

				if (isset($spec['maximum']) && $value > $spec['maximum']) {
					throw new ToolException($key . ' must be <= ' . $spec['maximum'] . '.');
				}

				return $value;
			case 'number':
				if (is_string($value) && is_numeric($value)) {
					$value = $value + 0;
				}

				if (!is_int($value) && !is_float($value)) {
					throw new ToolException($key . ' must be a number.');
				}

				return $value;
			case 'boolean':
				if ($value === 'true' || $value === 1 || $value === '1') return true;
				if ($value === 'false' || $value === 0 || $value === '0') return false;

				if (!is_bool($value)) {
					throw new ToolException($key . ' must be true or false.');
				}

				return $value;
			case 'string':
				if (is_int($value) || is_float($value)) {
					$value = (string)$value;
				}

				if (!is_string($value)) {
					throw new ToolException($key . ' must be a string.');
				}

				if (isset($spec['enum']) && !in_array($value, $spec['enum'], true)) {
					throw new ToolException($key . ' must be one of: ' . implode(', ', $spec['enum']) . '.');
				}

				if (isset($spec['pattern']) && !preg_match('/' . str_replace('/', '\/', $spec['pattern']) . '/', $value)) {
					throw new ToolException($key . ' has an invalid format.');
				}

				return $value;
			case 'array':
				if (!is_array($value) || ($value && array_keys($value) !== range(0, count($value) - 1))) {
					throw new ToolException($key . ' must be an array.');
				}

				return $value;
			case 'object':
				if (!is_array($value)) {
					throw new ToolException($key . ' must be an object.');
				}

				return $value;
		}

		return $value;
	}

	/** Build a WHERE fragment from a list of conditions. */
	protected function where(array $conditions) {
		$conditions = array_filter($conditions, 'strlen');

		return $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
	}

	protected function clearCacheKeys(array $keys) {
		$cache = $this->registry->get('cache');

		if ($cache) {
			foreach ($keys as $key) {
				try {
					$cache->delete($key);
				} catch (\Exception $e) {
				}
			}
		}
	}
}
