<?php
namespace OpcMcp;

/**
 * API keys and audit log storage. Keys are stored only as SHA-256 hashes;
 * the plain key is shown once in admin when it is created.
 */
class KeyStore {
	const KEY_PREFIX = 'ocmcp_';

	private $db;
	private $p;

	public function __construct($db, $prefix = null) {
		$this->db = $db;
		$this->p = $prefix !== null ? $prefix : (defined('DB_PREFIX') ? DB_PREFIX : '');
	}

	public function install() {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $this->p . "opc_mcp_tools_key` (
			`key_id` int(11) NOT NULL AUTO_INCREMENT,
			`name` varchar(64) NOT NULL,
			`key_hash` char(64) NOT NULL,
			`key_hint` varchar(16) NOT NULL,
			`permission` varchar(10) NOT NULL DEFAULT 'read',
			`status` tinyint(1) NOT NULL DEFAULT '1',
			`date_added` datetime NOT NULL,
			`date_last_used` datetime DEFAULT NULL,
			`last_ip` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`key_id`),
			UNIQUE KEY `key_hash` (`key_hash`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $this->p . "opc_mcp_tools_log` (
			`log_id` int(11) NOT NULL AUTO_INCREMENT,
			`key_id` int(11) NOT NULL DEFAULT '0',
			`key_name` varchar(64) NOT NULL DEFAULT '',
			`tool` varchar(64) NOT NULL,
			`status` varchar(10) NOT NULL,
			`arguments` mediumtext NOT NULL,
			`before_data` mediumtext NOT NULL,
			`message` varchar(600) NOT NULL DEFAULT '',
			`ip` varchar(45) NOT NULL DEFAULT '',
			`duration_ms` int(11) NOT NULL DEFAULT '0',
			`date_added` datetime NOT NULL,
			PRIMARY KEY (`log_id`),
			KEY `date_added` (`date_added`),
			KEY `tool` (`tool`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8");
	}

	public function uninstall() {
		$this->db->query("DROP TABLE IF EXISTS `" . $this->p . "opc_mcp_tools_key`");
		$this->db->query("DROP TABLE IF EXISTS `" . $this->p . "opc_mcp_tools_log`");
	}

	public static function hash($plainKey) {
		return hash('sha256', (string)$plainKey);
	}

	public static function generate() {
		if (function_exists('random_bytes')) {
			$bytes = random_bytes(24);
		} else {
			$bytes = openssl_random_pseudo_bytes(24);
		}

		return self::KEY_PREFIX . bin2hex($bytes);
	}

	/** @return string the plain key (show once) */
	public function create($name, $permission) {
		$permission = $permission === 'write' ? 'write' : 'read';
		$name = trim((string)$name);

		if ($name === '') {
			$name = 'Key ' . date('Y-m-d H:i');
		}

		$plain = self::generate();

		$this->db->query("INSERT INTO `" . $this->p . "opc_mcp_tools_key` SET
			name = '" . $this->db->escape(substr($name, 0, 64)) . "',
			key_hash = '" . $this->db->escape(self::hash($plain)) . "',
			key_hint = '" . $this->db->escape(substr($plain, -4)) . "',
			permission = '" . $this->db->escape($permission) . "',
			status = '1',
			date_added = NOW()");

		return $plain;
	}

	public function listKeys() {
		return $this->db->query("SELECT key_id, name, key_hint, permission, status, date_added, date_last_used, last_ip FROM `" . $this->p . "opc_mcp_tools_key` ORDER BY key_id")->rows;
	}

	public function setStatus($keyId, $status) {
		$this->db->query("UPDATE `" . $this->p . "opc_mcp_tools_key` SET status = '" . ($status ? 1 : 0) . "' WHERE key_id = '" . (int)$keyId . "'");
	}

	public function setPermission($keyId, $permission) {
		$this->db->query("UPDATE `" . $this->p . "opc_mcp_tools_key` SET permission = '" . ($permission === 'write' ? 'write' : 'read') . "' WHERE key_id = '" . (int)$keyId . "'");
	}

	public function delete($keyId) {
		$this->db->query("DELETE FROM `" . $this->p . "opc_mcp_tools_key` WHERE key_id = '" . (int)$keyId . "'");
	}

	/** @return array|null active key row */
	public function authenticate($plainKey, $ip) {
		$plainKey = trim((string)$plainKey);

		if ($plainKey === '' || strlen($plainKey) > 200) {
			return null;
		}

		$hash = self::hash($plainKey);
		$row = $this->db->query("SELECT key_id, name, key_hash, permission, status FROM `" . $this->p . "opc_mcp_tools_key` WHERE key_hash = '" . $this->db->escape($hash) . "' LIMIT 1")->row;

		if (!$row || !hash_equals($row['key_hash'], $hash) || !(int)$row['status']) {
			return null;
		}

		$this->db->query("UPDATE `" . $this->p . "opc_mcp_tools_key` SET date_last_used = NOW(), last_ip = '" . $this->db->escape(substr((string)$ip, 0, 45)) . "' WHERE key_id = '" . (int)$row['key_id'] . "'");
		unset($row['key_hash']);

		return $row;
	}

	public function log(array $key, $ip, array $entry) {
		$args = Server::encode(self::redactArgs($entry['arguments']));
		$before = $entry['before'] === null ? '' : Server::encode($entry['before']);

		$this->db->query("INSERT INTO `" . $this->p . "opc_mcp_tools_log` SET
			key_id = '" . (int)(isset($key['key_id']) ? $key['key_id'] : 0) . "',
			key_name = '" . $this->db->escape(isset($key['name']) ? substr($key['name'], 0, 64) : '') . "',
			tool = '" . $this->db->escape(substr($entry['tool'], 0, 64)) . "',
			status = '" . $this->db->escape(substr($entry['status'], 0, 10)) . "',
			arguments = '" . $this->db->escape(substr($args, 0, 1000000)) . "',
			before_data = '" . $this->db->escape(substr($before, 0, 4000000)) . "',
			message = '" . $this->db->escape(substr((string)$entry['message'], 0, 600)) . "',
			ip = '" . $this->db->escape(substr((string)$ip, 0, 45)) . "',
			duration_ms = '" . (int)$entry['duration_ms'] . "',
			date_added = NOW()");
	}

	private static function redactArgs($args) {
		return is_array($args) ? $args : array();
	}

	public function logs($limit = 100, $offset = 0, $tool = '', $status = '') {
		$where = array();

		if ($tool !== '') {
			$where[] = "tool = '" . $this->db->escape($tool) . "'";
		}

		if ($status !== '') {
			$where[] = "status = '" . $this->db->escape($status) . "'";
		}

		$sql = "FROM `" . $this->p . "opc_mcp_tools_log`" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

		return array(
			'total' => (int)$this->db->query("SELECT COUNT(*) AS total " . $sql)->row['total'],
			'rows'  => $this->db->query("SELECT * " . $sql . " ORDER BY log_id DESC LIMIT " . (int)$offset . ", " . (int)$limit)->rows,
		);
	}

	public function purgeLogs($days) {
		$this->db->query("DELETE FROM `" . $this->p . "opc_mcp_tools_log` WHERE date_added < DATE_SUB(NOW(), INTERVAL " . max(1, (int)$days) . " DAY)");
	}
}
