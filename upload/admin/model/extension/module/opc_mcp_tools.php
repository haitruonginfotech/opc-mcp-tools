<?php
class ModelExtensionModuleOpcMcpTools extends Model {
	private function store() {
		return new \OpcMcp\KeyStore($this->db, DB_PREFIX);
	}

	public function install() {
		$this->store()->install();
	}

	public function uninstall() {
		$this->store()->uninstall();
	}

	public function tablesExist() {
		$query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(addcslashes(DB_PREFIX . 'opc_mcp_tools_key', '%_')) . "'");

		return (bool)$query->num_rows;
	}

	public function createKey($name, $permission) {
		return $this->store()->create($name, $permission);
	}

	public function listKeys() {
		return $this->store()->listKeys();
	}

	public function setKeyStatus($keyId, $status) {
		$this->store()->setStatus($keyId, $status);
	}

	public function setKeyPermission($keyId, $permission) {
		$this->store()->setPermission($keyId, $permission);
	}

	public function deleteKey($keyId) {
		$this->store()->delete($keyId);
	}

	public function logs($limit, $offset, $tool, $status) {
		return $this->store()->logs($limit, $offset, $tool, $status);
	}

	public function purgeLogs($days) {
		$this->store()->purgeLogs($days);
	}
}
