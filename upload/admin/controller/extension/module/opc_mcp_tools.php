<?php
class ControllerExtensionModuleOpcMcpTools extends Controller {
	private $route = 'extension/module/opc_mcp_tools';

	public function install() {
		$this->load->model('extension/module/opc_mcp_tools');
		$this->model_extension_module_opc_mcp_tools->install();

		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('module_opc_mcp_tools', array(
			'module_opc_mcp_tools_status'       => 0,
			'module_opc_mcp_tools_url_key'      => 1,
			'module_opc_mcp_tools_trust_cf'     => 0,
			'module_opc_mcp_tools_ip_allowlist' => '',
			'module_opc_mcp_tools_log_reads'    => 0,
			'module_opc_mcp_tools_log_days'     => 90,
			'module_opc_mcp_tools_sku_from_model' => 0,
		));
	}

	public function uninstall() {
		$this->load->model('extension/module/opc_mcp_tools');
		$this->model_extension_module_opc_mcp_tools->uninstall();

		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('module_opc_mcp_tools');
	}

	public function index() {
		$this->load->language($this->route);
		$this->document->setTitle($this->language->get('heading_title'));
		$this->load->model('extension/module/opc_mcp_tools');
		$this->load->model('setting/setting');

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module', true)),
			array('text' => $this->language->get('heading_title'), 'href' => $this->url->link($this->route, $token, true)),
		);

		foreach (array('success', 'error', 'new_key') as $flash) {
			$data[$flash] = isset($this->session->data['mcp_' . $flash]) ? $this->session->data['mcp_' . $flash] : '';
			unset($this->session->data['mcp_' . $flash]);
		}

		$data['tables_ok'] = $this->model_extension_module_opc_mcp_tools->tablesExist();

		$settings = $this->model_setting_setting->getSetting('module_opc_mcp_tools');
		$defaults = array(
			'module_opc_mcp_tools_status' => 0, 'module_opc_mcp_tools_url_key' => 1, 'module_opc_mcp_tools_trust_cf' => 0,
			'module_opc_mcp_tools_ip_allowlist' => '', 'module_opc_mcp_tools_log_reads' => 0, 'module_opc_mcp_tools_log_days' => 90,
			'module_opc_mcp_tools_sku_from_model' => 0,
		);

		foreach ($defaults as $key => $default) {
			$data[$key] = array_key_exists($key, $settings) ? $settings[$key] : $default;
		}

		$catalog = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
		$data['endpoint'] = rtrim($catalog, '/') . '/index.php?route=extension/opc_mcp_tools/server';

		$data['keys'] = $data['tables_ok'] ? $this->model_extension_module_opc_mcp_tools->listKeys() : array();

		$filterTool = isset($this->request->get['filter_tool']) ? (string)$this->request->get['filter_tool'] : '';
		$filterStatus = isset($this->request->get['filter_status']) ? (string)$this->request->get['filter_status'] : '';
		$page = isset($this->request->get['page']) ? max(1, (int)$this->request->get['page']) : 1;
		$perPage = 50;

		$logs = $data['tables_ok'] ? $this->model_extension_module_opc_mcp_tools->logs($perPage, ($page - 1) * $perPage, $filterTool, $filterStatus) : array('total' => 0, 'rows' => array());
		$data['logs'] = array();

		foreach ($logs['rows'] as $row) {
			$data['logs'][] = array(
				'log_id'      => $row['log_id'],
				'date_added'  => $row['date_added'],
				'key_name'    => $row['key_name'],
				'tool'        => $row['tool'],
				'status'      => $row['status'],
				'message'     => $row['message'],
				'ip'          => $row['ip'],
				'duration_ms' => $row['duration_ms'],
				'arguments'   => $this->prettyJson($row['arguments']),
				'before_data' => $this->prettyJson($row['before_data']),
			);
		}

		$data['filter_tool'] = $filterTool;
		$data['filter_status'] = $filterStatus;
		$data['log_total'] = $logs['total'];

		$pagination = new Pagination();
		$pagination->total = $logs['total'];
		$pagination->page = $page;
		$pagination->limit = $perPage;
		$pagination->url = $this->url->link($this->route, $token . '&filter_tool=' . urlencode($filterTool) . '&filter_status=' . urlencode($filterStatus) . '&page={page}#tab-log', true);
		$data['pagination'] = $pagination->render();

		$data['action_save'] = $this->url->link($this->route . '/save', $token, true);
		$data['action_add_key'] = $this->url->link($this->route . '/addKey', $token, true);
		$data['action_key'] = $this->url->link($this->route . '/keyAction', $token, true);
		$data['action_purge'] = $this->url->link($this->route . '/purgeLogs', $token, true);
		$data['action_filter'] = $this->url->link($this->route, $token, true);
		$data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=module', true);
		$data['user_token'] = $this->session->data['user_token'];
		$data['can_modify'] = $this->user->hasPermission('modify', $this->route);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view($this->route, $data));
	}

	public function save() {
		if (!$this->guard()) {
			return;
		}

		$post = $this->request->post;
		$allowlist = isset($post['module_opc_mcp_tools_ip_allowlist']) ? trim(html_entity_decode($post['module_opc_mcp_tools_ip_allowlist'], ENT_QUOTES, 'UTF-8')) : '';

		foreach (preg_split('/[\s,]+/', $allowlist) as $entry) {
			if ($entry !== '' && !$this->validIpRule($entry)) {
				$this->load->language($this->route);
				$this->session->data['mcp_error'] = sprintf($this->language->get('error_ip'), $entry);

				return $this->back();
			}
		}

		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('module_opc_mcp_tools', array(
			'module_opc_mcp_tools_status'       => !empty($post['module_opc_mcp_tools_status']) ? 1 : 0,
			'module_opc_mcp_tools_url_key'      => !empty($post['module_opc_mcp_tools_url_key']) ? 1 : 0,
			'module_opc_mcp_tools_trust_cf'     => !empty($post['module_opc_mcp_tools_trust_cf']) ? 1 : 0,
			'module_opc_mcp_tools_ip_allowlist' => $allowlist,
			'module_opc_mcp_tools_log_reads'    => !empty($post['module_opc_mcp_tools_log_reads']) ? 1 : 0,
			'module_opc_mcp_tools_log_days'     => isset($post['module_opc_mcp_tools_log_days']) ? max(1, min(3650, (int)$post['module_opc_mcp_tools_log_days'])) : 90,
			'module_opc_mcp_tools_sku_from_model' => !empty($post['module_opc_mcp_tools_sku_from_model']) ? 1 : 0,
		));

		$this->load->language($this->route);
		$this->session->data['mcp_success'] = $this->language->get('text_success');
		$this->back();
	}

	public function addKey() {
		if (!$this->guard()) {
			return;
		}

		$this->load->model('extension/module/opc_mcp_tools');
		$name = isset($this->request->post['name']) ? html_entity_decode($this->request->post['name'], ENT_QUOTES, 'UTF-8') : '';
		$permission = isset($this->request->post['permission']) && $this->request->post['permission'] === 'write' ? 'write' : 'read';

		$this->session->data['mcp_new_key'] = $this->model_extension_module_opc_mcp_tools->createKey($name, $permission);
		$this->back('#tab-keys');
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

		$this->back('#tab-keys');
	}

	public function purgeLogs() {
		if (!$this->guard()) {
			return;
		}

		$this->load->model('extension/module/opc_mcp_tools');
		$days = isset($this->request->post['days']) ? max(1, (int)$this->request->post['days']) : 90;
		$this->model_extension_module_opc_mcp_tools->purgeLogs($days);
		$this->back('#tab-log');
	}

	private function guard() {
		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('modify', $this->route)) {
			$this->load->language($this->route);
			$this->session->data['mcp_error'] = $this->language->get('error_permission');
			$this->back();

			return false;
		}

		return true;
	}

	private function back($anchor = '') {
		$this->response->redirect($this->url->link($this->route, 'user_token=' . $this->session->data['user_token'], true) . $anchor);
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
