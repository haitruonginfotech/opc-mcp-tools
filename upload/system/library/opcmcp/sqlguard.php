<?php
namespace OpcMcp;

/**
 * Validator for ad-hoc read-only SQL (run_select_query). One layer of several:
 * the statement also runs inside START TRANSACTION READ ONLY with a statement
 * time limit, and secret-looking result columns are redacted.
 *
 * The SQL is tokenized (string literals, "double" and `backtick` quoting, parentheses)
 * so keyword/table checks see the real structure and cannot be hidden inside quotes.
 */
class SqlGuard {
	private $prefix;

	/**
	 * Tables never readable through raw SQL (names without prefix). Customer, setting and
	 * key/log data have dedicated tools that strip secrets; raw SQL could rename columns
	 * (aliases, functions) and bypass result redaction.
	 */
	private static $blockedTables = array(
		'user', 'user_login', 'api', 'api_ip', 'api_session', 'session', 'setting',
		'customer', 'customer_login', 'customer_online', 'customer_affiliate', 'customer_approval',
		'opc_mcp_tools_key', 'opc_mcp_tools_log', 'opc_mcp_tools_audit', 'opc_mcp_tools_audit_db',
	);

	private static $blockedWords = array(
		'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'DROP', 'ALTER', 'CREATE', 'TRUNCATE', 'RENAME', 'GRANT', 'REVOKE',
		'CALL', 'HANDLER', 'LOAD', 'LOCK', 'UNLOCK', 'SET', 'DO', 'PREPARE', 'EXECUTE', 'DEALLOCATE', 'OUTFILE',
		'DUMPFILE', 'LOAD_FILE', 'SLEEP', 'BENCHMARK', 'GET_LOCK', 'RELEASE_LOCK', 'SHUTDOWN', 'KILL', 'INSTALL',
		'UNINSTALL', 'FLUSH', 'RESET', 'PURGE', 'OPTIMIZE', 'REPAIR', 'ANALYZE', 'CHECKSUM', 'BACKUP', 'RESTORE',
		'INTO', 'PROCEDURE', 'SIGNAL', 'RESIGNAL', 'XA', 'BINLOG', 'CHANGE', 'SAVEPOINT', 'COMMIT', 'ROLLBACK',
	);

	/** Allowed SHOW forms (after SHOW [FULL]). */
	private static $allowedShow = array('TABLES', 'COLUMNS', 'FIELDS', 'INDEX', 'INDEXES', 'KEYS', 'CREATE TABLE', 'TABLE STATUS');

	public function __construct($prefix) {
		$this->prefix = (string)$prefix;
	}

	/**
	 * @return array array('sql' => executable sql, 'type' => SELECT|SHOW|DESCRIBE|EXPLAIN|WITH, 'row_cap' => int)
	 * @throws ToolException
	 */
	public function check($sql, $maxRows) {
		$sql = trim((string)$sql);
		$sql = rtrim($sql, "; \t\r\n");

		if ($sql === '') {
			throw new ToolException('SQL is empty.');
		}

		if (strlen($sql) > 20000) {
			throw new ToolException('SQL is too long (max 20000 characters).');
		}

		// $bare: string literals replaced by '', identifiers unquoted, depth-0 markers available via $depthZero.
		list($bare, $identifiers, $depthZero) = $this->tokenize($sql);

		if (strpos($bare, ';') !== false) {
			throw new ToolException('Only one statement is allowed (no ";").');
		}

		if (preg_match('/(--|#|\/\*|\*\/)/', $bare)) {
			throw new ToolException('SQL comments are not allowed.');
		}

		if (!preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $bare, $m)) {
			throw new ToolException('Only SELECT, SHOW, DESCRIBE, EXPLAIN or WITH ... SELECT statements are allowed.');
		}

		$type = strtoupper($m[1]) === 'DESC' ? 'DESCRIBE' : strtoupper($m[1]);

		// "SHOW CREATE TABLE x" is allowed; do not let its CREATE keyword trip the check below.
		$keywordText = $type === 'SHOW' ? preg_replace('/^\s*SHOW\s+CREATE\s+TABLE\b/i', 'SHOW ', $bare) : $bare;

		foreach (self::$blockedWords as $word) {
			if (preg_match('/\b' . $word . '\b/i', $keywordText)) {
				throw new ToolException('Keyword not allowed in read-only query: ' . $word);
			}
		}

		if (preg_match('/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|@/i', $bare)) {
			throw new ToolException('Locking reads and variables (@, @@) are not allowed.');
		}

		if (preg_match('/\b(mysql|information_schema|performance_schema|sys)\s*\./i', $bare)) {
			throw new ToolException('System schemas are not allowed. Use list_tables / describe_table instead.');
		}

		if ($type === 'SHOW') {
			$allowed = false;

			foreach (self::$allowedShow as $form) {
				if (preg_match('/^\s*SHOW\s+(FULL\s+)?' . str_replace(' ', '\s+', $form) . '\b/i', $bare)) {
					$allowed = true;
					break;
				}
			}

			if (!$allowed) {
				throw new ToolException('Allowed SHOW forms: SHOW [FULL] TABLES, SHOW [FULL] COLUMNS, SHOW INDEX, SHOW CREATE TABLE, SHOW TABLE STATUS.');
			}
		}

		foreach ($identifiers as $identifier) {
			if (!preg_match('/^[A-Za-z0-9_$]+$/', $identifier)) {
				throw new ToolException('Quoted identifiers may contain only letters, digits, "_" and "$".');
			}
		}

		$words = array();

		if (preg_match_all('/[A-Za-z0-9_$]+/', $bare, $all)) {
			foreach ($all[0] as $word) {
				$words[strtolower($word)] = true;
			}
		}

		foreach (self::$blockedTables as $table) {
			if (isset($words[strtolower($this->prefix . $table)])) {
				throw new ToolException('Table "' . $this->prefix . $table . '" cannot be queried with raw SQL. '
					. ($table === 'customer' ? 'Use search_customers / get_customer.' : ($table === 'setting' ? 'Use get_settings.' : 'It is protected.')));
			}
		}

		$rowCap = (int)$maxRows;

		if ($type === 'SELECT' || $type === 'WITH') {
			// LIMIT handling only looks at depth 0, so a LIMIT inside a subquery does not count.
			if (preg_match_all('/\bLIMIT\b/i', $depthZero, $unused) === 0) {
				$sql .= ' LIMIT ' . ($rowCap + 1);
			} elseif (preg_match('/\bLIMIT\s+(\d+)\s*(?:,\s*(\d+))?\s*(?:OFFSET\s+\d+\s*)?$/i', $depthZero, $lm)) {
				$count = isset($lm[2]) && $lm[2] !== '' ? (int)$lm[2] : (int)$lm[1];

				if ($count > $rowCap) {
					throw new ToolException('LIMIT ' . $count . ' is larger than max_rows (' . $rowCap . '). Lower the LIMIT or raise max_rows (max 500).');
				}
			} else {
				throw new ToolException('The outer LIMIT must be a plain number at the end of the statement.');
			}
		}

		return array('sql' => $sql, 'type' => $type, 'row_cap' => $rowCap);
	}

	/**
	 * @return array(string $bare, string[] $identifiers, string $depthZero)
	 *   $bare       SQL with string literals replaced by '' and backtick/double-quote identifiers unquoted
	 *   $depthZero  same as $bare but with everything inside parentheses removed
	 */
	private function tokenize($sql) {
		$bare = '';
		$depthZero = '';
		$identifiers = array();
		$depth = 0;
		$len = strlen($sql);

		for ($i = 0; $i < $len; $i++) {
			$c = $sql[$i];

			if ($c === "'" || $c === '"') {
				// String literal (MariaDB treats "..." as a string unless ANSI_QUOTES). Handles \x escapes and doubled quotes.
				$j = $i + 1;
				$closed = false;

				while ($j < $len) {
					if ($sql[$j] === '\\') {
						$j += 2;
						continue;
					}

					if ($sql[$j] === $c) {
						if ($j + 1 < $len && $sql[$j + 1] === $c) {
							$j += 2;
							continue;
						}

						$closed = true;
						break;
					}

					$j++;
				}

				if (!$closed) {
					throw new ToolException('Unterminated string literal.');
				}

				$bare .= "''";

				if ($depth === 0) {
					$depthZero .= "''";
				}

				$i = $j;
				continue;
			}

			if ($c === '`') {
				$j = strpos($sql, '`', $i + 1);

				if ($j === false) {
					throw new ToolException('Unterminated `identifier`.');
				}

				$identifier = substr($sql, $i + 1, $j - $i - 1);
				$identifiers[] = $identifier;
				$bare .= ' ' . $identifier . ' ';

				if ($depth === 0) {
					$depthZero .= ' ' . $identifier . ' ';
				}

				$i = $j;
				continue;
			}

			if ($c === '(') {
				$depth++;
				$bare .= $c;
				continue;
			}

			if ($c === ')') {
				$depth--;

				if ($depth < 0) {
					throw new ToolException('Unbalanced parentheses.');
				}

				$bare .= $c;
				continue;
			}

			$bare .= $c;

			if ($depth === 0) {
				$depthZero .= $c;
			}
		}

		if ($depth !== 0) {
			throw new ToolException('Unbalanced parentheses.');
		}

		return array($bare, $identifiers, trim($depthZero));
	}
}
