<?php
namespace OpcMcp\Tools;

use OpcMcp\Schema as S;

/** Read-only view of the audit trail: who changed what in the admin, the database and the files. Off until switched on. */
class Audit extends Base {
	public function definitions() {
		return array(
			array(
				'name' => 'audit_verify', 'title' => 'Run audit check', 'method' => 'verify',
				'description' => 'Run the integrity check: missing audit hooks or triggers, database changes with no matching admin or MCP action, scripts injected into settings or content, flagged admin actions, login failures. Also returns audit status and the admin accounts. A finding is a lead, not proof.',
				'inputSchema' => S::obj(array('days' => S::int('Look back this many days (1-30)', 1, 30, 1))),
			),
			array(
				'name' => 'audit_admin_actions', 'title' => 'List admin actions', 'method' => 'adminActions',
				'description' => 'Newest first: what admin users changed (settings, extensions, OCMOD, users, API access, files), with user, IP, time and a flag when risky. Secret values are never stored.',
				'inputSchema' => S::obj(array(
					'event'   => S::str('Event prefix, e.g. setting, extension, modification, user, login'),
					'user'    => S::str('Admin username'),
					'ip'      => S::str('IP address'),
					'flagged' => S::bool('Only flagged entries', false),
					'limit'   => S::limit(50, 200),
					'offset'  => S::int('Skip this many rows', 0),
				)),
			),
			array(
				'name' => 'audit_db_changes', 'title' => 'List database changes', 'method' => 'dbChanges',
				'description' => 'Newest first: changes recorded by database triggers on sensitive tables, with the database user, connection and who did it (admin user, MCP key, or nobody known). Rows with no actor came from outside the admin and MCP: a script, phpMyAdmin or an intruder.',
				'inputSchema' => S::obj(array(
					'table'   => S::str('Table name without prefix, e.g. user, setting, modification'),
					'source'  => S::str('admin, mcp or none (none = neither)'),
					'db_user' => S::str('Database user prefix'),
					'flagged' => S::bool('Only rows with script-like content', false),
					'limit'   => S::limit(50, 200),
					'offset'  => S::int('Skip this many rows', 0),
				)),
			),
			array(
				'name' => 'audit_file_changes', 'title' => 'Last file monitor report', 'method' => 'fileChanges',
				'description' => 'The report of the last run of the file monitor (cron): new or changed code files, shells in image folders, injected scripts. Returns nothing if the monitor never ran.',
				'inputSchema' => S::obj(),
			),
		);
	}

	private function audit() {
		$audit = new \OpcMcp\Audit($this->registry);

		if (!$audit->tablesExist()) {
			throw new \OpcMcp\ToolException('The audit trail is not set up. Turn it on in Admin > Extensions > MCP Tools > Audit > Setup.');
		}

		return $audit;
	}

	public function verify(array $args) {
		$audit = $this->audit();
		$days = max(1, min(30, (int)$this->arg($args, 'days', 1)));
		$db = $this->db;
		$since = $db->query("SELECT DATE_FORMAT(NOW() - INTERVAL " . $days . " DAY, '%Y-%m-%d %H:%i:%s') AS s")->row['s'];
		list($findings, $admins, $now) = \OpcMcp\Audit::findings(function ($sql) use ($db) {
			return $db->query($sql)->rows;
		}, $this->p, $since);

		$out = array();

		foreach ($findings as $f) {
			$out[] = array('severity' => strtolower($f[0]), 'code' => $f[1], 'subject' => $f[2], 'detail' => $f[3]);
		}

		return array(
			'checked_at' => $now, 'since' => $since, 'findings' => $out, 'count' => count($out),
			'status' => array('hooks_active' => $audit->activeEvents(), 'hooks_expected' => count(\OpcMcp\Audit::eventDefs()), 'triggers_installed' => count($audit->installedTriggers()), 'triggers_expected' => $audit->expectedTriggers()),
			'admin_accounts' => $admins,
			'note' => 'A finding is a lead, not proof. Deployments and legitimate SQL also appear. Confirm each one with the owner.',
		);
	}

	public function adminActions(array $args) {
		$res = $this->audit()->adminRows(array(
			'event' => (string)$this->arg($args, 'event', ''), 'user' => (string)$this->arg($args, 'user', ''),
			'ip' => (string)$this->arg($args, 'ip', ''), 'flagged' => !empty($args['flagged']),
		), $this->limit($args, 50, 200), $this->offset($args));

		$rows = array();

		foreach ($res['rows'] as $r) {
			$rows[] = array(
				'time' => $r['date_added'], 'user' => $r['username'], 'ip' => $r['ip'], 'event' => $r['event'], 'target' => $r['target'],
				'flags' => $r['flags'], 'before' => $r['old_preview'], 'after' => $r['new_preview'], 'route' => $r['route'],
			);
		}

		return array('total' => $res['total'], 'count' => count($rows), 'actions' => $rows);
	}

	public function dbChanges(array $args) {
		$res = $this->audit()->dbRows(array(
			'table' => (string)$this->arg($args, 'table', ''), 'source' => (string)$this->arg($args, 'source', ''),
			'db_user' => (string)$this->arg($args, 'db_user', ''), 'flagged' => !empty($args['flagged']),
		), $this->limit($args, 50, 200), $this->offset($args));

		$rows = array();

		foreach ($res['rows'] as $r) {
			$rows[] = array(
				'time' => $r['ts'], 'table' => $r['tbl'], 'action' => $r['action'], 'id' => $r['pk'], 'detail' => $r['detail'],
				'db_user' => $r['db_user'], 'connection' => $r['conn_user'] . ' #' . $r['conn_id'], 'actor' => $r['actor'], 'flags' => $r['flags'],
			);
		}

		return array('total' => $res['total'], 'count' => count($rows), 'changes' => $rows);
	}

	public function fileChanges(array $args) {
		$storage = defined('DIR_STORAGE') ? rtrim(DIR_STORAGE, '/\\') : '';
		$file = $storage . '/opc_mcp_monitor/last_report.json';

		if ($storage === '' || !is_file($file)) {
			return array('ran' => false, 'note' => 'The file monitor has not run. Set it up with cron: see Admin > MCP Tools > Audit > Setup.');
		}

		$data = json_decode((string)file_get_contents($file), true);

		return is_array($data) ? array('ran' => true) + $data : array('ran' => false, 'note' => 'The last report could not be read.');
	}
}
