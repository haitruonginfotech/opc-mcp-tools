<?php
namespace OpcMcp;

/**
 * Audit trail: who changed what, when and from where.
 *
 * Layer A (PHP): OpenCart admin events record admin actions (settings, extensions, OCMOD, users, API,
 *                logins, file manager, backups, script-like content) in `opc_mcp_tools_audit`.
 * Layer B (SQL): AFTER INSERT/UPDATE/DELETE triggers record changes to sensitive tables in
 *                `opc_mcp_tools_audit_db`, whoever made them (admin, MCP, a script, phpMyAdmin).
 * Layer C:       findings() cross-checks A and B (and the MCP activity log). A database change with no matching
 *                admin or MCP action was not made through this site's own code paths.
 *
 * Everything here fails open: an error never breaks the admin or an MCP call. Secret values are never stored,
 * only a SHA-256 and the length. findings() is static and takes a query callable so the CLI monitor reuses it.
 */
class Audit {
	const EVENT_CODE = 'opc_mcp_tools_audit';
	const ROUTE = 'extension/module/opc_mcp_tools';
	const T_LOG = 'opc_mcp_tools_audit';
	const T_DB = 'opc_mcp_tools_audit_db';
	const TRIGGER_PREFIX = 'opcaud_';
	const SCRIPT_RE = '<[[:space:]]*script|&lt;[[:space:]]*script|javascript:|document[.]write|eval[(]|atob[(]|fromcharcode|data-gtmsrc|<[[:space:]]*iframe|&lt;[[:space:]]*iframe';

	/** Full admin routes recorded when the request reaches them (detected through the language event). */
	private static $routes = array(
		'marketplace/installer/upload'      => 'installer.upload',
		'marketplace/install/unzip'         => 'installer.unzip',
		'marketplace/install/move'          => 'installer.move',
		'marketplace/install/xml'           => 'installer.xml',
		'marketplace/install/remove'        => 'installer.remove',
		'marketplace/modification/refresh'  => 'modification.refresh',
		'marketplace/modification/clear'    => 'modification.clear',
		'marketplace/modification/clearlog' => 'modification.clearlog',
		'tool/backup/import'                => 'backup.import',
		'tool/backup/export'                => 'backup.export',
		'common/filemanager/upload'         => 'file.upload',
		'common/filemanager/delete'         => 'file.delete',
		'common/filemanager/folder'         => 'file.folder',
		'tool/log/clear'                    => 'log.clear',
	);

	private static $models = array(
		'setting/setting' => array('editSetting', 'editSettingValue', 'deleteSetting'),
		'setting/extension' => array('install', 'uninstall', 'addExtensionInstall'),
		'setting/modification' => array('addModification', 'deleteModification', 'enableModification', 'disableModification'),
		'setting/event' => array('addEvent', 'deleteEvent', 'enableEvent', 'disableEvent', 'deleteEventByCode'),
		'setting/module' => array('addModule', 'editModule', 'deleteModule'),
		'user/user' => array('addUser', 'editUser', 'editPassword', 'deleteUser', 'addLoginAttempt', 'deleteLoginAttempts'),
		'user/user_group' => array('addUserGroup', 'editUserGroup', 'deleteUserGroup', 'addPermission', 'removePermission'),
		'user/api' => array('addApi', 'editApi', 'deleteApi'),
		'design/layout' => array('addLayout', 'editLayout', 'deleteLayout'),
		'catalog/information' => array('addInformation', 'editInformation'),
		'catalog/product' => array('addProduct', 'editProduct'),
		'catalog/category' => array('addCategory', 'editCategory'),
	);

	/** Tables watched by SQL triggers. `scan` marks tables logged only when the new text holds script-like code. */
	private static $watch = array(
		array('table' => 'setting', 'pk' => 'setting_id', 'detail' => "CONCAT({R}.`code`,'.',{R}.`key`,' store=',{R}.`store_id`)", 'hash' => '{R}.`value`', 'cond' => array('value', 'code', 'key', 'store_id'), 'cols' => array('setting_id', 'code', 'key', 'value', 'store_id'), 'skip' => "{R}.`code` <> 'module_opc_mcp_tools'"),
		array('table' => 'extension', 'pk' => 'extension_id', 'detail' => "CONCAT({R}.`type`,'/',{R}.`code`)", 'hash' => "CONCAT({R}.`type`,'/',{R}.`code`)", 'cond' => array('type', 'code'), 'cols' => array('extension_id', 'type', 'code')),
		array('table' => 'extension_install', 'pk' => 'extension_install_id', 'detail' => '{R}.`filename`', 'hash' => '{R}.`filename`', 'cond' => array('filename'), 'cols' => array('extension_install_id', 'filename')),
		array('table' => 'modification', 'pk' => 'modification_id', 'detail' => "CONCAT({R}.`code`,' st=',{R}.`status`)", 'hash' => '{R}.`xml`', 'cond' => array('xml', 'status', 'code'), 'cols' => array('modification_id', 'code', 'status', 'xml')),
		array('table' => 'event', 'pk' => 'event_id', 'detail' => "CONCAT({R}.`code`,' ',LEFT({R}.`trigger`,120),' -> ',LEFT({R}.`action`,120),' st=',{R}.`status`)", 'hash' => "CONCAT({R}.`trigger`,'|',{R}.`action`,'|',{R}.`status`)", 'cond' => array('trigger', 'action', 'status', 'code'), 'cols' => array('event_id', 'code', 'trigger', 'action', 'status')),
		array('table' => 'module', 'pk' => 'module_id', 'detail' => "CONCAT({R}.`code`,' ',{R}.`name`)", 'hash' => '{R}.`setting`', 'cond' => array('setting', 'code', 'name'), 'cols' => array('module_id', 'code', 'name', 'setting')),
		array('table' => 'layout_module', 'pk' => 'layout_module_id', 'detail' => "CONCAT('layout=',{R}.`layout_id`,' ',{R}.`code`,' ',{R}.`position`)", 'hash' => '{R}.`code`', 'cond' => array('layout_id', 'code', 'position'), 'cols' => array('layout_module_id', 'layout_id', 'code', 'position')),
		array('table' => 'user', 'pk' => 'user_id', 'detail' => "CONCAT({R}.`username`,' grp=',{R}.`user_group_id`,' st=',{R}.`status`,' ',{R}.`email`)", 'hash' => "CONCAT({R}.`password`,'|',{R}.`salt`,'|',{R}.`user_group_id`,'|',{R}.`status`)", 'cond' => array('username', 'password', 'salt', 'user_group_id', 'status', 'email', 'code'), 'cols' => array('user_id', 'username', 'password', 'salt', 'user_group_id', 'status', 'email', 'code')),
		array('table' => 'user_group', 'pk' => 'user_group_id', 'detail' => '{R}.`name`', 'hash' => '{R}.`permission`', 'cond' => array('name', 'permission'), 'cols' => array('user_group_id', 'name', 'permission')),
		array('table' => 'api', 'pk' => 'api_id', 'detail' => "CONCAT({R}.`username`,' st=',{R}.`status`)", 'hash' => "CONCAT({R}.`key`,'|',{R}.`status`)", 'cond' => array('username', 'key', 'status'), 'cols' => array('api_id', 'username', 'key', 'status')),
		array('table' => 'api_ip', 'pk' => 'api_ip_id', 'detail' => '{R}.`ip`', 'hash' => '{R}.`ip`', 'cond' => array('ip', 'api_id'), 'cols' => array('api_ip_id', 'ip', 'api_id')),
		array('table' => 'product_description', 'pk' => 'product_id', 'detail' => "CONCAT('product_id=',{R}.`product_id`,' lang=',{R}.`language_id`)", 'hash' => '{R}.`description`', 'scan' => true, 'no_delete' => true, 'cols' => array('product_id', 'language_id', 'description')),
		array('table' => 'category_description', 'pk' => 'category_id', 'detail' => "CONCAT('category_id=',{R}.`category_id`,' lang=',{R}.`language_id`)", 'hash' => '{R}.`description`', 'scan' => true, 'no_delete' => true, 'cols' => array('category_id', 'language_id', 'description')),
		array('table' => 'information_description', 'pk' => 'information_id', 'detail' => "CONCAT('information_id=',{R}.`information_id`,' lang=',{R}.`language_id`)", 'hash' => '{R}.`description`', 'scan' => true, 'no_delete' => true, 'cols' => array('information_id', 'language_id', 'description')),
	);

	private static $seen = array();
	private static $cloudflare = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	private $registry;
	private $db;
	private $p;

	public function __construct($registry) {
		$this->registry = $registry;
		$this->db = $registry->get('db');
		$this->p = defined('DB_PREFIX') ? DB_PREFIX : '';
	}

	// ------------------------------------------------------------------ definitions

	/** @return array list of array(trigger, action) rows for the OpenCart event table */
	public static function eventDefs() {
		$list = array();

		foreach (self::$models as $model => $methods) {
			foreach ($methods as $method) {
				$list[] = array('admin/model/' . $model . '/' . $method . '/before', self::ROUTE . '/auditModel');
			}
		}

		foreach (array_unique(array_map(function ($full) { return substr($full, 0, strrpos($full, '/')); }, array_keys(self::$routes))) as $base) {
			$list[] = array('admin/language/' . $base . '/before', self::ROUTE . '/auditLang');
		}

		return $list;
	}

	/** @return string[] names of the tables the SQL triggers watch */
	public static function watchedTables() {
		return array_map(function ($spec) { return $spec['table']; }, self::$watch);
	}

	/** @return string[] expected trigger names for the given tables (all watched tables when null) */
	public static function triggerNames($tables = null) {
		$names = array();

		foreach (self::$watch as $spec) {
			if ($tables !== null && !in_array($spec['table'], $tables, true)) {
				continue;
			}

			foreach (empty($spec['no_delete']) ? array('ai', 'au', 'ad') : array('ai', 'au') as $suffix) {
				$names[] = self::TRIGGER_PREFIX . $spec['table'] . '_' . $suffix;
			}
		}

		return $names;
	}

	// ------------------------------------------------------------------ schema

	public function tablesExist() {
		foreach (array(self::T_LOG, self::T_DB) as $table) {
			if (!$this->db->query("SHOW TABLES LIKE '" . $this->db->escape(addcslashes($this->p . $table, '%_')) . "'")->num_rows) {
				return false;
			}
		}

		return true;
	}

	public function installTables() {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $this->p . self::T_LOG . "` (
			`audit_id` int(11) NOT NULL AUTO_INCREMENT,
			`date_added` datetime NOT NULL,
			`user_id` int(11) NOT NULL DEFAULT '0',
			`username` varchar(64) NOT NULL DEFAULT '',
			`ip` varchar(45) NOT NULL DEFAULT '',
			`remote_addr` varchar(45) NOT NULL DEFAULT '',
			`cf_ip` varchar(45) NOT NULL DEFAULT '',
			`user_agent` varchar(255) NOT NULL DEFAULT '',
			`route` varchar(128) NOT NULL DEFAULT '',
			`event` varchar(64) NOT NULL,
			`target` varchar(250) NOT NULL DEFAULT '',
			`old_sha256` char(64) NOT NULL DEFAULT '',
			`new_sha256` char(64) NOT NULL DEFAULT '',
			`old_len` int(11) NOT NULL DEFAULT '0',
			`new_len` int(11) NOT NULL DEFAULT '0',
			`old_preview` text NOT NULL,
			`new_preview` text NOT NULL,
			`flags` varchar(64) NOT NULL DEFAULT '',
			`alerted` tinyint(1) NOT NULL DEFAULT '0',
			PRIMARY KEY (`audit_id`),
			KEY `date_added` (`date_added`),
			KEY `event` (`event`),
			KEY `username` (`username`),
			KEY `ip` (`ip`),
			KEY `alerted` (`alerted`,`date_added`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $this->p . self::T_DB . "` (
			`id` bigint(20) NOT NULL AUTO_INCREMENT,
			`ts` datetime NOT NULL,
			`db_user` varchar(100) NOT NULL DEFAULT '',
			`conn_user` varchar(100) NOT NULL DEFAULT '',
			`conn_id` int(11) NOT NULL DEFAULT '0',
			`tbl` varchar(64) NOT NULL,
			`action` varchar(10) NOT NULL,
			`pk` varchar(64) NOT NULL DEFAULT '',
			`detail` varchar(450) NOT NULL DEFAULT '',
			`old_sha256` char(64) DEFAULT NULL,
			`new_sha256` char(64) DEFAULT NULL,
			`flags` varchar(32) NOT NULL DEFAULT '',
			`actor` varchar(120) NOT NULL DEFAULT '',
			PRIMARY KEY (`id`),
			KEY `ts` (`ts`),
			KEY `tbl_ts` (`tbl`,`ts`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8");
	}

	/** Drops the tables and the triggers. Only used by uninstall. */
	public function uninstall() {
		$this->removeEvents();
		$this->removeTriggers();
		$this->db->query("DROP TABLE IF EXISTS `" . $this->p . self::T_LOG . "`");
		$this->db->query("DROP TABLE IF EXISTS `" . $this->p . self::T_DB . "`");
	}

	// ------------------------------------------------------------------ events

	/** Registers the hooks; keeps existing rows. Direct SQL so the hooks do not log their own setup row by row. */
	public function addEvents() {
		$withOrder = $this->hasColumn('event', 'sort_order');
		$added = 0;

		foreach (self::eventDefs() as $def) {
			$exists = $this->db->query("SELECT event_id FROM `" . $this->p . "event` WHERE `code` = '" . self::EVENT_CODE . "' AND `trigger` = '" . $this->db->escape($def[0]) . "' LIMIT 1");

			if (!$exists->num_rows) {
				$this->db->query("INSERT INTO `" . $this->p . "event` SET `code` = '" . self::EVENT_CODE . "', `trigger` = '" . $this->db->escape($def[0]) . "', `action` = '" . $this->db->escape($def[1]) . "', `status` = '1'" . ($withOrder ? ", `sort_order` = '0'" : ''));
				$added++;
			}
		}

		$this->db->query("UPDATE `" . $this->p . "event` SET `status` = '1' WHERE `code` = '" . self::EVENT_CODE . "'");

		return $added;
	}

	public function removeEvents() {
		$this->db->query("DELETE FROM `" . $this->p . "event` WHERE `code` = '" . self::EVENT_CODE . "'");
	}

	/** @return int number of active hook rows */
	public function activeEvents() {
		return (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . "event` WHERE `code` = '" . self::EVENT_CODE . "' AND `status` = '1'")->row['n'];
	}

	// ------------------------------------------------------------------ triggers

	/** @return array array('ok' => string[], 'failed' => array(name => message), 'skipped' => array(table => reason)) */
	public function installTriggers() {
		$result = array('ok' => array(), 'failed' => array(), 'skipped' => array());

		foreach (self::$watch as $spec) {
			if (!$this->hasTable($spec['table'])) {
				$result['skipped'][$spec['table']] = 'table not found';
				continue;
			}

			$missing = array_diff($spec['cols'], $this->columns($spec['table']));

			if ($missing) {
				$result['skipped'][$spec['table']] = 'missing columns: ' . implode(', ', $missing);
				continue;
			}

			foreach (empty($spec['no_delete']) ? array('ai', 'au', 'ad') : array('ai', 'au') as $suffix) {
				$name = self::TRIGGER_PREFIX . $spec['table'] . '_' . $suffix;

				try {
					$this->db->query("DROP TRIGGER IF EXISTS `" . $name . "`");
					$this->db->query($this->triggerSql($spec, $suffix, $name));
					$result['ok'][] = $name;
				} catch (\Exception $e) {
					$result['failed'][$name] = self::cleanError($e->getMessage());
				}
			}
		}

		return $result;
	}

	public function removeTriggers() {
		$count = 0;

		foreach (self::triggerNames() as $name) {
			try {
				$this->db->query("DROP TRIGGER IF EXISTS `" . $name . "`");
				$count++;
			} catch (\Exception $e) {
				// no TRIGGER privilege: nothing to remove here
			}
		}

		return $count;
	}

	/** @return string[] trigger names that exist now */
	public function installedTriggers() {
		try {
			$rows = $this->db->query("SHOW TRIGGERS WHERE `Trigger` LIKE '" . self::TRIGGER_PREFIX . "%'")->rows;
		} catch (\Exception $e) {
			return array();
		}

		$names = array();

		foreach ($rows as $row) {
			$names[] = $row['Trigger'];
		}

		return $names;
	}

	/** @return int how many triggers a full install creates on this database */
	public function expectedTriggers() {
		$tables = array();

		foreach (self::watchedTables() as $table) {
			if ($this->hasTable($table)) {
				$tables[] = $table;
			}
		}

		return count(self::triggerNames($tables));
	}

	private function triggerSql($spec, $suffix, $name) {
		$table = $this->p . $spec['table'];
		$new = function ($tpl) { return str_replace('{R}', 'NEW', $tpl); };
		$old = function ($tpl) { return str_replace('{R}', 'OLD', $tpl); };
		$hash = function ($expr) { return "SHA2(IFNULL(" . $expr . ",''),256)"; };
		$flag = function ($expr) { return "IF(LOWER(IFNULL(" . $expr . ",'')) REGEXP '" . Audit::SCRIPT_RE . "','script','')"; };

		$when = array('ai' => 'INSERT', 'au' => 'UPDATE', 'ad' => 'DELETE');
		$row = $suffix === 'ad' ? $old : $new;

		$pk = $row('{R}.`' . $spec['pk'] . '`');
		$detail = 'LEFT(IFNULL(' . $row($spec['detail']) . ",''),440)";
		$oldHash = $suffix === 'ai' ? 'NULL' : $hash($old($spec['hash']));
		$newHash = $suffix === 'ad' ? 'NULL' : $hash($new($spec['hash']));
		$flags = $flag($row($spec['hash']));

		$insert = "INSERT INTO `" . $this->p . self::T_DB . "` (`ts`,`db_user`,`conn_user`,`conn_id`,`tbl`,`action`,`pk`,`detail`,`old_sha256`,`new_sha256`,`flags`,`actor`) "
			. "VALUES (NOW(),CURRENT_USER(),USER(),CONNECTION_ID(),'" . $spec['table'] . "','" . $when[$suffix] . "'," . $pk . ',' . $detail . ',' . $oldHash . ',' . $newHash . ',' . $flags . ",IFNULL(LEFT(@opcmcp_actor,120),''));";

		$condition = '';

		if (!empty($spec['scan'])) {
			$condition = $flag($row($spec['hash'])) . " <> ''";

			if ($suffix === 'au') {
				$condition = 'NOT (' . $old($spec['hash']) . ' <=> ' . $new($spec['hash']) . ') AND ' . $condition;
			}
		} elseif ($suffix === 'au') {
			$same = array();

			foreach ($spec['cond'] as $column) {
				$same[] = 'OLD.`' . $column . '` <=> NEW.`' . $column . '`';
			}

			$condition = 'NOT (' . implode(' AND ', $same) . ')';
		}

		if (!empty($spec['skip'])) {
			// this module rewrites its own settings group on every save: not worth a row each time
			$skip = $row($spec['skip']);
			$condition = $condition === '' ? $skip : $skip . ' AND (' . $condition . ')';
		}

		$body = $condition === '' ? $insert : 'IF ' . $condition . ' THEN ' . $insert . ' END IF;';

		return "CREATE TRIGGER `" . $name . "` AFTER " . $when[$suffix] . " ON `" . $table . "` FOR EACH ROW BEGIN DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END; " . $body . " END";
	}

	// ------------------------------------------------------------------ event handlers (layer A)

	/** admin/model/<route>/before */
	public function onModel($route, $args) {
		try {
			$this->markActor();
			$this->handleModel((string)$route, is_array($args) ? array_values($args) : array());
		} catch (\Throwable $e) {
			// fail-open
		}
	}

	/** admin/language/<route>/before: detects sensitive top-level admin routes. */
	public function onLanguage() {
		try {
			$request = $this->registry->get('request');
			$full = isset($request->get['route']) ? (string)$request->get['route'] : '';

			if ($full !== '' && isset(self::$routes[$full]) && !isset(self::$seen[$full])) {
				self::$seen[$full] = true;
				$this->handleRoute($full, self::$routes[$full]);
			}
		} catch (\Throwable $e) {
			// fail-open
		}
	}

	/** Tells the SQL triggers who is acting, so the database rows show the admin account. */
	private function markActor() {
		$user = $this->registry->get('user');
		$config = $this->registry->get('config');

		if ($user && $user->isLogged() && $config->get('module_opc_mcp_tools_audit_triggers')) {
			$ips = $this->ips();
			$this->db->query("SET @opcmcp_actor = '" . $this->db->escape(substr('admin:' . $user->getUserName() . '@' . $ips['ip'], 0, 120)) . "'");
		}
	}

	private function handleModel($route, $a) {
		$method = substr($route, strrpos($route, '/') + 1);

		switch ($route) {
			case 'setting/setting/editSetting':
				$this->settingSave($a);
				break;

			case 'setting/setting/editSettingValue':
				$this->settingChange($this->arg($a, 0), $this->arg($a, 1), isset($a[2]) ? (is_array($a[2]) ? json_encode($a[2]) : (string)$a[2]) : '', (int)$this->arg($a, 3));
				break;

			case 'setting/setting/deleteSetting':
				$this->write('setting.delete', $this->arg($a, 0) . ' store=' . (int)$this->arg($a, 1), null, null, array(), true);
				break;

			case 'setting/extension/install':
			case 'setting/extension/uninstall':
				$this->write('extension.' . $method, $this->arg($a, 0) . '/' . $this->arg($a, 1), null, null, array(), true);
				break;

			case 'setting/extension/addExtensionInstall':
				$this->write('extension.upload', $this->arg($a, 0), null, null, array(), true);
				break;

			case 'setting/modification/addModification':
				$d = isset($a[0]) && is_array($a[0]) ? $a[0] : array();
				$xml = isset($d['xml']) ? (string)$d['xml'] : '';

				$this->write('modification.add', (isset($d['code']) ? $d['code'] : '') . ' ' . (isset($d['name']) ? $d['name'] : ''), null, $xml, $this->scan($xml), true);
				break;

			case 'setting/modification/deleteModification':
			case 'setting/modification/enableModification':
			case 'setting/modification/disableModification':
				$id = (int)$this->arg($a, 0);
				$this->write('modification.' . strtolower(str_replace('Modification', '', $method)), 'modification_id=' . $id . ' ' . $this->lookup('modification', 'modification_id', $id, 'code'), null, null, array(), true);
				break;

			case 'setting/event/addEvent':
				// the module registers and removes its own hooks through SQL, so every row here is someone else's
				$this->write('event.add', $this->arg($a, 0) . ' ' . $this->arg($a, 1) . ' -> ' . $this->arg($a, 2), null, null, array(), true);
				break;

			case 'setting/event/deleteEvent':
			case 'setting/event/enableEvent':
			case 'setting/event/disableEvent':
				$id = (int)$this->arg($a, 0);
				$this->write('event.' . strtolower(str_replace('Event', '', $method)), 'event_id=' . $id . ' ' . $this->lookup('event', 'event_id', $id, 'code'), null, null, array(), true);
				break;

			case 'setting/event/deleteEventByCode':
				$this->write('event.delete', 'code=' . $this->arg($a, 0), null, null, array(), true);
				break;

			case 'setting/module/addModule':
				$json = json_encode(isset($a[1]) ? $a[1] : array());
				$this->write('module.add', $this->arg($a, 0), null, $json, $this->scan($json), true);
				break;

			case 'setting/module/editModule':
				$json = json_encode(isset($a[1]) ? $a[1] : array());
				$flags = $this->scan($json);
				$id = (int)$this->arg($a, 0);

				$this->write('module.edit', 'module_id=' . $id . ' ' . $this->lookup('module', 'module_id', $id, 'code'), $this->lookup('module', 'module_id', $id, 'setting'), $json, $flags, !empty($flags));
				break;

			case 'setting/module/deleteModule':
				$this->write('module.delete', 'module_id=' . (int)$this->arg($a, 0), null, null, array(), false);
				break;

			case 'user/user/addUser':
				$d = isset($a[0]) && is_array($a[0]) ? $a[0] : array();
				$this->write('user.add', isset($d['username']) ? $d['username'] : '', null, $this->userSummary($d), array(), true);
				break;

			case 'user/user/editUser':
				$d = isset($a[1]) && is_array($a[1]) ? $a[1] : array();
				$id = (int)$this->arg($a, 0);
				$this->write('user.edit', 'user_id=' . $id . ' ' . $this->lookup('user', 'user_id', $id, 'username'), null, $this->userSummary($d) . (!empty($d['password']) ? ' password=CHANGED' : ''), array(), true);
				break;

			case 'user/user/editPassword':
			case 'user/user/deleteUser':
				$id = (int)$this->arg($a, 0);
				$this->write($method === 'editPassword' ? 'user.password' : 'user.delete', 'user_id=' . $id . ' ' . $this->lookup('user', 'user_id', $id, 'username'), null, null, array(), true);
				break;

			case 'user/user_group/addUserGroup':
				$d = isset($a[0]) && is_array($a[0]) ? $a[0] : array();
				$this->write('user_group.add', isset($d['name']) ? $d['name'] : '', null, json_encode(isset($d['permission']) ? $d['permission'] : array()), array(), true);
				break;

			case 'user/user_group/editUserGroup':
				$d = isset($a[1]) && is_array($a[1]) ? $a[1] : array();
				$id = (int)$this->arg($a, 0);
				$this->write('user_group.edit', 'user_group_id=' . $id . ' ' . $this->lookup('user_group', 'user_group_id', $id, 'name'), $this->lookup('user_group', 'user_group_id', $id, 'permission'), json_encode(isset($d['permission']) ? $d['permission'] : array()), array(), true);
				break;

			case 'user/user_group/deleteUserGroup':
			case 'user/user_group/addPermission':
			case 'user/user_group/removePermission':
				$this->write('user_group.' . strtolower(preg_replace('/(UserGroup|Permission)$/', '', $method)), implode(' ', array_map('strval', array_filter($a, 'is_scalar'))), null, null, array(), true);
				break;

			case 'user/api/addApi':
			case 'user/api/editApi':
			case 'user/api/deleteApi':
				$this->write('api.' . strtolower(preg_replace('/Api$/', '', $method)), implode(' ', array_map('strval', array_filter(array_slice($a, 0, 1), 'is_scalar'))), null, null, array(), true);
				break;

			case 'user/user/addLoginAttempt':
				$this->write('login.fail', $this->arg($a, 0), null, null, array(), false, $this->arg($a, 0));
				break;

			case 'user/user/deleteLoginAttempts':
				$this->loginSuccess($this->arg($a, 0));
				break;

			case 'design/layout/addLayout':
			case 'design/layout/editLayout':
			case 'design/layout/deleteLayout':
				$this->write('layout.' . strtolower(preg_replace('/Layout$/', '', $method)), implode(' ', array_map('strval', array_filter(array_slice($a, 0, 1), 'is_scalar'))), null, null, array(), false);
				break;

			case 'catalog/information/addInformation':
			case 'catalog/information/editInformation':
			case 'catalog/product/addProduct':
			case 'catalog/product/editProduct':
			case 'catalog/category/addCategory':
			case 'catalog/category/editCategory':
				$this->contentCheck($route, $a);
				break;
		}
	}

	private function loginSuccess($username) {
		$user = $this->registry->get('user');

		if (!$user || !$user->isLogged()) {
			$this->write('auth.attempts_cleared', $username, null, null, array(), false, $username);

			return;
		}

		$ips = $this->ips();
		$flags = array();
		$seen = $this->db->query("SELECT COUNT(*) AS total FROM `" . $this->p . self::T_LOG . "` WHERE `event` = 'login.success' AND `username` = '" . $this->db->escape($username) . "' AND `ip` = '" . $this->db->escape($ips['ip']) . "'");

		if (!$seen->row['total']) {
			$flags[] = 'new_ip';
		}

		$this->write('login.success', $username, null, null, $flags, !empty($flags), $username);
	}

	private function settingSave($a) {
		$code = $this->arg($a, 0);
		$data = isset($a[1]) && is_array($a[1]) ? $a[1] : array();
		$store = (int)$this->arg($a, 2);
		$old = array();

		foreach ($this->db->query("SELECT `key`, `value` FROM `" . $this->p . "setting` WHERE `store_id` = '" . $store . "' AND `code` = '" . $this->db->escape($code) . "'")->rows as $row) {
			$old[$row['key']] = (string)$row['value'];
		}

		$changed = 0;
		$kept = array();

		foreach ($data as $key => $value) {
			// editSetting() only stores keys that start with the code
			if (substr((string)$key, 0, strlen($code)) !== $code) {
				continue;
			}

			$kept[$key] = true;
			$new = is_array($value) ? json_encode($value) : (string)$value;

			if (!array_key_exists($key, $old) || $old[$key] !== $new) {
				$changed++;
				$this->settingChange($code, (string)$key, $new, $store, array_key_exists($key, $old) ? $old[$key] : null);
			}
		}

		$removed = 0;

		foreach ($old as $key => $value) {
			if (!isset($kept[$key])) {
				$removed++;
				$this->write('setting.remove', $key . ' (store ' . $store . ')', $value, null, array(), $this->sensitiveKey($key), null, $this->isSecretKey($key));
			}
		}

		// Written on every save, so the trigger rows of this request can be matched to an admin action.
		$this->write('setting.save', $code . ' store=' . $store, null, null, array(), false, null, false, 'changed=' . $changed . ' removed=' . $removed);
	}

	private function settingChange($code, $key, $new, $store, $old = false) {
		if ($old === false) {
			$q = $this->db->query("SELECT `value` FROM `" . $this->p . "setting` WHERE `store_id` = '" . (int)$store . "' AND `code` = '" . $this->db->escape($code) . "' AND `key` = '" . $this->db->escape($key) . "' LIMIT 1");
			$old = $q->num_rows ? (string)$q->row['value'] : null;
		}

		$flags = $this->scan($new);

		$this->write('setting.change', $key . ' (store ' . $store . ')', $old, $new, $flags, (!empty($flags) || $this->sensitiveKey($key)), null, $this->isSecretKey($key));
	}

	private function contentCheck($route, $a) {
		$data = isset($a[1]) && is_array($a[1]) ? $a[1] : (isset($a[0]) && is_array($a[0]) ? $a[0] : null);

		if (!$data) {
			return;
		}

		$blob = '';
		$key = 'product_description';

		foreach (array('product_description', 'category_description', 'information_description') as $k) {
			if (isset($data[$k]) && is_array($data[$k])) {
				$key = $k;
				$blob .= json_encode($data[$k]);
			}
		}

		$flags = $this->scan($blob);

		if ($flags) {
			$this->write('content.suspicious', $route . ' ' . $key, null, $blob, $flags, true);
		}
	}

	private function handleRoute($full, $name) {
		$request = $this->registry->get('request');
		$detail = '';
		$flags = array();

		if ($name === 'file.upload' && !empty($request->files['file'])) {
			$names = $request->files['file']['name'];

			foreach (is_array($names) ? $names : array($names) as $n) {
				$detail .= $n . ' ';

				if (preg_match('/\.(php\d?|phtml|phar|pht|js|html?|svg|htaccess|ini|sh|cgi|pl|py)$/i', (string)$n) || stripos((string)$n, '.php') !== false) {
					$flags[] = 'risky_file';
				}
			}

			$detail .= 'dir=' . (isset($request->get['directory']) ? $request->get['directory'] : '');
		} elseif ($name === 'file.delete' && !empty($request->post['path'])) {
			$detail = is_array($request->post['path']) ? implode(' ', $request->post['path']) : (string)$request->post['path'];
		} elseif ($name === 'file.folder') {
			$detail = (isset($request->get['directory']) ? $request->get['directory'] : '') . ' ' . (isset($request->post['folder']) ? $request->post['folder'] : '');
		} elseif ($name === 'backup.import' && !empty($request->files['import']['name'])) {
			$detail = (string)$request->files['import']['name'];
		} elseif ($name === 'backup.export' && !empty($request->post['backup'])) {
			$detail = is_array($request->post['backup']) ? implode(',', $request->post['backup']) : (string)$request->post['backup'];
		} elseif (strpos($name, 'installer.') === 0 && !empty($request->files['file']['name'])) {
			$detail = (string)$request->files['file']['name'];
		}

		$this->write('action.' . $name, trim($full . ' ' . $detail), null, null, $flags, true);
	}

	// ------------------------------------------------------------------ writer

	private function write($event, $target, $old = null, $new = null, $flags = array(), $alert = false, $username = null, $mask = false, $note = '') {
		$request = $this->registry->get('request');
		$user = $this->registry->get('user');
		$ips = $this->ips();
		$userId = 0;
		$name = $username !== null ? (string)$username : '';

		if ($user && $user->isLogged()) {
			$userId = (int)$user->getId();

			if ($name === '') {
				$name = (string)$user->getUserName();
			}
		}

		$oldSha = $old === null ? '' : hash('sha256', (string)$old);
		$newSha = $new === null ? '' : hash('sha256', (string)$new);
		$oldPrev = $old === null ? '' : ($mask ? '[MASKED]' : $this->preview($old));
		$newPrev = $new === null ? '' : ($mask ? '[MASKED]' : $this->preview($new));
		$route = isset($request->get['route']) ? substr((string)$request->get['route'], 0, 128) : '';
		$agent = isset($request->server['HTTP_USER_AGENT']) ? substr((string)$request->server['HTTP_USER_AGENT'], 0, 255) : '';
		$flagText = implode(',', array_unique($flags));

		if ($note !== '') {
			$newPrev = $note;
		}

		// only the e-mail is throttled; the row itself is always written
		$send = false;

		if ($alert) {
			$send = (int)$this->db->query("SELECT COUNT(*) AS total FROM `" . $this->p . self::T_LOG . "` WHERE `alerted` = 1 AND `date_added` > (NOW() - INTERVAL 10 MINUTE)")->row['total'] < 15;
		}

		$this->db->query("INSERT INTO `" . $this->p . self::T_LOG . "` SET
			`date_added` = NOW(),
			`user_id` = '" . $userId . "',
			`username` = '" . $this->db->escape(substr($name, 0, 64)) . "',
			`ip` = '" . $this->db->escape($ips['ip']) . "',
			`remote_addr` = '" . $this->db->escape($ips['remote']) . "',
			`cf_ip` = '" . $this->db->escape($ips['cf']) . "',
			`user_agent` = '" . $this->db->escape($agent) . "',
			`route` = '" . $this->db->escape($route) . "',
			`event` = '" . $this->db->escape(substr($event, 0, 64)) . "',
			`target` = '" . $this->db->escape(substr((string)$target, 0, 250)) . "',
			`old_sha256` = '" . $this->db->escape($oldSha) . "',
			`new_sha256` = '" . $this->db->escape($newSha) . "',
			`old_len` = '" . ($old === null ? 0 : strlen((string)$old)) . "',
			`new_len` = '" . ($new === null ? 0 : strlen((string)$new)) . "',
			`old_preview` = '" . $this->db->escape($oldPrev) . "',
			`new_preview` = '" . $this->db->escape($newPrev) . "',
			`flags` = '" . $this->db->escape(substr($flagText, 0, 64)) . "',
			`alerted` = '" . ($send ? 1 : 0) . "'");

		$this->fileSink(array('t' => date('c'), 'user' => $name, 'uid' => $userId, 'ip' => $ips['ip'], 'remote' => $ips['remote'], 'event' => $event, 'target' => (string)$target, 'route' => $route, 'old' => $oldSha, 'new' => $newSha, 'flags' => $flagText));

		if ($send) {
			$this->alert($event, (string)$target, $name, $ips['ip'], $flagText);
		}
	}

	/** Second copy on disk, so the trail survives a tampered table. The first line makes it inert if requested over HTTP. */
	private function fileSink($row) {
		if (!defined('DIR_LOGS')) {
			return;
		}

		$file = DIR_LOGS . 'opc_mcp_audit.log.php';

		if (!is_file($file)) {
			@file_put_contents($file, "<?php http_response_code(404); exit; ?>\n", LOCK_EX);
		}

		@file_put_contents($file, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
	}

	private function alert($event, $target, $user, $ip, $flags) {
		try {
			$config = $this->registry->get('config');
			$to = trim((string)$config->get('module_opc_mcp_tools_audit_email'));

			if ($to === '' || !$config->get('config_mail_engine')) {
				return;
			}

			$mail = new \Mail($config->get('config_mail_engine'));
			$mail->parameter = $config->get('config_mail_parameter');
			$mail->smtp_hostname = $config->get('config_mail_smtp_hostname');
			$mail->smtp_username = $config->get('config_mail_smtp_username');
			$mail->smtp_password = html_entity_decode((string)$config->get('config_mail_smtp_password'), ENT_QUOTES, 'UTF-8');
			$mail->smtp_port = $config->get('config_mail_smtp_port');
			$mail->smtp_timeout = 5;
			$mail->setTo($to);
			$mail->setFrom($config->get('config_email'));
			$mail->setSender(html_entity_decode((string)$config->get('config_name'), ENT_QUOTES, 'UTF-8'));
			$mail->setSubject('[AUDIT] ' . $event . ($flags ? ' [' . $flags . ']' : ''));
			$mail->setText("Event : " . $event . "\nTarget: " . $target . "\nUser  : " . $user . "\nIP    : " . $ip . "\nFlags : " . $flags . "\nTime  : " . date('c') . "\n\nReview it in Admin > MCP Tools > Audit. If you did not do this, change the admin, hosting and database passwords now.");
			$mail->send();
		} catch (\Throwable $e) {
			// fail-open
		}
	}

	// ------------------------------------------------------------------ helpers

	private function arg($a, $i) {
		return (string)(isset($a[$i]) && is_scalar($a[$i]) ? $a[$i] : '');
	}

	private function lookup($table, $pk, $id, $column) {
		if (!$id) {
			return '';
		}

		$q = $this->db->query("SELECT `" . $column . "` AS v FROM `" . $this->p . $table . "` WHERE `" . $pk . "` = '" . (int)$id . "' LIMIT 1");

		return $q->num_rows ? (string)$q->row['v'] : '';
	}

	private function userSummary($d) {
		return 'group=' . (isset($d['user_group_id']) ? (int)$d['user_group_id'] : '') . ' status=' . (isset($d['status']) ? (int)$d['status'] : '') . ' email=' . (isset($d['email']) ? $d['email'] : '');
	}

	private function preview($value) {
		$value = html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8');

		return function_exists('mb_substr') ? mb_substr($value, 0, 400, 'UTF-8') : substr($value, 0, 400);
	}

	/** Keys whose value is never written to the log (only hash and length are kept). */
	private function isSecretKey($key) {
		return (bool)preg_match('/(pass(word)?|secret|token|api_?key|licen[cs]e|salt|private|credential|auth|hash|_key$|^key$)/i', (string)$key);
	}

	/** Keys whose change always raises an alert. */
	private function sensitiveKey($key) {
		return (bool)preg_match('/^(analytics_|payment_|captcha_)|(_code|_script|_js|_css|_header|_footer)$|^config_(secure|mail_|email|ssl|fraud|customer_group|api_id|maintenance|login_)/i', (string)$key);
	}

	/** Script-like content detector. Works on the decoded text because OpenCart stores values HTML-encoded. */
	private function scan($text) {
		$flags = array();
		$t = html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8');

		if ($t === '') {
			return $flags;
		}

		if (preg_match('/<\s*script|javascript\s*:|document\s*\.\s*write|\beval\s*\(|\batob\s*\(|fromCharCode|data-gtmsrc|\bon(error|load|click|focus)\s*=/i', $t)) {
			$flags[] = 'script';
		}

		if (preg_match('/<\s*iframe|<\s*object|<\s*embed/i', $t)) {
			$flags[] = 'iframe';
		}

		$hosts = array();

		foreach ($this->allowedHosts() as $host) {
			$hosts[] = preg_quote($host, '/');
		}

		$allow = $hosts ? '(?!(?:www\.)?(?:' . implode('|', $hosts) . ')[\/"\'\s>:])' : '';

		if (preg_match('/(?:src|href|data-gtmsrc)\s*=\s*["\']?(?:https?:)?\/\/' . $allow . '[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}/i', $t)) {
			$flags[] = 'ext_src';
		}

		return $flags;
	}

	/** Hosts whose external script/link references are not flagged: this store plus the Audit settings list. */
	private function allowedHosts() {
		$config = $this->registry->get('config');
		$hosts = array('google.com', 'googletagmanager.com', 'google-analytics.com', 'gstatic.com', 'googleapis.com', 'youtube.com', 'facebook.com', 'paypal.com', 'paypalobjects.com');

		foreach (array($config->get('config_url'), $config->get('config_ssl'), defined('HTTPS_CATALOG') ? HTTPS_CATALOG : '', defined('HTTP_CATALOG') ? HTTP_CATALOG : '') as $url) {
			$host = $url ? parse_url($url, PHP_URL_HOST) : '';

			if ($host) {
				$hosts[] = preg_replace('/^www\./i', '', strtolower($host));
			}
		}

		foreach (preg_split('/[\s,]+/', strtolower((string)$config->get('module_opc_mcp_tools_audit_hosts'))) as $host) {
			if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host)) {
				$hosts[] = preg_replace('/^www\./', '', $host);
			}
		}

		return array_unique($hosts);
	}

	/** Real client IP. CF-Connecting-IP is trusted only when the TCP peer is a Cloudflare address. */
	private function ips() {
		$request = $this->registry->get('request');
		$remote = isset($request->server['REMOTE_ADDR']) ? (string)$request->server['REMOTE_ADDR'] : '';
		$cf = isset($request->server['HTTP_CF_CONNECTING_IP']) ? substr(trim((string)$request->server['HTTP_CF_CONNECTING_IP']), 0, 45) : '';
		$ip = $remote;

		if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && self::isCloudflare($remote)) {
			$ip = $cf;
		}

		return array('ip' => $ip, 'remote' => $remote, 'cf' => $cf);
	}

	private static function isCloudflare($ip) {
		$bin = @inet_pton($ip);

		if ($bin === false) {
			return false;
		}

		foreach (self::$cloudflare as $range) {
			list($net, $bits) = explode('/', $range);
			$nbin = inet_pton($net);

			if (strlen($nbin) !== strlen($bin)) {
				continue;
			}

			$bits = (int)$bits;
			$bytes = intdiv($bits, 8);
			$rest = $bits % 8;

			if ($bytes && substr($bin, 0, $bytes) !== substr($nbin, 0, $bytes)) {
				continue;
			}

			if ($rest && (ord($bin[$bytes]) & ((0xFF << (8 - $rest)) & 0xFF)) !== (ord($nbin[$bytes]) & ((0xFF << (8 - $rest)) & 0xFF))) {
				continue;
			}

			return true;
		}

		return false;
	}

	private function hasTable($table) {
		return (bool)$this->db->query("SHOW TABLES LIKE '" . $this->db->escape(addcslashes($this->p . $table, '%_')) . "'")->num_rows;
	}

	private function hasColumn($table, $column) {
		return in_array($column, $this->columns($table), true);
	}

	private function columns($table) {
		$list = array();

		foreach ($this->db->query("SHOW COLUMNS FROM `" . $this->p . $table . "`")->rows as $row) {
			$list[] = $row['Field'];
		}

		return $list;
	}

	public static function cleanError($message) {
		$message = preg_replace('/\s*<br\s*\/?>.*/is', '', (string)$message);

		return trim(preg_replace('/\s+/', ' ', $message));
	}

	// ------------------------------------------------------------------ viewer queries

	/** @return array array('total' => int, 'rows' => array) */
	public function adminRows($filter, $limit, $offset) {
		$where = array('1');

		if (!empty($filter['event'])) {
			$where[] = "`event` LIKE '" . $this->db->escape(addcslashes($filter['event'], '%_')) . "%'";
		}

		if (!empty($filter['user'])) {
			$where[] = "`username` = '" . $this->db->escape($filter['user']) . "'";
		}

		if (!empty($filter['ip'])) {
			$where[] = "`ip` = '" . $this->db->escape($filter['ip']) . "'";
		}

		if (!empty($filter['flagged'])) {
			$where[] = "`flags` <> ''";
		}

		return $this->page(self::T_LOG, implode(' AND ', $where), 'audit_id DESC', $limit, $offset);
	}

	/** @return array array('total' => int, 'rows' => array) */
	public function dbRows($filter, $limit, $offset) {
		$where = array('1');

		if (!empty($filter['table'])) {
			$where[] = "`tbl` = '" . $this->db->escape($filter['table']) . "'";
		}

		if (!empty($filter['db_user'])) {
			$where[] = "`conn_user` LIKE '" . $this->db->escape(addcslashes($filter['db_user'], '%_')) . "%'";
		}

		if (!empty($filter['flagged'])) {
			$where[] = "`flags` <> ''";
		}

		if (!empty($filter['source'])) {
			$where[] = $filter['source'] === 'mcp' ? "`actor` LIKE 'mcp:%'" : ($filter['source'] === 'admin' ? "`actor` LIKE 'admin:%'" : "`actor` = ''");
		}

		return $this->page(self::T_DB, implode(' AND ', $where), 'id DESC', $limit, $offset);
	}

	private function page($table, $where, $order, $limit, $offset) {
		$total = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . $table . "` WHERE " . $where)->row['n'];
		$rows = $this->db->query("SELECT * FROM `" . $this->p . $table . "` WHERE " . $where . " ORDER BY " . $order . " LIMIT " . (int)$offset . ", " . (int)$limit)->rows;

		return array('total' => $total, 'rows' => $rows);
	}

	/** @return array counts for the status cards */
	public function summary() {
		$out = array('admin_24h' => 0, 'flagged_7d' => 0, 'db_24h' => 0, 'db_untracked_24h' => 0);

		if (!$this->tablesExist()) {
			return $out;
		}

		$out['admin_24h'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . self::T_LOG . "` WHERE `date_added` > NOW() - INTERVAL 1 DAY")->row['n'];
		$out['flagged_7d'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . self::T_LOG . "` WHERE `flags` <> '' AND `date_added` > NOW() - INTERVAL 7 DAY")->row['n'];
		$out['db_24h'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . self::T_DB . "` WHERE `ts` > NOW() - INTERVAL 1 DAY")->row['n'];
		$out['db_untracked_24h'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . $this->p . self::T_DB . "` WHERE `ts` > NOW() - INTERVAL 1 DAY AND `actor` = ''")->row['n'];

		return $out;
	}

	public function purge($days) {
		$days = max(30, (int)$days);

		$this->db->query("DELETE FROM `" . $this->p . self::T_LOG . "` WHERE `date_added` < NOW() - INTERVAL " . $days . " DAY");
		$this->db->query("DELETE FROM `" . $this->p . self::T_DB . "` WHERE `ts` < NOW() - INTERVAL " . $days . " DAY");
	}

	/** SET statement that tells the triggers an MCP key is acting (null clears it). */
	public static function actorSql($db, $keyId = 0, $keyName = '') {
		return $keyId ? "SET @opcmcp_actor = '" . $db->escape(substr('mcp:key#' . (int)$keyId . ' ' . $keyName, 0, 120)) . "'" : 'SET @opcmcp_actor = NULL';
	}

	// ------------------------------------------------------------------ layer C: cross-check

	/**
	 * Checks the audit trail. Shared by the admin page, the MCP audit tool and the CLI monitor.
	 *
	 * @param callable $q      function(string $sql): array of rows (throws on SQL error)
	 * @param string   $p      table prefix
	 * @param string   $since  'Y-m-d H:i:s' in database time; empty = the last 24 hours
	 * @return array array(array findings, array admins, string dbNow, string since); a finding is array(severity, code, subject, detail)
	 */
	public static function findings($q, $p, $since = '') {
		$f = array();
		$esc = function ($v) { return str_replace(array('\\', "'"), array('\\\\', "''"), (string)$v); };
		$log = $p . self::T_LOG;
		$dbt = $p . self::T_DB;

		try {
			$have = array();

			foreach ($q("SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()") as $row) {
				$have[$row['n']] = true;
			}

			$flags = array();

			foreach ($q("SELECT `key`, `value` FROM `" . $p . "setting` WHERE `store_id` = 0 AND `code` = 'module_opc_mcp_tools' AND `key` IN ('module_opc_mcp_tools_audit_events','module_opc_mcp_tools_audit_triggers')") as $row) {
				$flags[$row['key']] = (string)$row['value'];
			}

			$eventsOn = !empty($flags['module_opc_mcp_tools_audit_events']);
			$triggersOn = !empty($flags['module_opc_mcp_tools_audit_triggers']);

			if (!isset($have[$log]) || !isset($have[$dbt])) {
				$f[] = array($eventsOn || $triggersOn ? 'HIGH' : 'MEDIUM', 'AUDIT_TABLES_MISSING', 'database', 'The audit tables are not both present: the trail was removed or never set up.');

				return array($f, array(), '', (string)$since);
			}

			$t = $q("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS now, DATE_FORMAT(NOW() - INTERVAL 1 DAY, '%Y-%m-%d %H:%i:%s') AS yesterday");
			$now = $t[0]['now'];
			$since = $since !== '' ? $since : $t[0]['yesterday'];
			$s = $esc($since);

			if ($triggersOn) {
				$tables = array();

				foreach (self::watchedTables() as $table) {
					if (isset($have[$p . $table])) {
						$tables[] = $table;
					}
				}

				$want = self::triggerNames($tables);
				$got = array();

				foreach ($q("SELECT TRIGGER_NAME AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE '" . self::TRIGGER_PREFIX . "%'") as $row) {
					$got[] = $row['n'];
				}

				$missing = array_diff($want, $got);

				if ($missing) {
					$f[] = array('HIGH', 'AUDIT_TRIGGER_MISSING', 'database', count($missing) . ' of ' . count($want) . ' triggers are missing: ' . implode(', ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? ', ...' : ''));
				}
			}

			if ($eventsOn) {
				$n = (int)$q("SELECT COUNT(*) AS n FROM `" . $p . "event` WHERE `code` = '" . self::EVENT_CODE . "' AND `status` = 1")[0]['n'];

				if ($n !== count(self::eventDefs())) {
					$f[] = array('HIGH', 'AUDIT_EVENTS_CHANGED', 'database', 'Active audit hooks: ' . $n . ', expected ' . count(self::eventDefs()) . '. Hooks were disabled, removed or added.');
				}
			}

			// DB changes with no admin action and no MCP write within +/-120 s
			$mcp = isset($have[$p . 'opc_mcp_tools_log']) ? " AND NOT EXISTS (SELECT 1 FROM `" . $p . "opc_mcp_tools_log` m WHERE m.date_added BETWEEN d.ts - INTERVAL 120 SECOND AND d.ts + INTERVAL 120 SECOND AND m.status = 'ok')" : '';
			$orphans = $q("SELECT d.ts, d.db_user, d.conn_user, d.conn_id, d.tbl, d.action, LEFT(d.detail,120) AS detail FROM `" . $dbt . "` d
				WHERE d.ts > '" . $s . "' AND d.tbl NOT IN ('product_description','category_description','information_description')
				AND NOT EXISTS (SELECT 1 FROM `" . $log . "` a WHERE a.date_added BETWEEN d.ts - INTERVAL 120 SECOND AND d.ts + INTERVAL 120 SECOND
					AND a.event LIKE CONCAT(CASE d.tbl WHEN 'api_ip' THEN 'api' WHEN 'extension_install' THEN 'extension' WHEN 'layout_module' THEN 'layout' ELSE d.tbl END, '.%'))" . $mcp . "
				ORDER BY d.ts DESC LIMIT 500");
			$groups = array();

			foreach ($orphans as $r) {
				$key = $r['tbl'] . '|' . $r['action'] . '|' . $r['conn_id'] . '|' . substr($r['ts'], 0, 16);

				if (!isset($groups[$key])) {
					$groups[$key] = array('n' => 0, 'r' => $r);
				}

				$groups[$key]['n']++;
			}

			foreach ($groups as $g) {
				$r = $g['r'];
				$f[] = array('HIGH', 'DB_CHANGE_WITHOUT_ADMIN_ACTION', $r['tbl'] . ' ' . $r['action'] . ($g['n'] > 1 ? ' x' . $g['n'] : ''), $r['ts'] . ' by ' . $r['db_user'] . ' (' . $r['conn_user'] . ' #' . $r['conn_id'] . ') ' . $r['detail']);
			}

			foreach ($q("SELECT ts, db_user, tbl, action, LEFT(detail,120) AS detail FROM `" . $dbt . "` WHERE flags <> '' AND ts > '" . $s . "' ORDER BY ts DESC LIMIT 30") as $r) {
				$f[] = array('HIGH', 'DB_SCRIPT_CONTENT', $r['tbl'] . ' ' . $r['action'], $r['ts'] . ' by ' . $r['db_user'] . ' ' . $r['detail']);
			}

			foreach ($q("SELECT date_added, username, ip, event, LEFT(target,100) AS target, flags FROM `" . $log . "` WHERE flags <> '' AND date_added > '" . $s . "' ORDER BY audit_id DESC LIMIT 30") as $r) {
				$f[] = array($r['flags'] === 'new_ip' ? 'MEDIUM' : 'HIGH', 'ADMIN_ACTION_FLAGGED', $r['event'], $r['date_added'] . ' ' . $r['username'] . ' from ' . $r['ip'] . ' [' . $r['flags'] . '] ' . $r['target']);
			}

			foreach ($q("SELECT ip, COUNT(*) AS n FROM `" . $log . "` WHERE event = 'login.fail' AND date_added > '" . $s . "' GROUP BY ip HAVING n >= 10 ORDER BY n DESC LIMIT 10") as $r) {
				$f[] = array('MEDIUM', 'ADMIN_LOGIN_FAILURES', $r['ip'], $r['n'] . ' failed admin logins since ' . $since);
			}

			$admins = $q("SELECT username, status FROM `" . $p . "user` ORDER BY user_id");
		} catch (\Exception $e) {
			$f[] = array('HIGH', 'AUDIT_CHECK_ERROR', 'database', self::cleanError($e->getMessage()));
			$admins = array();
			$now = '';
		}

		return array($f, $admins, isset($now) ? $now : '', (string)$since);
	}

	/**
	 * Guess the hosting panel from facts the controller collects, and build the cron instructions for it.
	 * $env: system_dir, php_bindir, php_cli_exists (bool), email, has (cpanel|plesk|directadmin => bool)
	 */
	public static function cronPlan(array $env) {
		$dir = str_replace('\\', '/', (string)$env['system_dir']);
		$bindir = str_replace('\\', '/', (string)$env['php_bindir']);
		$has = isset($env['has']) ? $env['has'] : array();
		$script = rtrim($dir, '/') . '/library/opcmcp/monitor.php';

		if (!empty($has['cpanel']) || strpos($bindir, '/opt/cpanel/') === 0 || strpos($bindir, '/opt/alt/') === 0) {
			$panel = 'cpanel';
		} elseif (preg_match('#^/home\d*/u\d{6,}/#', $dir)) {
			$panel = 'hpanel';
		} elseif (!empty($has['plesk']) || strpos($dir, '/var/www/vhosts/') === 0) {
			$panel = 'plesk';
		} elseif (!empty($has['directadmin'])) {
			$panel = 'directadmin';
		} elseif (preg_match('#^/home\d*/[^/]+/(public_html|www)/#', $dir)) {
			$panel = 'cpanel';
		} else {
			$panel = 'generic';
		}

		$php = 'php';

		if (!empty($env['php_cli_exists']) && $bindir !== '') {
			$php = rtrim($bindir, '/') . '/php';
		} elseif ($panel === 'cpanel') {
			$php = '/usr/local/bin/php';
		}

		$mail = trim((string)$env['email']);
		$mail = preg_match('/^[^\s@"\'`$;&|<>]+@[^\s@"\'`$;&|<>]+$/', $mail) ? ' --mail=' . $mail : '';
		$base = $php . ' ' . $script;
		$names = array('cpanel' => 'cPanel', 'hpanel' => 'Hostinger hPanel', 'plesk' => 'Plesk', 'directadmin' => 'DirectAdmin', 'generic' => 'a server with SSH');
		$steps = array(
			'cpanel'      => array('Open cPanel and go to <em>Advanced &rarr; Cron Jobs</em>.', 'Under <em>Add New Cron Job</em> choose <em>Once Per Hour</em> in Common Settings (it fills in 0 * * * *).', 'Paste the command below into <em>Command</em> and click <em>Add New Cron Job</em>.'),
			'hpanel'      => array('Open hPanel and go to <em>Websites &rarr; Manage &rarr; Advanced &rarr; Cron Jobs</em>.', 'Choose <em>PHP</em> or <em>Custom</em>, set <em>Every hour</em> (0 * * * *).', 'Paste the command below and save.'),
			'plesk'       => array('Open Plesk and go to <em>Websites &amp; Domains &rarr; Scheduled Tasks</em>.', 'Click <em>Add Task</em>, choose <em>Run a command</em>, and set the schedule to hourly (0 * * * *).', 'Paste the command below and click <em>OK</em>.'),
			'directadmin' => array('Open DirectAdmin and go to <em>Advanced Features &rarr; Cronjobs</em>.', 'Set minute 0 and every hour, with the other fields as *.', 'Paste the command below and click <em>Create</em>.'),
			'generic'     => array('Connect by SSH as the user that owns the site files.', 'Run <code>crontab -e</code> and add the line below at the end.', 'Save and exit.'),
		);

		return array(
			'panel'    => $panel,
			'name'     => $names[$panel],
			'steps'    => $steps[$panel],
			'php'      => $php,
			'schedule' => '0 * * * *',
			'baseline' => $base . ' baseline',
			'command'  => $base . ' run' . $mail . ' --quiet',
			'line'     => '0 * * * * ' . $base . ' run' . $mail . ' --quiet',
			'has_mail' => $mail !== '',
		);
	}

	/**
	 * Decide whether the cron job looks alive. $baseline_time, $last_run: unix time or 0. $last_count: findings of the last run.
	 * $listed: true when "crontab -l" shows the monitor, false when it does not, null when it could not be read.
	 */
	public static function cronState($baseline_time, $last_run, $last_count, $listed, $now) {
		if (!$baseline_time) {
			return array('state' => 'nobaseline', 'level' => 'warn', 'text' => 'No baseline yet. Run step 1 on a clean site, then add the cron job.');
		}

		if (!$last_run) {
			if ($listed === true) {
				return array('state' => 'waiting', 'level' => 'info', 'text' => 'The cron job is listed but has not run yet. Check again after the next full hour.');
			}

			return array('state' => 'nocron', 'level' => 'warn', 'text' => 'The baseline exists, but the cron job has never run. Nothing is watching your files. Add the cron job in step 2.');
		}

		$age = $now - $last_run;

		if ($age > 3 * 3600) {
			$hours = (int)floor($age / 3600);

			return array('state' => 'stale', 'level' => 'warn', 'text' => 'The cron job last ran ' . ($hours >= 48 ? floor($hours / 24) . ' days' : $hours . ' hours') . ' ago, but it should run every hour. Check the cron job in your panel.');
		}

		return array('state' => 'ok', 'level' => 'ok', 'text' => 'The cron job is running. Last run ' . date('Y-m-d H:i', $last_run) . ', ' . (int)$last_count . ' finding' . ((int)$last_count === 1 ? '' : 's') . '.');
	}
}
