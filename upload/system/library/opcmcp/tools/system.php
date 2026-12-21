<?php
namespace OpcMcp\Tools;

use OpcMcp\Schema as S;
use OpcMcp\SqlGuard;
use OpcMcp\ToolException;

/** Store info, settings, extensions, database inspection, logs and cache. */
class System extends Base {
	public function definitions() {
		return array(
			array(
				'name' => 'store_info', 'title' => 'Store info', 'method' => 'storeInfo',
				'description' => 'Store name/URL, OpenCart/PHP/database versions, stores, languages, currencies, default settings and record counts. Call this first to learn language and store IDs.',
				'inputSchema' => S::obj(),
			),
			array(
				'name' => 'get_settings', 'title' => 'Get settings', 'method' => 'getSettings',
				'description' => 'Read rows from the setting table. Secret-looking values (passwords, keys, tokens, merchant credentials) are redacted.',
				'inputSchema' => S::obj(array(
					'code'       => S::str('Setting group code, e.g. config, module_featured, payment_cod (default: config)'),
					'key_search' => S::str('Text contained in the setting key'),
					'store_id'   => S::int('Store ID', 0, null, 0),
					'limit'      => S::limit(200, 1000),
				)),
			),
			array(
				'name' => 'list_extensions', 'title' => 'List extensions', 'method' => 'listExtensions',
				'description' => 'Installed extensions by type (module, payment, shipping, total, feed, ...) with their enabled status.',
				'inputSchema' => S::obj(array('type' => S::str('Extension type filter, e.g. module'))),
			),
			array(
				'name' => 'list_modifications', 'title' => 'List OCMOD modifications', 'method' => 'listModifications',
				'description' => 'OCMOD modifications with status and version. Set include_xml to get the XML of matching rows (use a narrow search).',
				'inputSchema' => S::obj(array(
					'search'      => S::str('Text contained in name or code'),
					'include_xml' => S::bool('Include the modification XML', false),
					'limit'       => S::limit(100, 500),
				)),
			),
			array(
				'name' => 'list_tables', 'title' => 'List database tables', 'method' => 'listTables',
				'description' => 'Database tables with engine, approximate row count and size in MB.',
				'inputSchema' => S::obj(array('search' => S::str('Text contained in the table name'))),
			),
			array(
				'name' => 'describe_table', 'title' => 'Describe table', 'method' => 'describeTable',
				'description' => 'Columns (type, null, default, key) and indexes of one table. Pass the name with or without the DB prefix.',
				'inputSchema' => S::obj(array('table' => S::str('Table name')), array('table')),
			),
			array(
				'name' => 'run_select_query', 'title' => 'Run read-only SQL', 'method' => 'runSelectQuery',
				'description' => 'Run ONE read-only statement (SELECT / SHOW / DESCRIBE / EXPLAIN / WITH...SELECT) inside a read-only transaction with a 15 s time limit. '
					. 'The table prefix is "' . (defined('DB_PREFIX') ? DB_PREFIX : '') . '". Comments, multiple statements, variables, locking reads and system schemas are refused. '
					. 'The customer, setting, user, api, session and MCP key/log tables are not accessible here (use search_customers/get_customer/get_settings). '
					. 'Secret-looking columns are redacted. A LIMIT is added when missing; an explicit outer LIMIT may not exceed max_rows.',
				'inputSchema' => S::obj(array(
					'sql'      => S::str('The SQL statement'),
					'max_rows' => S::int('Row cap (1-500)', 1, 500, 100),
				), array('sql')),
			),
			array(
				'name' => 'read_log', 'title' => 'Read log file', 'method' => 'readLog',
				'description' => 'Tail a log file from the OpenCart logs directory (default: the error log). Optionally keep only lines containing a text.',
				'inputSchema' => S::obj(array(
					'file'     => S::str('Log file name inside the logs directory (default: configured error log). Use list=true to see files.'),
					'lines'    => S::int('Number of lines from the end', 1, 2000, 100),
					'contains' => S::str('Only lines containing this text (case-insensitive)'),
					'list'     => S::bool('List available log files instead of reading', false),
				)),
			),

			// ------------------------------------------------------------ writes
			array(
				'name' => 'clear_cache', 'title' => 'Clear data cache', 'method' => 'clearCache', 'write' => true,
				'description' => 'Delete OpenCart file data-cache entries (storage/cache/cache.*), optionally only those starting with a key prefix such as product or category. '
					. 'Does not touch the OCMOD modification cache or theme files.',
				'inputSchema' => S::obj(array(
					'prefix'  => S::str('Only cache keys starting with this prefix, e.g. product'),
					'dry_run' => S::dryRun(),
				)),
			),
		);
	}

	public function storeInfo(array $args) {
		$settings = array();

		foreach ($this->rows("SELECT `key`, `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` IN ('config_name','config_owner','config_email','config_url','config_ssl','config_language','config_admin_language','config_currency','config_country_id','config_zone_id','config_customer_group_id','config_tax','config_maintenance','config_seo_url','config_theme','config_timezone','config_processing_status','config_complete_status','config_order_status_id','config_stock_display','config_stock_checkout')") as $row) {
			$settings[$row['key']] = $row['value'];
		}

		$stores = array(array('store_id' => 0, 'name' => isset($settings['config_name']) ? self::dec($settings['config_name']) : '', 'url' => $this->storeUrl()));

		foreach ($this->rows("SELECT store_id, name, url, `ssl` FROM " . $this->t('store') . " ORDER BY store_id") as $row) {
			$stores[] = array('store_id' => (int)$row['store_id'], 'name' => self::dec($row['name']), 'url' => $row['ssl'] ? $row['ssl'] : $row['url']);
		}

		$version = $this->row("SELECT VERSION() AS v");

		return array(
			'opencart_version'    => defined('VERSION') ? VERSION : null,
			'php_version'         => PHP_VERSION,
			'database_version'    => isset($version['v']) ? $version['v'] : null,
			'db_prefix'           => $this->p,
			'server_time'         => date('Y-m-d H:i:s T'),
			'opc_mcp_tools_version'  => \OpcMcp\Server::VERSION,
			'default_language_id' => $this->defaultLanguageId(),
			'settings'            => $settings,
			'stores'              => $stores,
			'languages'           => $this->rows("SELECT language_id, name, code, status FROM " . $this->t('language') . " ORDER BY sort_order, language_id"),
			'currencies'          => $this->hasTable('currency') ? $this->rows("SELECT currency_id, title, code, value, status FROM " . $this->t('currency') . " ORDER BY code") : array(),
			'counts'              => array(
				'products'          => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('product'), 'n'),
				'products_enabled'  => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('product') . " WHERE status = '1'", 'n'),
				'categories'        => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('category'), 'n'),
				'customers'         => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('customer'), 'n'),
				'orders'            => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('order') . " WHERE order_status_id > '0'", 'n'),
				'information_pages' => (int)$this->value("SELECT COUNT(*) AS n FROM " . $this->t('information'), 'n'),
			),
		);
	}

	public function getSettings(array $args) {
		$code = (string)$this->arg($args, 'code', 'config');
		$where = array("store_id = '" . (int)$this->arg($args, 'store_id', 0) . "'");

		if ($code !== '') {
			$where[] = "`code` = '" . $this->esc($code) . "'";
		}

		if (($search = trim((string)$this->arg($args, 'key_search', ''))) !== '') {
			$where[] = "`key` LIKE '%" . $this->esc(addcslashes($search, '%_')) . "%'";
		}

		$limit = $this->limit($args, 200, 1000);
		$rows = $this->rows("SELECT `code`, `key`, `value`, serialized FROM " . $this->t('setting') . $this->where($where) . " ORDER BY `code`, `key` LIMIT " . $limit);

		foreach ($rows as &$row) {
			if (self::isSecretSettingKey($row['key']) || stripos($row['code'], 'opc_mcp_tools') !== false) {
				$row['value'] = $row['value'] === '' ? '' : '[redacted]';
			} elseif (strlen($row['value']) > 4000) {
				$row['value'] = $this->truncate($row['value'], 4000);
			}
		}

		return array('count' => count($rows), 'settings' => $rows);
	}

	public function listExtensions(array $args) {
		$where = array();

		if (!empty($args['type'])) {
			$where[] = "type = '" . $this->esc($args['type']) . "'";
		}

		$rows = $this->rows("SELECT extension_id, type, code FROM " . $this->t('extension') . $this->where($where) . " ORDER BY type, code");

		foreach ($rows as &$row) {
			$status = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = '" . $this->esc($row['type'] . '_' . $row['code'] . '_status') . "'", 'value');
			$row['status'] = $status === null ? null : (int)$status;
		}

		return array('count' => count($rows), 'extensions' => $rows, 'note' => 'status null = no {type}_{code}_status setting (module may store status per instance).');
	}

	public function listModifications(array $args) {
		$where = array();

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$s = $this->esc($search);
			$where[] = "(name LIKE '%" . $s . "%' OR code LIKE '%" . $s . "%')";
		}

		$columns = 'modification_id, extension_install_id, name, code, author, version, link, status, date_added' . ($this->hasColumn('modification', 'date_modified') ? ', date_modified' : '');

		if (!empty($args['include_xml'])) {
			$columns .= ', xml';
		}

		$rows = $this->rows("SELECT " . $columns . " FROM " . $this->t('modification') . $this->where($where) . " ORDER BY name LIMIT " . $this->limit($args, 100, 500));

		return array('count' => count($rows), 'modifications' => $rows, 'note' => 'After changing modifications, refresh them in Admin > Extensions > Modifications.');
	}

	public function listTables(array $args) {
		$sql = "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS approx_rows, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS size_mb
			FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()";

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$sql .= " AND TABLE_NAME LIKE '%" . $this->esc(addcslashes($search, '%_')) . "%'";
		}

		$rows = $this->rows($sql . " ORDER BY TABLE_NAME");

		return array('db_prefix' => $this->p, 'count' => count($rows), 'tables' => $rows);
	}

	public function describeTable(array $args) {
		$table = trim($args['table'], " `");

		if (!preg_match('/^[A-Za-z0-9_$]+$/', $table)) {
			throw new ToolException('Invalid table name.');
		}

		$candidates = array_unique(array($table, $this->p . $table));
		$found = null;

		foreach ($candidates as $candidate) {
			if ($this->rows("SHOW TABLES LIKE '" . $this->esc(addcslashes($candidate, '%_')) . "'")) {
				$found = $candidate;
				break;
			}
		}

		if (!$found) {
			throw new ToolException('Table not found: ' . $table);
		}

		return array(
			'table'   => $found,
			'columns' => $this->rows("SHOW COLUMNS FROM `" . $found . "`"),
			'indexes' => $this->rows("SHOW INDEX FROM `" . $found . "`"),
		);
	}

	public function runSelectQuery(array $args) {
		$maxRows = (int)$this->arg($args, 'max_rows', 100);
		$guard = new SqlGuard($this->p);
		$checked = $guard->check($args['sql'], $maxRows);
		$sql = $checked['sql'];

		$version = (string)$this->value("SELECT VERSION() AS v", 'v');
		$isMaria = stripos($version, 'mariadb') !== false;

		if ($isMaria) {
			$sql = 'SET STATEMENT max_statement_time=15 FOR ' . $sql;
		} elseif (!$isMaria) {
			try {
				$this->db->query("SET SESSION max_execution_time = 15000");
			} catch (\Exception $e) {
			}
		}

		$started = microtime(true);
		$inTx = false;

		try {
			$this->db->query("START TRANSACTION READ ONLY");
			$inTx = true;
		} catch (\Exception $e) {
			// Very old MySQL: fall back to guard-only protection.
		}

		try {
			$query = $this->db->query($sql);
		} catch (\Exception $e) {
			if ($inTx) {
				try { $this->db->query("ROLLBACK"); } catch (\Exception $ignored) {}
			}

			throw new ToolException('Query failed: ' . \OpcMcp\Server::cleanDbError($e->getMessage()));
		}

		if ($inTx) {
			try { $this->db->query("ROLLBACK"); } catch (\Exception $ignored) {}
		}

		$rows = is_object($query) && isset($query->rows) ? $query->rows : array();
		$truncated = count($rows) > $checked['row_cap'];
		$rows = array_slice($rows, 0, $checked['row_cap']);

		foreach ($rows as &$row) {
			$row = self::redactRow($row);

			foreach ($row as $key => $value) {
				if (is_string($value) && strlen($value) > 5000) {
					$row[$key] = $this->truncate($value, 5000);
				}
			}
		}

		return array(
			'sql'         => $checked['sql'],
			'row_count'   => count($rows),
			'truncated'   => $truncated,
			'duration_ms' => (int)round((microtime(true) - $started) * 1000),
			'rows'        => $rows,
		);
	}

	private function logDir() {
		if (!defined('DIR_LOGS') || !is_dir(DIR_LOGS)) {
			throw new ToolException('Log directory is not available.');
		}

		return rtrim(DIR_LOGS, '/\\') . '/';
	}

	public function readLog(array $args) {
		$dir = $this->logDir();

		if (!empty($args['list'])) {
			$files = array();

			foreach (glob($dir . '*') as $path) {
				if (is_file($path) && basename($path) !== 'index.html') {
					$files[] = array('file' => basename($path), 'size_kb' => round(filesize($path) / 1024, 1), 'modified' => date('Y-m-d H:i:s', filemtime($path)));
				}
			}

			usort($files, function ($a, $b) { return strcmp($b['modified'], $a['modified']); });

			return array('files' => $files);
		}

		$file = (string)$this->arg($args, 'file', '');

		if ($file === '') {
			$file = $this->config && $this->config->get('config_error_filename') ? $this->config->get('config_error_filename') : 'error.log';
		}

		if (basename($file) !== $file || !preg_match('/^[A-Za-z0-9._\-]+$/', $file) || $file[0] === '.') {
			throw new ToolException('file must be a plain file name inside the logs directory.');
		}

		$path = $dir . $file;

		if (!is_file($path)) {
			throw new ToolException('Log file not found: ' . $file . '. Use list=true to see available files.');
		}

		$lines = (int)$this->arg($args, 'lines', 100);
		$contains = (string)$this->arg($args, 'contains', '');
		$size = filesize($path);
		$chunk = min($size, $contains !== '' ? 4194304 : max(65536, $lines * 400));
		$handle = fopen($path, 'rb');
		fseek($handle, -$chunk, SEEK_END);
		$data = fread($handle, $chunk);
		fclose($handle);

		$all = preg_split('/\r\n|\n|\r/', $data);

		if ($chunk < $size) {
			array_shift($all); // first line is probably partial
		}

		if ($contains !== '') {
			$all = array_values(array_filter($all, function ($line) use ($contains) { return stripos($line, $contains) !== false; }));
		}

		$all = array_values(array_filter($all, 'strlen'));
		$tail = array_slice($all, -$lines);

		return array(
			'file'          => $file,
			'size_kb'       => round($size / 1024, 1),
			'modified'      => date('Y-m-d H:i:s', filemtime($path)),
			'scanned_bytes' => $chunk,
			'line_count'    => count($tail),
			'lines'         => $tail,
		);
	}

	public function clearCache(array $args, array &$audit) {
		if (!defined('DIR_CACHE') || !is_dir(DIR_CACHE)) {
			throw new ToolException('Cache directory is not available.');
		}

		$prefix = (string)$this->arg($args, 'prefix', '');

		if ($prefix !== '' && !preg_match('/^[A-Za-z0-9_.\-]+$/', $prefix)) {
			throw new ToolException('prefix may contain only letters, digits, ".", "_" and "-".');
		}

		$files = glob(rtrim(DIR_CACHE, '/\\') . '/cache.' . $prefix . '*');
		$files = $files ? array_values(array_filter($files, 'is_file')) : array();
		$names = array_map('basename', $files);
		$audit['before'] = array('file_count' => count($files));

		if ($this->dryRun($args)) {
			return array('dry_run' => true, 'would_delete' => count($files), 'sample' => array_slice($names, 0, 20));
		}

		$deleted = 0;

		foreach ($files as $file) {
			if (@unlink($file)) {
				$deleted++;
			}
		}

		return array('deleted' => $deleted, 'matched' => count($files), 'prefix' => $prefix);
	}
}
