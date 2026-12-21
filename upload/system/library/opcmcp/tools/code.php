<?php
namespace OpcMcp\Tools;

use OpcMcp\CodeFiles;
use OpcMcp\Ocmod;
use OpcMcp\Schema as S;
use OpcMcp\ToolException;

/**
 * Read and search the store's source code, and draft OCMOD modifications.
 * Source files are never written. A saved modification is always disabled; an
 * admin reviews it, enables it and presses Refresh.
 */
class Code extends Base {
	private $files;

	public function definitions() {
		return array(
			array(
				'name' => 'list_code_files', 'title' => 'List code files', 'method' => 'listFiles',
				'description' => 'List one folder of the store source (catalog/, admin/, system/). Configuration files and storage are never listed.',
				'inputSchema' => S::obj(array('path' => S::str('Folder, e.g. catalog/view/theme/default/template/product')), array('path')),
			),
			array(
				'name' => 'search_code', 'title' => 'Search code', 'method' => 'search',
				'description' => 'Case-insensitive text search (not regex) in source files. Returns file, line number and the line.',
				'inputSchema' => S::obj(array(
					'query'     => S::str('Text to find'),
					'path'      => S::str('Folder to search', 'catalog'),
					'extension' => S::enum(array('php', 'twig', 'js', 'css', 'xml'), 'Only this file type'),
					'limit'     => S::limit(50, 200),
				), array('query')),
			),
			array(
				'name' => 'read_code_file', 'title' => 'Read code file', 'method' => 'readFile',
				'description' => 'Read a source file with line numbers. These are the original files; active OCMOD changes are not included.',
				'inputSchema' => S::obj(array(
					'path'       => S::str('File, e.g. catalog/controller/product/product.php'),
					'start_line' => S::int('First line', 1, null, 1),
					'lines'      => S::int('Number of lines', 1, 2000, 400),
				), array('path')),
			),
			array(
				'name' => 'save_modification', 'title' => 'Save OCMOD modification (disabled)', 'method' => 'saveModification', 'write' => true,
				'description' => 'Create or update an OpenCart 3 OCMOD modification to change code without editing files. '
					. 'XML: <modification><name/><code>opcmcp_...</code><version/><author/><file path="catalog/..."><operation><search><![CDATA[one line of text]]></search>'
					. '<add position="before|after|replace"><![CDATA[new code]]></add></operation></file></modification>. '
					. '<search> matches within a single line. Name exact files (no wildcards). Every search must match and the result must pass a PHP/Twig syntax check. '
					. 'It is ALWAYS saved disabled, replacing any earlier one with the same code; the store owner must review it, enable it and press Refresh in Extensions > Modifications. '
					. 'Use dry_run=true first to see the diff.',
				'inputSchema' => S::obj(array(
					'xml'     => S::str('Complete OCMOD XML'),
					'dry_run' => S::dryRun(),
				), array('xml')),
			),
		);
	}

	public function listFiles(array $args) {
		return array('path' => $args['path'], 'entries' => $this->files()->listDir($args['path']));
	}

	public function search(array $args) {
		$query = (string)$args['query'];

		if (strlen($query) < 2) {
			throw new ToolException('query must be at least 2 characters.');
		}

		$limit = $this->limit($args, 50, 200);
		$extension = $this->arg($args, 'extension');
		$matches = array();
		$deadline = microtime(true) + 15;
		$truncated = false;
		$count = 0;

		foreach ($this->files()->walk($this->arg($args, 'path', 'catalog'), $count) as $path => $real) {
			if ($extension && pathinfo($real, PATHINFO_EXTENSION) !== $extension) {
				continue;
			}

			if (microtime(true) > $deadline) {
				$truncated = true;
				break;
			}

			if (filesize($real) > CodeFiles::MAX_FILE) {
				continue;
			}

			$content = (string)file_get_contents($real);

			if (stripos($content, $query) === false) {
				continue;
			}

			foreach (explode("\n", $content) as $number => $line) {
				if (($at = stripos($line, $query)) === false) {
					continue;
				}

				$line = strlen($line) > 300 ? '...' . substr($line, max(0, $at - 100), 250) . '...' : $line;
				$matches[] = array('path' => $path, 'line' => $number + 1, 'text' => rtrim($line));

				if (count($matches) >= $limit) {
					$truncated = true;
					break 2;
				}
			}
		}

		return array('matches' => $matches, 'truncated' => $truncated);
	}

	public function readFile(array $args) {
		$all = explode("\n", $this->files()->read($args['path']));
		$start = max(1, (int)$this->arg($args, 'start_line', 1));
		$out = array();
		$bytes = 0;

		foreach (array_slice($all, $start - 1, (int)$this->arg($args, 'lines', 400)) as $i => $line) {
			$bytes += strlen($line);

			if ($bytes > 120000) {
				break;
			}

			$out[] = ($start + $i) . "\t" . $line;
		}

		return array('path' => $args['path'], 'total_lines' => count($all), 'content' => implode("\n", $out));
	}

	public function saveModification(array $args, array &$audit) {
		$xml = (string)$args['xml'];
		$meta = Ocmod::parse($xml);
		$files = $this->files();
		$original = array();

		foreach ($meta['files'] as $file) {
			$path = $file['path'];

			if (CodeFiles::isProtected($path)) {
				throw new ToolException('This file is protected and cannot be modified: ' . $path);
			}

			$content = $files->read($path);

			// Use the exact key OpenCart will use, so the check and the refresh see the same file.
			if (!preg_match('~^(catalog|admin|system)/.+\.(php|twig|js|css)$~D', $path)) {
				throw new ToolException('Only .php, .twig, .js and .css files under catalog/, admin/ or system/library/ can be modified: ' . $path);
			}

			$original[$path] = $content;
		}

		// Active modifications are applied first, as OpenCart does at refresh time.
		$current = $original;

		foreach (array_merge(array(DIR_SYSTEM . 'modification.xml'), glob(DIR_SYSTEM . '*.ocmod.xml') ?: array()) as $file) {
			if (is_file($file)) {
				Ocmod::applyExisting((string)file_get_contents($file), $current);
			}
		}

		foreach ($this->rows("SELECT code, xml FROM " . $this->t('modification') . " WHERE status = '1' ORDER BY name") as $row) {
			if ($row['code'] !== $meta['code']) {
				Ocmod::applyExisting($row['xml'], $current);
			}
		}

		$changed = $current;

		foreach ($meta['files'] as $file) {
			$path = $file['path'];

			foreach ($file['operations'] as $number => $operation) {
				list($changed[$path], $found) = Ocmod::operate($changed[$path], $operation);

				if (!$found) {
					throw new ToolException('Search text of operation ' . ($number + 1) . ' was not found in ' . $path . ': '
						. trim($operation->getElementsByTagName('search')->item(0)->textContent) . '. <search> must match within one line.');
				}
			}
		}

		$preview = array();

		foreach ($changed as $path => $content) {
			if ($content === $current[$path]) {
				throw new ToolException('The modification would not change ' . $path . '.');
			}

			if (($error = Ocmod::lint($path, $current[$path], $content)) !== '') {
				throw new ToolException($path . ': ' . $error);
			}

			$preview[$path] = Ocmod::diff($current[$path], $content);
		}

		$old = $this->row("SELECT * FROM " . $this->t('modification') . " WHERE code = '" . $this->esc($meta['code']) . "'");
		$result = array('code' => $meta['code'], 'action' => $old ? 'update' : 'create', 'diff' => $preview);

		if ($this->dryRun($args)) {
			return array('dry_run' => true) + $result;
		}

		$set = "name = '" . $this->esc($this->short($meta['name'], 64)) . "', author = '" . $this->esc($this->short($meta['author'], 64)) . "', "
			. "version = '" . $this->esc($this->short($meta['version'], 32)) . "', link = '" . $this->esc($this->short($meta['link'], 255)) . "', "
			. "xml = '" . $this->esc($xml) . "', status = '0'";

		if ($old) {
			$audit['before'] = $old;
			$this->exec("UPDATE " . $this->t('modification') . " SET " . $set . " WHERE modification_id = '" . (int)$old['modification_id'] . "'");
			$id = (int)$old['modification_id'];
		} else {
			$this->exec("INSERT INTO " . $this->t('modification') . " SET extension_install_id = '0', code = '" . $this->esc($meta['code']) . "', " . $set . ", date_added = NOW()");
			$id = (int)$this->db->getLastId();
		}

		return $result + array(
			'modification_id' => $id,
			'status' => 'disabled',
			'next_step' => 'The store owner reviews it in MCP Tools > Code, enables it there, then presses Refresh in Extensions > Modifications.'
				. ($old && $old['status'] ? ' The previous version was active: its changes stay live until the next Refresh.' : ''),
		);
	}

	/** OpenCart prints these columns unescaped in the admin, so store them HTML-escaped and within size. */
	private function short($value, $max) {
		$value = preg_replace('/\s+/', ' ', (string)$value);

		while (strlen(self::enc($value)) > $max) {
			$value = function_exists('mb_substr') ? mb_substr($value, 0, -1, 'UTF-8') : substr($value, 0, -1);
		}

		return self::enc($value);
	}

	private function files() {
		if (!$this->files) {
			$this->files = CodeFiles::forStore();
		}

		return $this->files;
	}
}
