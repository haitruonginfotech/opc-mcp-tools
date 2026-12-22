<?php
namespace OpcMcp;

/**
 * Self-update from GitHub releases. Admin side only; deliberately not an MCP tool.
 *
 * A release is installed only when its zip carries a valid RSA-SHA256 signature for the bundled
 * public key, every entry belongs to this module and its version is newer than the installed one.
 * Replaced files are backed up first and restored if writing fails.
 */
class Updater {
	const REPO = 'haitruonginfotech/opc-mcp-tools';
	const MAX_BYTES = 5242880;

	private static $allowed = array(
		'#^admin/(controller|model)/extension/module/opc_mcp_tools\.php$#D',
		'#^admin/language/[a-z]{2}-[a-z]{2}/extension/module/opc_mcp_tools\.php$#D',
		'#^admin/view/template/extension/module/opc_mcp_tools(_[a-z]+)?\.twig$#D',
		'#^catalog/controller/extension/opc_mcp_tools/[a-z_]+\.php$#D',
		'#^system/library/opcmcp/([a-z]+/)?[a-z_\-]+\.(php|pem)$#D',
	);

	private $roots;
	private $backupDir;
	private $publicKey;
	private $fetch;

	/**
	 * @param array $roots array('admin' => DIR_APPLICATION, 'catalog' => DIR_CATALOG, 'system' => DIR_SYSTEM)
	 * @param callable|null $fetch function($url) returning the body; defaults to cURL
	 */
	public function __construct(array $roots, $backupDir, $publicKey = null, $fetch = null) {
		$this->roots = $roots;
		$this->backupDir = rtrim($backupDir, '/\\') . '/';

		if ($publicKey === null) {
			$file = __DIR__ . '/release-public.pem';
			$publicKey = is_file($file) ? file_get_contents($file) : '';
		}

		$this->publicKey = $publicKey;
		$this->fetch = $fetch ? $fetch : array($this, 'download');
	}

	public function canVerify() {
		return $this->publicKey !== '' && function_exists('openssl_verify') && class_exists('ZipArchive');
	}

	/** @return array version, zip, sig, notes, url */
	public function latest() {
		return $this->parseRelease(json_decode(call_user_func($this->fetch, 'https://api.github.com/repos/' . self::REPO . '/releases/latest'), true));
	}

	/** One published release by version, e.g. "1.3.3". */
	public function release($version) {
		if (!preg_match('/^\d+\.\d+\.\d+$/D', (string)$version)) {
			throw new \RuntimeException('That is not a version number.');
		}

		return $this->parseRelease(json_decode(call_user_func($this->fetch, 'https://api.github.com/repos/' . self::REPO . '/releases/tags/v' . $version), true));
	}

	private function parseRelease($data) {
		if (!isset($data['tag_name']) || !preg_match('/^v(\d+\.\d+\.\d+)$/D', $data['tag_name'], $m)) {
			throw new \RuntimeException('GitHub returned no usable release.');
		}

		$name = 'opc-mcp-tools-' . $m[1] . '.ocmod.zip';
		$prefix = 'https://github.com/' . self::REPO . '/releases/download/';
		$assets = array();

		foreach (isset($data['assets']) ? $data['assets'] : array() as $asset) {
			if (strpos($asset['browser_download_url'], $prefix) === 0) {
				$assets[$asset['name']] = $asset['browser_download_url'];
			}
		}

		return array(
			'version' => $m[1],
			'zip'     => isset($assets[$name]) ? $assets[$name] : '',
			'sig'     => isset($assets[$name . '.sig']) ? $assets[$name . '.sig'] : '',
			'notes'   => '',
			'url'     => 'https://github.com/' . self::REPO . '/releases/tag/' . $data['tag_name'],
		);
	}

	/** Notes per version from CHANGELOG.md in the repository: version => plain text with "- " bullets. */
	public function changelog() {
		$text = call_user_func($this->fetch, 'https://raw.githubusercontent.com/' . self::REPO . '/main/CHANGELOG.md');

		return self::parseChangelog($text);
	}

	public static function parseChangelog($text) {
		$notes = array();
		$version = '';

		foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
			if (preg_match('/^##\s+\[?v?(\d+\.\d+\.\d+)\]?/', $line, $m)) {
				$version = $m[1];
				$notes[$version] = array();
			} elseif ($version !== '' && preg_match('/^\s*[-*]\s+(.+)$/', $line, $m)) {
				$item = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $m[1]);
				$item = str_replace(array('**', '__', '`'), '', $item);
				$notes[$version][] = '- ' . trim($item);
			}
		}

		foreach ($notes as $v => $lines) {
			$notes[$v] = substr(implode("\n", $lines), 0, 2000);
		}

		return $notes;
	}

	/** Recent releases for the changelog: version, date, notes (from CHANGELOG.md), url (newest first). */
	public function history($limit = 15) {
		$data = json_decode(call_user_func($this->fetch, 'https://api.github.com/repos/' . self::REPO . '/releases?per_page=' . (int)$limit), true);

		try {
			$notes = $this->changelog();
		} catch (\RuntimeException $e) {
			$notes = array();
		}

		$list = array();

		foreach (is_array($data) ? $data : array() as $item) {
			if (!isset($item['tag_name']) || !preg_match('/^v(\d+\.\d+\.\d+)$/D', $item['tag_name'], $m) || !empty($item['draft']) || !empty($item['prerelease'])) {
				continue;
			}

			$list[] = array(
				'version' => $m[1],
				'date'    => isset($item['published_at']) ? substr((string)$item['published_at'], 0, 10) : '',
				'notes'   => isset($notes[$m[1]]) ? $notes[$m[1]] : '',
				'url'     => 'https://github.com/' . self::REPO . '/releases/tag/' . $item['tag_name'],
			);
		}

		return array_slice($list, 0, $limit);
	}

	/** Downloads, verifies and installs $release. Returns the installed version. */
	public function apply(array $release, $currentVersion, $allowOlder = false) {
		if (!$this->canVerify()) {
			throw new \RuntimeException('This server cannot verify updates (needs the openssl and zip PHP extensions and the release public key).');
		}

		if ($allowOlder && $release['version'] === $currentVersion) {
			throw new \RuntimeException('Version ' . $currentVersion . ' is already installed.');
		}

		if (!$allowOlder && !version_compare($release['version'], $currentVersion, '>')) {
			throw new \RuntimeException('Already up to date.');
		}

		if ($release['zip'] === '' || $release['sig'] === '') {
			throw new \RuntimeException('Release ' . $release['version'] . ' has no signed package.');
		}

		$zip = call_user_func($this->fetch, $release['zip']);
		$signature = base64_decode(trim(call_user_func($this->fetch, $release['sig'])), true);

		if ($signature === false || openssl_verify($zip, $signature, $this->publicKey, OPENSSL_ALGO_SHA256) !== 1) {
			throw new \RuntimeException('Signature check failed. Nothing was changed.');
		}

		$files = $this->unpack($zip);

		if (!isset($files['system/library/opcmcp/server.php'])
			|| !preg_match("/const VERSION = '([^']+)'/", $files['system/library/opcmcp/server.php'], $m) || $m[1] !== $release['version']) {
			throw new \RuntimeException('Package version does not match the release. Nothing was changed.');
		}

		$this->install($files, $currentVersion, $release['version'], version_compare($release['version'], $currentVersion, '<'));

		return $release['version'];
	}

	/** @return array|null the newest backup: from, to, dir, files */
	public function lastBackup() {
		$dirs = glob($this->backupDir . '*', GLOB_ONLYDIR);

		if (!$dirs) {
			return null;
		}

		rsort($dirs);
		$manifest = json_decode((string)@file_get_contents($dirs[0] . '/manifest.json'), true);

		return $manifest ? $manifest + array('dir' => $dirs[0]) : null;
	}

	/** Puts back the files replaced by the last update. Returns the restored version. */
	public function rollback() {
		$backup = $this->lastBackup();

		if (!$backup) {
			throw new \RuntimeException('There is no backup to restore.');
		}

		$this->restore($backup['dir'], $backup['files']);
		rename($backup['dir'] . '/manifest.json', $backup['dir'] . '/restored.json');
		rename($backup['dir'], dirname($backup['dir']) . '/.used-' . basename($backup['dir']));

		return $backup['from'];
	}

	private function unpack($bytes) {
		$tmp = tempnam(sys_get_temp_dir(), 'opcmcp');
		file_put_contents($tmp, $bytes);
		$archive = new \ZipArchive();

		if ($archive->open($tmp) !== true) {
			unlink($tmp);
			throw new \RuntimeException('The package is not a readable zip.');
		}

		$files = array();
		$bad = '';

		for ($i = 0; $i < $archive->numFiles; $i++) {
			$name = $archive->getNameIndex($i);

			if (substr($name, -1) === '/') {
				continue;
			}

			$rel = strpos($name, 'upload/') === 0 ? substr($name, 7) : '';

			if (!$this->isAllowed($rel)) {
				$bad = $name;
				break;
			}

			$files[$rel] = $archive->getFromIndex($i);
		}

		$archive->close();
		unlink($tmp);

		if ($bad !== '' || !$files) {
			throw new \RuntimeException('Unexpected file in package: ' . $bad . '. Nothing was changed.');
		}

		return $files;
	}

	private function isAllowed($rel) {
		foreach (self::$allowed as $pattern) {
			if (preg_match($pattern, $rel)) {
				return true;
			}
		}

		return false;
	}

	private function target($rel) {
		list($area, $path) = explode('/', $rel, 2);

		return $this->roots[$area] . $path;
	}

	private function install(array $files, $from, $to, $prune = false) {
		foreach ($files as $rel => $content) {
			$path = $this->target($rel);
			$probe = $path;

			while (!file_exists($probe)) {
				$probe = dirname($probe);
			}

			if (!is_writable($probe)) {
				throw new \RuntimeException('No write permission for ' . $rel . '. Upload the new version with the Extension Installer instead.');
			}
		}

		$dir = $this->backupDir . date('Ymd-His') . '-' . $from;
		$list = array();

		foreach ($files as $rel => $content) {
			$path = $this->target($rel);
			$existed = is_file($path);

			if ($existed) {
				$this->put($dir . '/' . $rel, file_get_contents($path));
			}

			$list[] = array('rel' => $rel, 'existed' => $existed);
		}

		$orphans = $prune ? $this->orphans($files) : array();

		foreach ($orphans as $rel) {
			$this->put($dir . '/' . $rel, file_get_contents($this->target($rel)));
			$list[] = array('rel' => $rel, 'existed' => true);
		}

		$this->put($dir . '/manifest.json', json_encode(array('from' => $from, 'to' => $to, 'files' => $list)));

		try {
			foreach ($files as $rel => $content) {
				$this->put($this->target($rel), $content);
			}

			foreach ($orphans as $rel) {
				if (!@unlink($this->target($rel))) {
					throw new \RuntimeException('Cannot remove ' . basename($rel) . '.');
				}
			}
		} catch (\RuntimeException $e) {
			$this->restore($dir, $list);
			throw new \RuntimeException($e->getMessage() . ' The previous files were restored.');
		}
	}

	/** Module files on disk that the older package does not have (added by newer versions). */
	private function orphans(array $files) {
		$found = array();
		$scan = array(
			'admin'   => array('controller/extension/module', 'model/extension/module', 'view/template/extension/module', 'language'),
			'catalog' => array('controller/extension/opc_mcp_tools'),
			'system'  => array('library/opcmcp'),
		);

		foreach ($scan as $area => $dirs) {
			foreach ($dirs as $dir) {
				$base = $this->roots[$area] . $dir;

				if (!is_dir($base)) {
					continue;
				}

				$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));

				foreach ($it as $file) {
					$rel = $area . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($this->roots[$area])));

					if ($file->isFile() && $this->isAllowed($rel) && !isset($files[$rel]) && substr($rel, -17) !== 'release-public.pem') {
						$found[] = $rel;
					}
				}
			}
		}

		return $found;
	}

	private function restore($dir, array $list) {
		foreach ($list as $file) {
			if (!$this->isAllowed($file['rel'])) {
				continue;
			}

			$path = $this->target($file['rel']);

			if ($file['existed']) {
				$this->put($path, file_get_contents($dir . '/' . $file['rel']));
			} elseif (is_file($path)) {
				unlink($path);
			}
		}
	}

	private function put($path, $content) {
		if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true)) {
			throw new \RuntimeException('Cannot create folder for ' . basename($path) . '.');
		}

		if (@file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
			throw new \RuntimeException('Cannot write ' . basename($path) . '.');
		}

		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($path, true);
		}
	}

	private function download($url) {
		$body = '';
		$curl = curl_init($url);
		curl_setopt_array($curl, array(
			CURLOPT_FOLLOWLOCATION  => true,
			CURLOPT_MAXREDIRS       => 5,
			CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT  => 10,
			CURLOPT_TIMEOUT         => 30,
			CURLOPT_USERAGENT       => 'opc-mcp-tools/' . Server::VERSION,
			CURLOPT_WRITEFUNCTION   => function ($curl, $chunk) use (&$body) {
				$body .= $chunk;

				return strlen($body) > Updater::MAX_BYTES ? 0 : strlen($chunk);
			},
		));
		$ok = curl_exec($curl);
		$code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);
		curl_close($curl);

		if (!$ok || $code !== 200) {
			throw new \RuntimeException('Download failed (' . ($code ? 'HTTP ' . $code : $error) . ').');
		}

		return $body;
	}
}
