<?php
class ModelExtensionModuleOpcMcpTools extends Model {
	private function store() {
		return new \OpcMcp\KeyStore($this->db, DB_PREFIX);
	}

	public function install() {
		$this->store()->install();

		try {
			$audit = new \OpcMcp\Audit($this->registry);
			$audit->installTables();
		} catch (\Exception $e) {
			// the audit trail is optional; it can be set up later from the Audit page
		}
	}

	/** Removes hooks, triggers and every table of the module. */
	public function uninstall() {
		try {
			$audit = new \OpcMcp\Audit($this->registry);
			$audit->uninstall();
		} catch (\Exception $e) {
			// a missing event table must never block removing the module
		}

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

	public function mcpModifications() {
		$rows = $this->db->query("SELECT modification_id, name, code, status, xml FROM `" . DB_PREFIX . "modification` WHERE code LIKE 'opcmcp\\_%' ORDER BY date_added DESC")->rows;

		foreach ($rows as &$row) {
			$row['checksum'] = sha1($row['xml']);
			$row['pretty'] = $this->prettyXml($row['xml']);
		}

		return $rows;
	}

	/** Indented copy for reading; the stored XML is left as it is. */
	private function prettyXml($xml) {
		$previous = libxml_use_internal_errors(true);
		$dom = new DOMDocument();
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput = true;
		$ok = $xml !== '' && $dom->loadXML($xml, LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		return $ok ? $dom->saveXML($dom->documentElement) : $xml;
	}

	/** Enabling requires the checksum of the XML that was shown, so nothing unreviewed goes live. */
	public function setModificationStatus($modificationId, $status, $checksum) {
		foreach ($this->mcpModifications() as $row) {
			if ((int)$row['modification_id'] === (int)$modificationId && (!$status || hash_equals($row['checksum'], $checksum))) {
				$this->db->query("UPDATE `" . DB_PREFIX . "modification` SET status = '" . ($status ? 1 : 0) . "' WHERE modification_id = '" . (int)$modificationId . "'");

				return true;
			}
		}

		return false;
	}
}
