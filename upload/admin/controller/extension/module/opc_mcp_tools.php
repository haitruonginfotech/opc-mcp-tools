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

		foreach (array('' => 'Connection', '/tools' => 'Tools', '/code' => 'Code', '/activity' => 'Activity', '/security' => 'Security') as $path => $name) {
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
		if (!$this->guard()) {
			return;
		}

		try {
			$release = $this->refreshRelease();
			$this->session->data['mcp_success'] = version_compare($release['version'], \OpcMcp\Server::VERSION, '>') ? 'Version ' . $release['version'] . ' is available.' : 'You are running the latest version.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back();
	}

	public function update() {
		if (!$this->guard()) {
			return;
		}

		try {
			$version = $this->updater()->apply($this->refreshRelease(), \OpcMcp\Server::VERSION);
			$this->clearTemplateCache();
			$this->session->data['mcp_success'] = 'Updated to version ' . $version . '.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back();
	}

	public function rollback() {
		if (!$this->guard()) {
			return;
		}

		try {
			$version = $this->updater()->rollback();
			$this->clearTemplateCache();
			$this->session->data['mcp_success'] = 'Restored version ' . $version . '.';
		} catch (\RuntimeException $e) {
			$this->session->data['mcp_error'] = $e->getMessage();
		}

		$this->back();
	}

	private function page($page) {
		$this->load->language($this->route);
		$titles = array('connection' => 'Connection', 'tools' => 'Tools', 'code' => 'Code', 'activity' => 'Activity', 'security' => 'Security');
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

		foreach (array('' => 'connection', '/tools' => 'tools', '/code' => 'code', '/activity' => 'activity', '/security' => 'security') as $path => $name) {
			$data['nav'][] = array('text' => $titles[$name], 'href' => $this->url->link($this->route . $path, $token, true), 'active' => $name === $page);
		}

		$catalog = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
		$data['endpoint'] = rtrim($catalog, '/') . '/index.php?route=extension/opc_mcp_tools/server';
		$data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=module', true);
		$data['user_token'] = $this->session->data['user_token'];

		foreach (array('save' => 'save', 'save_tools' => 'saveTools', 'save_security' => 'saveSecurity', 'add_key' => 'addKey', 'key' => 'keyAction', 'purge' => 'purgeLogs', 'check' => 'checkUpdate', 'update' => 'update', 'rollback' => 'rollback', 'modification' => 'modification') as $name => $method) {
			$data['action_' . $name] = $this->url->link($this->route . '/' . $method, $token, true);
		}

		if ($page === 'connection') {
			$data['keys'] = $data['tables_ok'] ? $this->model_extension_module_opc_mcp_tools->listKeys() : array();
			$data += $this->updateInfo();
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
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view($this->route, $data));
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

	/** Release info for the Connection page; asks GitHub at most once a day. */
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
		$release = $this->updater()->latest();
		$this->cacheRelease($release);

		return $release;
	}

	private function cacheRelease($release) {
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('opc_mcp_tools_update', array(
			'opc_mcp_tools_update_checked' => time(),
			'opc_mcp_tools_update_release' => $release ? json_encode($release) : '',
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

	private function saved($path = '') {
		$this->load->language($this->route);
		$this->session->data['mcp_success'] = $this->language->get('text_success');
		$this->back($path);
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

	private function back($path = '') {
		$this->response->redirect($this->url->link($this->route . $path, 'user_token=' . $this->session->data['user_token'], true));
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
