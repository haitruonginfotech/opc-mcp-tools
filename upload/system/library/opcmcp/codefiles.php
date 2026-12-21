<?php
namespace OpcMcp;

/**
 * Read access to the store's source files, addressed like OCMOD paths:
 * catalog/..., admin/..., system/... Configuration, storage, hidden files and
 * anything outside those three folders are never reachable.
 */
class CodeFiles {
	const EXTENSIONS = array('php', 'twig', 'tpl', 'js', 'css', 'xml', 'html', 'scss', 'less');
	const MAX_FILE = 2097152;

	/** Files a modification may never touch: authentication, the loader chain, the refresh page and this module. */
	const PROTECTED_PATHS = array(
		'~^admin/controller/(marketplace|startup)/~i',
		'~^admin/controller/common/(login|logout|forgotten|reset)\.php$~i',
		'~^admin/model/(user|setting/modification)~i',
		'~^catalog/controller/startup/~i',
		'~^system/(?!library/)~i',
		'~^system/library/(db|session|template)(/|\.php$)~i',
		'~^system/library/(request|response|encryption)\.php$~i',
		'~^system/library/cart/user\.php$~i',
		'~opc_?mcp~i',
	);

	private $roots;
	private $denied;

	/** @param array $roots virtual prefix => real directory */
	public function __construct(array $roots, array $denied = array()) {
		$this->roots = array();

		foreach ($roots as $key => $dir) {
			if ($dir && ($real = realpath($dir)) !== false) {
				$this->roots[$key] = str_replace('\\', '/', $real);
			}
		}

		$this->denied = array();

		foreach ($denied as $dir) {
			if ($dir && ($real = realpath($dir)) !== false) {
				$this->denied[] = str_replace('\\', '/', $real);
			}
		}
	}

	/** Roots of the running store. The admin folder may be renamed, so it is detected. */
	public static function forStore() {
		$base = dirname(rtrim(DIR_SYSTEM, '/\\'));
		$admin = '';

		foreach (glob($base . '/*/controller/marketplace/modification.php') ?: array() as $file) {
			$admin = dirname(dirname(dirname($file)));
			break;
		}

		return new self(
			array('catalog' => $base . '/catalog', 'admin' => $admin, 'system' => rtrim(DIR_SYSTEM, '/\\')),
			array(defined('DIR_STORAGE') ? DIR_STORAGE : '', $base . '/system/storage')
		);
	}

	public static function isProtected($path) {
		foreach (self::PROTECTED_PATHS as $pattern) {
			if (preg_match($pattern, $path)) {
				return true;
			}
		}

		return false;
	}

	/** @return string real path of an existing, readable code file or folder */
	public function resolve($path, $wantDir = false) {
		$path = trim(str_replace('\\', '/', (string)$path), '/');
		$parts = explode('/', $path);
		$area = array_shift($parts);

		if (!isset($this->roots[$area])) {
			throw new ToolException('Path must start with catalog/, admin/ or system/.');
		}

		foreach ($parts as $part) {
			if ($part === '' || $part[0] === '.' || strpbrk($part, "*?{}[]\0:") !== false) {
				throw new ToolException('Invalid path: ' . $path);
			}
		}

		$real = realpath($this->roots[$area] . ($parts ? '/' . implode('/', $parts) : ''));
		$real = $real === false ? false : str_replace('\\', '/', $real);

		if ($real === false || ($wantDir ? !is_dir($real) : !is_file($real))) {
			throw new ToolException(($wantDir ? 'Folder' : 'File') . ' not found: ' . $path);
		}

		if (!$this->inside($real, $this->roots[$area]) || $this->isDenied($real) || (!$wantDir && !$this->isCode($real))) {
			throw new ToolException('Access to this path is not allowed: ' . $path);
		}

		// The name must be the file's own: no links, and no Windows aliases such as "db./x.php" that would slip past PROTECTED_PATHS.
		$rest = implode('/', $parts);

		if ($rest !== '' && strcasecmp(substr($real, -strlen($rest) - 1), '/' . $rest) !== 0) {
			throw new ToolException('Access to this path is not allowed: ' . $path);
		}

		return $real;
	}

	public function read($path) {
		$real = $this->resolve($path);

		if (filesize($real) > self::MAX_FILE) {
			throw new ToolException('File is too large: ' . $path);
		}

		return preg_replace('~\r?\n~', "\n", (string)file_get_contents($real));
	}

	public function listDir($path) {
		$real = $this->resolve($path, true);
		$path = trim(str_replace('\\', '/', $path), '/');
		$list = array();

		foreach (scandir($real) as $name) {
			if ($name[0] === '.') {
				continue;
			}

			$full = $real . '/' . $name;

			if (is_dir($full)) {
				if (!$this->isDenied(str_replace('\\', '/', realpath($full)))) {
					$list[] = array('path' => $path . '/' . $name . '/', 'type' => 'folder');
				}
			} elseif ($this->isCode($full)) {
				$list[] = array('path' => $path . '/' . $name, 'type' => 'file', 'bytes' => filesize($full));
			}
		}

		return $list;
	}

	/** Every code file below a folder, as virtual path => real path. */
	public function walk($path, &$count = 0, $maxFiles = 20000) {
		$real = $this->resolve($path, true);
		$path = trim(str_replace('\\', '/', $path), '/');

		foreach (scandir($real) as $name) {
			if ($name[0] === '.' || ++$count > $maxFiles) {
				continue;
			}

			$full = $real . '/' . $name;

			if (is_dir($full)) {
				if (!is_link($full) && !$this->isDenied($full)) {
					foreach ($this->walk($path . '/' . $name, $count, $maxFiles) as $key => $value) {
						yield $key => $value;
					}
				}
			} elseif (!is_link($full) && $this->isCode($full)) {
				yield $path . '/' . $name => $full;
			}
		}
	}

	private function isCode($file) {
		$name = strtolower(basename($file));

		// config.php holds database credentials; catalog/language etc. may still contain files merely starting with "config".
		if ($name[0] === '.' || $name === 'config.php' || $name === 'config-dist.php') {
			return false;
		}

		return in_array(pathinfo($name, PATHINFO_EXTENSION), self::EXTENSIONS, true);
	}

	private function inside($path, $root) {
		return $path === $root || strpos($path, $root . '/') === 0;
	}

	private function isDenied($path) {
		foreach ($this->denied as $dir) {
			if ($this->inside($path, $dir)) {
				return true;
			}
		}

		return false;
	}
}
