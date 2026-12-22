<?php
class ControllerExtensionModuleOpcMcpTools extends Controller {
	private $route = 'extension/module/opc_mcp_tools';

	private static $defaults = array(
		'module_opc_mcp_tools_status'          => 1,
		'module_opc_mcp_tools_url_key'         => 1,
		'module_opc_mcp_tools_trust_cf'        => 0,
		'module_opc_mcp_tools_ip_allowlist'    => '',
		'module_opc_mcp_tools_log_reads'       => 0,
		'module_opc_mcp_tools_log_days'        => 90,
		'module_opc_mcp_tools_sku_from_model'  => 0,
		'module_opc_mcp_tools_disabled_groups' => '',
		'module_opc_mcp_tools_optin_groups'    => '',
		'module_opc_mcp_tools_audit_events'    => 0,
		'module_opc_mcp_tools_audit_triggers'  => 0,
		'module_opc_mcp_tools_audit_email'     => '',
		'module_opc_mcp_tools_audit_hosts'     => '',
		'module_opc_mcp_tools_audit_days'      => 365,
	);

	public function install() {
		$this->load->model('extension/module/opc_mcp_tools');
		$this->model_extension_module_opc_mcp_tools->install();
		$this->saveSettings(self::$defaults);
		$this->registerMenu();
	}

	public function uninstall() {
		$this->load->model('extension/module/opc_mcp_tools');
		$this->model_extension_module_opc_mcp_tools->uninstall();

		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('module_opc_mcp_tools');
		$this->model_setting_setting->deleteSetting('opc_mcp_tools_update');

		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode('opc_mcp_tools');
	}

	/** Event admin/view/common/column_left/before: adds the MCP Tools menu. */
	public function menu(&$route, &$data) {
		if (!$this->user->hasPermission('access', $this->route)) {
			return;
		}

		$token = 'user_token=' . $this->session->data['user_token'];
		$children = array();

		foreach (array('' => 'Connection', '/tools' => 'Tools', '/code' => 'Code', '/activity' => 'Activity', '/audit' => 'Audit', '/security' => 'Security', '/updates' => 'Updates') as $path => $name) {
			$children[] = array('name' => $name, 'href' => $this->url->link($this->route . $path, $token, true), 'children' => array());
		}

		$data['menus'][] = array('id' => 'menu-opc-mcp', 'icon' => 'fa-plug', 'name' => 'MCP Tools', 'href' => '', 'children' => $children);
	}

	/** Connection: status, API keys, client setup, updates. */
	public function index() {
		$this->page('connection');
	}

	public function tools() {
		$this->page('tools');
	}

	public function code() {
		$this->page('code');
	}

	/** Enable or disable a modification drafted through MCP. */
	public function modification() {
		if (!$this->guard('/code')) {
			return;
		}

		$post = $this->request->post;
		$this->load->model('extension/module/opc_mcp_tools');
		$enable = isset($post['modification_action']) && $post['modification_action'] === 'enable';
		$done = $this->model_extension_module_opc_mcp_tools->setModificationStatus(
			isset($post['modification_id']) ? (int)$post['modification_id'] : 0,
			$enable,
			isset($post['checksum']) ? (string)$post['checksum'] : ''
		);

		if ($done) {
			$this->session->data['mcp_success'] = ($enable ? 'Enabled.' : 'Disabled.') . ' Now press Refresh in Extensions > Modifications to apply the change.';
		} else {
			$this->session->data['mcp_error'] = 'The modification changed or no longer exists. Review it again.';
		}

		$this->back('/code');
	}

	public function activity() {
		$this->page('activity');
	}

	public function security() {
		$this->page('security');
	}

	public function audit() {
		$this->page('audit');
	}

	/** Event admin/model/<route>/before: records admin changes in the audit trail. Fail-open. */
	public function auditModel(&$route = '', &$args = array()) {
		$audit = new \OpcMcp\Audit($this->registry);
		$audit->onModel($route, $args);
	}

	/** Event admin/language/<route>/before: records sensitive top-level admin routes. Fail-open. */
	public function auditLang(&$route = '', &$key = '') {
		$audit = new \OpcMcp\Audit($this->registry);
		$audit->onLanguage();
	}

	/** Creates the audit tables and registers the admin hooks. */
	public function auditEnable() {
		if (!$this->guard('/audit')) {
			return;
		}

		$audit = new \OpcMcp\Audit($this->registry);

		try {
			$audit->installTables();
			$added = $audit->addEvents();
			$this->saveSettings(array('module_opc_mcp_tools_audit_events' => 1));
			$this->session->data['mcp_success'] = 'Audit logging is on (' . $audit->activeEvents() . ' admin hooks).';
		} catch (\Exception $e) {
			$this->session->data['mcp_error'] = 'Could not turn audit logging on: ' . \OpcMcp\Audit::cleanError($e->getMessage());
		}

		$this->back('/audit', '&tab=setup');
	}

	public function auditDisable() {
		if (!$this->guard('/audit')) {
			return;
		}

		$audit = new \OpcMcp\Audit($this->registry);
		$audit->removeEvents();
		$this->saveSettings(array('module_opc_mcp_tools_audit_events' => 0));
		$this->session->data['mcp_success'] = 'Admin hooks removed. Existing audit entries are kept.';
		$this->back('/audit', '&tab=setup');
	}

	/** Installs or removes the SQL triggers. */
	public function auditTriggers() {
		if (!$this->guard('/audit')) {
			return;
		}

		$audit = new \OpcMcp\Audit($this->registry);

		if (isset($this->request->post['trigger_action']) && $this->request->post['trigger_action'] === 'remove') {
			$audit->removeTriggers();
			$this->saveSettings(array('module_opc_mcp_tools_audit_triggers' => 0));
			$this->session->data['mcp_success'] = 'Database triggers removed. Existing audit entries are kept.';

			return $this->back('/audit', '&tab=setup');
		}

		try {
			$audit->installTables();
			$result = $audit->installTriggers();
		} catch (\Exception $e) {
			$result = array('ok' => array(), 'failed' => array('setup' => \OpcMcp\Audit::cleanError($e->getMessage())), 'skipped' => array());
		}

		if ($result['ok']) {
			$this->saveSettings(array('module_opc_mcp_tools_audit_triggers' => 1));
		}

		if ($result['failed']) {
			$first = reset($result['failed']);
			$hint = preg_match('/SUPER|1419|log_bin_trust/i', $first) ? ' Ask your host to enable log_bin_trust_function_creators, or to grant the SUPER privilege for this one step.' : (preg_match('/denied|1142|TRIGGER/i', $first) ? ' The database user needs the TRIGGER privilege.' : '');
			$this->session->data['mcp_error'] = 'Installed ' . count($result['ok']) . ' of ' . (count($result['ok']) + count($result['failed'])) . ' triggers. First error: ' . $first . '.' . $hint;
		} else {
			$this->session->data['mcp_success'] = 'Installed ' . count($result['ok']) . ' database triggers.' . ($result['skipped'] ? ' Skipped: ' . implode(', ', array_keys($result['skipped'])) . '.' : '');
		}

		$this->back('/audit', '&tab=setup');
	}

	public function auditSettings() {
		if (!$this->guard('/audit')) {
			return;
		}

		$post = $this->request->post;
		$email = isset($post['module_opc_mcp_tools_audit_email']) ? trim(html_entity_decode($post['module_opc_mcp_tools_audit_email'], ENT_QUOTES, 'UTF-8')) : '';
		$hosts = isset($post['module_opc_mcp_tools_audit_hosts']) ? strtolower(trim(html_entity_decode($post['module_opc_mcp_tools_audit_hosts'], ENT_QUOTES, 'UTF-8'))) : '';

		if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$this->session->data['mcp_error'] = 'That alert e-mail address is not valid.';

			return $this->back('/audit', '&tab=setup');
		}

		foreach (preg_split('/[\s,]+/', $hosts) as $host) {
			if ($host !== '' && !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) {
				$this->session->data['mcp_error'] = 'Invalid host in the allowed list: ' . $host;

				return $this->back('/audit', '&tab=setup');
			}
		}

		$this->saveSettings(array(
			'module_opc_mcp_tools_audit_email' => $email,
			'module_opc_mcp_tools_audit_hosts' => implode("\n", array_filter(preg_split('/[\s,]+/', $hosts))),
			'module_opc_mcp_tools_audit_days'  => isset($post['module_opc_mcp_tools_audit_days']) ? max(30, min(3650, (int)$post['module_opc_mcp_tools_audit_days'])) : 365,
		));
		$this->saved('/audit', '&tab=setup');
	}

	public function auditPurge() {
		if (!$this->guard('/audit')) {
			return;
		}

		$audit = new \OpcMcp\Audit($this->registry);
		$audit->purge(isset($this->request->post['days']) ? (int)$this->request->post['days'] : 365);
		$this->session->data['mcp_success'] = 'Old audit entries deleted.';
		$this->back('/audit', '&tab=setup');
	}

	public function updates() {
		$this->page('updates');
	}

	public function save() {
		if (!$this->guard()) {
			return;
		}

		$post = $this->request->post;
		$this->saveSettings(array(
			'module_opc_mcp_tools_status'         => !empty($post['module_opc_mcp_tools_status']) ? 1 : 0,
			'module_opc_mcp_tools_sku_from_model' => !empty($post['module_opc_mcp_tools_sku_from_model']) ? 1 : 0,
		));
		$this->saved();
	}

	public function saveTools() {
		if (!$this->guard('/tools')) {
			return;
		}

		$enabled = isset($this->request->post['groups']) ? (array)$this->request->post['groups'] : array();
		$optin = array();

		foreach (\OpcMcp\Groups::ALL as $key => $group) {
			if (!empty($group['optin']) && in_array($key, $enabled, true)) {
				$optin[] = $key;
			}
		}

		$this->saveSettings(array(
			'module_opc_mcp_tools_disabled_groups' => implode(',', array_diff(array_keys(\OpcMcp\Groups::ALL), $enabled)),
			'module_opc_mcp_tools_optin_groups'    => implode(',', $optin),
		));
		$this->saved('/tools');
	}

	public function saveSecurity() {
		if (!$this->guard('/security')) {
			return;
		}

		$post = $this->request->post;
		$allowlist = isset($post['module_opc_mcp_tools_ip_allowlist']) ? trim(html_entity_decode($post['module_opc_mcp_tools_ip_allowlist'], ENT_QUOTES, 'UTF-8')) : '';

		foreach (preg_split('/[\s,]+/', $allowlist) as $entry) {
			if ($entry !== '' && !$this->validIpRule($entry)) {
				$this->load->language($this->route);
				$this->session->data['mcp_error'] = sprintf($this->language->get('error_ip'), $entry);

				return $this->back('/security');
			}
		}

		$this->saveSettings(array(
			'module_opc_mcp_tools_url_key'      => !empty($post['module_opc_mcp_tools_url_key']) ? 1 : 0,
			'module_opc_mcp_tools_trust_cf'     => !empty($post['module_opc_mcp_tools_trust_cf']) ? 1 : 0,
			'module_opc_mcp_tools_ip_allowlist' => $allowlist,
			'module_opc_mcp_tools_log_reads'    => !empty($post['module_opc_mcp_tools_log_reads']) ? 1 : 0,
			'module_opc_mcp_tools_log_days'     => isset($post['module_opc_mcp_tools_log_days']) ? max(1, min(3650, (int)$post['module_opc_mcp_tools_log_days'])) : 90,
		));
		$this->saved('/security');
	}

	public function checkUpdate() {
		if (!$this->guard('/updates')) {
			return;
		}

		try {
			$release = $this->refreshRelease();
			$this->session->data['mcp_success'] = version_compare($release['version'], \OpcMcp\Server::VERSION, '>') ? 'Version ' . $release['version'] . ' is available.' : 'You are running the latest version.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back('/updates');
	}

	public function update() {
		if (!$this->guard('/updates')) {
			return;
		}

		try {
			$version = $this->updater()->apply($this->refreshRelease(), \OpcMcp\Server::VERSION);
			$this->clearTemplateCache();
			$this->session->data['mcp_success'] = 'Updated to version ' . $version . '.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back('/updates');
	}

	/** Installs a chosen release: newer, or older to roll back. Signature and package checks are the same as for an update. */
	public function installRelease() {
		if (!$this->guard('/updates')) {
			return;
		}

		$version = isset($this->request->post['version']) ? (string)$this->request->post['version'] : '';

		try {
			$updater = $this->updater();
			$release = $updater->release($version);
			$older = version_compare($release['version'], \OpcMcp\Server::VERSION, '<');

			if ($older && version_compare($release['version'], '1.4.0', '<')) {
				$this->load->model('setting/setting');
				$audit = $this->model_setting_setting->getSetting('module_opc_mcp_tools');

				if (!empty($audit['module_opc_mcp_tools_audit_events']) || !empty($audit['module_opc_mcp_tools_audit_triggers'])) {
					throw new \RuntimeException('Version ' . $release['version'] . ' has no Audit. Turn off the Audit hooks and remove the database triggers in Audit > Setup first, then roll back.');
				}
			}

			$installed = $updater->apply($release, \OpcMcp\Server::VERSION, true);
			$this->clearTemplateCache();
			$this->session->data['mcp_success'] = ($older ? 'Rolled back to version ' : 'Installed version ') . $installed . '.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back('/updates');
	}

	public function rollback() {
		if (!$this->guard('/updates')) {
			return;
		}

		try {
			$version = $this->updater()->rollback();
			$this->clearTemplateCache();
			$this->session->data['mcp_success'] = 'Restored version ' . $version . '.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back('/updates');
	}

	private function page($page) {
		$this->load->language($this->route);
		$titles = array('connection' => 'Connection', 'tools' => 'Tools', 'code' => 'Code', 'activity' => 'Activity', 'audit' => 'Audit', 'security' => 'Security', 'updates' => 'Updates');
		$title = 'MCP Tools: ' . $titles[$page];
		$this->document->setTitle($title);
		$this->load->model('extension/module/opc_mcp_tools');

		$token = 'user_token=' . $this->session->data['user_token'];
		$link = $this->url->link($this->route, $token, true);
		$data = array('page' => $page, 'title' => $title, 'version' => \OpcMcp\Server::VERSION);

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module', true)),
			array('text' => $this->language->get('heading_title'), 'href' => $link),
		);

		foreach (array('success', 'error', 'new_key') as $flash) {
			$data[$flash] = isset($this->session->data['mcp_' . $flash]) ? $this->session->data['mcp_' . $flash] : '';
			unset($this->session->data['mcp_' . $flash]);
		}

		$data['tables_ok'] = $this->model_extension_module_opc_mcp_tools->tablesExist();
		$data['can_modify'] = $this->user->hasPermission('modify', $this->route);

		// Covers upgrades from 1.1.0, where install() does not run again.
		if ($data['can_modify']) {
			$this->registerMenu();
		}

		$settings = $this->settings();

		foreach ($settings as $key => $value) {
			$data[$key] = $value;
		}

		foreach (array('' => 'connection', '/tools' => 'tools', '/code' => 'code', '/activity' => 'activity', '/audit' => 'audit', '/security' => 'security', '/updates' => 'updates') as $path => $name) {
			$data['nav'][] = array('text' => $titles[$name], 'href' => $this->url->link($this->route . $path, $token, true), 'active' => $name === $page);
		}

		$catalog = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
		$data['endpoint'] = rtrim($catalog, '/') . '/index.php?route=extension/opc_mcp_tools/server';
		$data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=module', true);
		$data['user_token'] = $this->session->data['user_token'];

		foreach (array('save' => 'save', 'save_tools' => 'saveTools', 'save_security' => 'saveSecurity', 'add_key' => 'addKey', 'key' => 'keyAction', 'purge' => 'purgeLogs', 'check' => 'checkUpdate', 'update' => 'update', 'install_release' => 'installRelease', 'rollback' => 'rollback', 'modification' => 'modification', 'audit_enable' => 'auditEnable', 'audit_disable' => 'auditDisable', 'audit_triggers' => 'auditTriggers', 'audit_settings' => 'auditSettings', 'audit_purge' => 'auditPurge') as $name => $method) {
			$data['action_' . $name] = $this->url->link($this->route . '/' . $method, $token, true);
		}

		if ($page === 'connection') {
			$data['keys'] = $data['tables_ok'] ? $this->model_extension_module_opc_mcp_tools->listKeys() : array();
			$data += $this->updateInfo();
			$data['updates_url'] = $this->url->link($this->route . '/updates', $token, true);
		} elseif ($page === 'tools') {
			$on = \OpcMcp\Groups::enabled($settings['module_opc_mcp_tools_disabled_groups'], $settings['module_opc_mcp_tools_optin_groups']);

			foreach (\OpcMcp\Groups::ALL as $key => $group) {
				$instance = new $group['class']($this->registry);
				$tools = array();

				foreach ($instance->definitions() as $def) {
					$tools[] = array('name' => $def['name'], 'title' => $def['title'], 'write' => !empty($def['write']));
				}

				$data['groups'][] = array('key' => $key, 'label' => $group['label'], 'help' => $group['help'], 'enabled' => isset($on[$key]), 'tools' => $tools);
			}
		} elseif ($page === 'code') {
			$on = \OpcMcp\Groups::enabled($settings['module_opc_mcp_tools_disabled_groups'], $settings['module_opc_mcp_tools_optin_groups']);
			$data['code_on'] = isset($on['code']);
			$data['mods'] = $this->model_extension_module_opc_mcp_tools->mcpModifications();
			$data['modifications_url'] = $this->url->link('marketplace/modification', $token, true);
			$data['tools_url'] = $this->url->link($this->route . '/tools', $token, true);
		} elseif ($page === 'activity') {
			$data += $this->logData($token);
		} elseif ($page === 'audit') {
			$data += $this->auditData($token, $settings);
		} elseif ($page === 'updates') {
			$data += $this->updateInfo();
			$data['history'] = array();

			foreach ($this->releaseHistory() as $item) {
				$item['older'] = version_compare($item['version'], \OpcMcp\Server::VERSION, '<');
				$data['history'][] = $item;
			}
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view($this->route, $data));
	}

	private function cronData($settings) {
		$can = function ($dir) {
			return @is_dir($dir);
		};
		$bindir = defined('PHP_BINDIR') ? PHP_BINDIR : '';
		$email = trim((string)$settings['module_opc_mcp_tools_audit_email']);

		if ($email === '') {
			$email = trim((string)$this->config->get('config_email'));
		}

		$plan = \OpcMcp\Audit::cronPlan(array(
			'system_dir'    => DIR_SYSTEM,
			'php_bindir'    => $bindir,
			'php_cli_exists' => $bindir !== '' && @is_file($bindir . '/php'),
			'email'         => $email,
			'has'           => array('cpanel' => $can('/usr/local/cpanel') || $can('/var/cpanel'), 'plesk' => $can('/usr/local/psa'), 'directadmin' => $can('/usr/local/directadmin')),
		));

		$dir = (defined('DIR_STORAGE') ? rtrim(DIR_STORAGE, '/\\') : rtrim(DIR_SYSTEM, '/\\') . '/storage') . '/opc_mcp_monitor';
		$baseline = @filemtime($dir . '/baseline.json');
		$last = array();

		if (@is_file($dir . '/last_run.json')) {
			$last = json_decode((string)@file_get_contents($dir . '/last_run.json'), true);
			$last = is_array($last) ? $last : array();
		}

		$listed = null;
		$off = array_map('trim', explode(',', (string)ini_get('disable_functions')));

		if (DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec') && !in_array('shell_exec', $off, true)) {
			$out = @shell_exec('crontab -l 2>/dev/null');

			if (is_string($out) && $out !== '') {
				$listed = strpos($out, 'opcmcp/monitor.php') !== false;
			}
		}

		return array(
			'audit_cron'       => $plan,
			'audit_cron_state' => \OpcMcp\Audit::cronState((int)$baseline, isset($last['time']) ? (int)strtotime($last['time']) : 0, isset($last['count']) ? $last['count'] : 0, $listed, time()),
			'audit_cron_listed' => $listed,
		);
	}

	private function auditData($token, $settings) {
		$audit = new \OpcMcp\Audit($this->registry);
		$get = $this->request->get;
		$ok = $audit->tablesExist();
		$tab = isset($get['tab']) && in_array($get['tab'], array('admin', 'db', 'check', 'setup'), true) ? $get['tab'] : 'admin';
		$tab = $ok ? $tab : 'setup';

		$data = array(
			'audit_ok'              => $ok,
			'audit_tab'             => $tab,
			'audit_events_on'       => (int)$settings['module_opc_mcp_tools_audit_events'],
			'audit_events_active'   => $ok ? $audit->activeEvents() : 0,
			'audit_events_expected' => count(\OpcMcp\Audit::eventDefs()),
			'audit_triggers_on'     => (int)$settings['module_opc_mcp_tools_audit_triggers'],
			'audit_triggers_have'   => $ok ? count($audit->installedTriggers()) : 0,
			'audit_triggers_want'   => $audit->expectedTriggers(),
			'audit_summary'         => $audit->summary(),
			'audit_tabs'            => array(),
			'audit_tables'          => \OpcMcp\Audit::watchedTables(),
		);

		foreach (array('admin' => 'Admin actions', 'db' => 'Database changes', 'check' => 'Check', 'setup' => 'Setup') as $key => $text) {
			$data['audit_tabs'][] = array('key' => $key, 'text' => $text, 'href' => $this->url->link($this->route . '/audit', $token . '&tab=' . $key, true), 'active' => $key === $tab);
		}

		$data['audit_monitor'] = 'php ' . DIR_SYSTEM . 'library/opcmcp/monitor.php';
		$data = array_merge($data, $this->cronData($settings));

		if (!$ok || $tab === 'setup') {
			return $data;
		}

		if ($tab === 'check') {
			$days = isset($get['days']) && in_array((int)$get['days'], array(1, 7, 30), true) ? (int)$get['days'] : 1;
			$db = $this->db;
			$since = $db->query("SELECT DATE_FORMAT(NOW() - INTERVAL " . $days . " DAY, '%Y-%m-%d %H:%i:%s') AS s")->row['s'];
			list($findings, $admins, $now) = \OpcMcp\Audit::findings(function ($sql) use ($db) {
				return $db->query($sql)->rows;
			}, DB_PREFIX, $since);

			$data['audit_days'] = $days;
			$data['audit_findings'] = $findings;
			$data['audit_admins'] = $admins;
			$data['audit_now'] = $now;

			return $data;
		}

		$page = isset($get['page']) ? max(1, (int)$get['page']) : 1;
		$perPage = 50;
		$names = $tab === 'admin' ? array('event', 'user', 'ip', 'flagged') : array('table', 'db_user', 'source', 'flagged');
		$filter = array();
		$query = '';

		foreach ($names as $name) {
			$filter[$name] = isset($get['f_' . $name]) ? trim((string)$get['f_' . $name]) : '';
			$query .= '&f_' . $name . '=' . urlencode($filter[$name]);
		}

		$result = $tab === 'admin' ? $audit->adminRows($filter, $perPage, ($page - 1) * $perPage) : $audit->dbRows($filter, $perPage, ($page - 1) * $perPage);

		$pagination = new Pagination();
		$pagination->total = $result['total'];
		$pagination->page = $page;
		$pagination->limit = $perPage;
		$pagination->url = $this->url->link($this->route . '/audit', $token . '&tab=' . $tab . $query . '&page={page}', true);

		$data['audit_filter'] = $filter;
		$data['audit_total'] = $result['total'];
		$data['audit_rows'] = $result['rows'];
		$data['audit_pagination'] = $pagination->render();

		return $data;
	}

	private function logData($token) {
		$tool = isset($this->request->get['filter_tool']) ? (string)$this->request->get['filter_tool'] : '';
		$status = isset($this->request->get['filter_status']) ? (string)$this->request->get['filter_status'] : '';
		$page = isset($this->request->get['page']) ? max(1, (int)$this->request->get['page']) : 1;
		$perPage = 50;

		$logs = $this->model_extension_module_opc_mcp_tools->tablesExist() ? $this->model_extension_module_opc_mcp_tools->logs($perPage, ($page - 1) * $perPage, $tool, $status) : array('total' => 0, 'rows' => array());
		$data = array('logs' => array(), 'filter_tool' => $tool, 'filter_status' => $status, 'log_total' => $logs['total']);

		foreach ($logs['rows'] as $row) {
			$row['arguments'] = $this->prettyJson($row['arguments']);
			$row['before_data'] = $this->prettyJson($row['before_data']);
			$data['logs'][] = $row;
		}

		$pagination = new Pagination();
		$pagination->total = $logs['total'];
		$pagination->page = $page;
		$pagination->limit = $perPage;
		$pagination->url = $this->url->link($this->route . '/activity', $token . '&filter_tool=' . urlencode($tool) . '&filter_status=' . urlencode($status) . '&page={page}', true);
		$data['pagination'] = $pagination->render();

		return $data;
	}

	/** Release info for the Connection and Updates pages; asks GitHub at most once a day. */
	private function updateInfo() {
		$this->load->model('setting/setting');
		$cache = $this->model_setting_setting->getSetting('opc_mcp_tools_update');
		$release = !empty($cache['opc_mcp_tools_update_release']) ? json_decode($cache['opc_mcp_tools_update_release'], true) : null;
		$checked = isset($cache['opc_mcp_tools_update_checked']) ? (int)$cache['opc_mcp_tools_update_checked'] : 0;

		if ($checked < time() - 86400) {
			try {
				$release = $this->refreshRelease();
			} catch (\RuntimeException $e) {
				$this->cacheRelease($release);
			}
		}

		$updater = $this->updater();
		$backup = $updater->lastBackup();

		return array(
			'release'    => $release && version_compare($release['version'], \OpcMcp\Server::VERSION, '>') ? $release : null,
			'can_update' => $updater->canVerify(),
			'backup'     => $backup ? $backup['from'] : '',
		);
	}

	private function refreshRelease() {
		$updater = $this->updater();
		$release = $updater->latest();

		try {
			$history = $updater->history();
		} catch (\RuntimeException $e) {
			$history = null;
		}

		foreach ($history ? $history : array() as $item) {
			if ($item['version'] === $release['version']) {
				$release['notes'] = $item['notes'];
			}
		}

		$this->cacheRelease($release, $history);

		return $release;
	}

	/** Cached changelog entries, newest first. */
	private function releaseHistory() {
		$this->load->model('setting/setting');
		$cache = $this->model_setting_setting->getSetting('opc_mcp_tools_update');
		$list = !empty($cache['opc_mcp_tools_update_history']) ? json_decode($cache['opc_mcp_tools_update_history'], true) : array();

		return is_array($list) ? $list : array();
	}

	private function cacheRelease($release, $history = null) {
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('opc_mcp_tools_update', array(
			'opc_mcp_tools_update_checked' => time(),
			'opc_mcp_tools_update_release' => $release ? json_encode($release) : '',
			'opc_mcp_tools_update_history' => json_encode($history === null ? $this->releaseHistory() : $history),
		));
	}

	private function updater() {
		return new \OpcMcp\Updater(array('admin' => DIR_APPLICATION, 'catalog' => DIR_CATALOG, 'system' => DIR_SYSTEM), DIR_STORAGE . 'opcmcp_backup');
	}

	private function clearTemplateCache() {
		foreach (glob(DIR_CACHE . '{template/,??/}*.php', GLOB_BRACE) ?: array() as $file) {
			@unlink($file);
		}
	}

	private function registerMenu() {
		$this->load->model('setting/event');

		if (!$this->model_setting_event->getEventByCode('opc_mcp_tools')) {
			$this->model_setting_event->addEvent('opc_mcp_tools', 'admin/view/common/column_left/before', $this->route . '/menu');
		}
	}

	private function settings() {
		$this->load->model('setting/setting');

		return array_merge(self::$defaults, array_intersect_key($this->model_setting_setting->getSetting('module_opc_mcp_tools'), self::$defaults));
	}

	/** editSetting() replaces the whole group, so always write every key. */
	private function saveSettings(array $changes) {
		$values = array_merge($this->settings(), $changes);
		$this->model_setting_setting->editSetting('module_opc_mcp_tools', $values);
	}

	private function saved($path = '', $args = '') {
		$this->load->language($this->route);
		$this->session->data['mcp_success'] = $this->language->get('text_success');
		$this->back($path, $args);
	}

	public function addKey() {
		if (!$this->guard()) {
			return;
		}

		$this->load->model('extension/module/opc_mcp_tools');
		$name = isset($this->request->post['name']) ? html_entity_decode($this->request->post['name'], ENT_QUOTES, 'UTF-8') : '';
		$permission = isset($this->request->post['permission']) && $this->request->post['permission'] === 'write' ? 'write' : 'read';

		$this->session->data['mcp_new_key'] = $this->model_extension_module_opc_mcp_tools->createKey($name, $permission);
		$this->back();
	}

	public function keyAction() {
		if (!$this->guard()) {
			return;
		}

		$this->load->model('extension/module/opc_mcp_tools');
		$keyId = isset($this->request->post['key_id']) ? (int)$this->request->post['key_id'] : 0;
		$action = isset($this->request->post['key_action']) ? $this->request->post['key_action'] : '';

		switch ($action) {
			case 'enable':
				$this->model_extension_module_opc_mcp_tools->setKeyStatus($keyId, 1);
				break;
			case 'disable':
				$this->model_extension_module_opc_mcp_tools->setKeyStatus($keyId, 0);
				break;
			case 'read':
			case 'write':
				$this->model_extension_module_opc_mcp_tools->setKeyPermission($keyId, $action);
				break;
			case 'delete':
				$this->model_extension_module_opc_mcp_tools->deleteKey($keyId);
				break;
		}

		$this->back();
	}

	public function purgeLogs() {
		if (!$this->guard('/activity')) {
			return;
		}

		$this->load->model('extension/module/opc_mcp_tools');
		$days = isset($this->request->post['days']) ? max(1, (int)$this->request->post['days']) : 90;
		$this->model_extension_module_opc_mcp_tools->purgeLogs($days);
		$this->back('/activity');
	}

	private function guard($path = '') {
		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('modify', $this->route)) {
			$this->load->language($this->route);
			$this->session->data['mcp_error'] = $this->language->get('error_permission');
			$this->back($path);

			return false;
		}

		return true;
	}

	private function back($path = '', $args = '') {
		$this->response->redirect($this->url->link($this->route . $path, 'user_token=' . $this->session->data['user_token'] . $args, true));
	}

	private function validIpRule($rule) {
		if (strpos($rule, '/') !== false) {
			list($ip, $bits) = explode('/', $rule, 2);

			if (!ctype_digit($bits)) {
				return false;
			}

			$max = strpos($ip, ':') !== false ? 128 : 32;

			return filter_var($ip, FILTER_VALIDATE_IP) && (int)$bits <= $max;
		}

		return (bool)filter_var($rule, FILTER_VALIDATE_IP);
	}

	private function prettyJson($json) {
		if ($json === '' || $json === null) {
			return '';
		}

		$decoded = json_decode($json, true);

		if ($decoded === null) {
			return $json;
		}

		$pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		return strlen($pretty) > 20000 ? substr($pretty, 0, 20000) . "\n..." : $pretty;
	}
}
