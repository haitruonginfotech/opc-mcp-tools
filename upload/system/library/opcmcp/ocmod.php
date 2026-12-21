<?php
namespace OpcMcp;

/**
 * Checks and previews OCMOD XML the way OpenCart 3 applies it
 * (admin/controller/marketplace/modification.php, refresh()). Nothing here writes to disk.
 *
 * Stricter than OpenCart on purpose: every <file> path must name an existing, allowed file
 * and every operation must find its search text, so a modification cannot fail silently.
 */
class Ocmod {
	const MAX_XML = 200000;
	const CODE_PATTERN = '/^opcmcp_[a-z0-9_]{1,50}$/D';

	/**
	 * @return array name, code, version, author, link, files: list of array(path, operations)
	 */
	public static function parse($xml) {
		if (strlen($xml) > self::MAX_XML) {
			throw new ToolException('XML is larger than ' . self::MAX_XML . ' bytes.');
		}

		if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
			throw new ToolException('DOCTYPE and ENTITY declarations are not allowed.');
		}

		$dom = self::load($xml);
		$root = $dom->documentElement;

		if ($root->nodeName !== 'modification') {
			throw new ToolException('The root element must be <modification>.');
		}

		$meta = array();

		foreach (array('name', 'code', 'version', 'author', 'link') as $tag) {
			$node = $dom->getElementsByTagName($tag)->item(0);
			$meta[$tag] = $node ? trim($node->textContent) : '';
		}

		if ($meta['name'] === '') {
			throw new ToolException('<name> is required.');
		}

		if (!preg_match(self::CODE_PATTERN, $meta['code'])) {
			throw new ToolException('<code> must start with "opcmcp_" followed by lowercase letters, digits or "_" (e.g. opcmcp_free_shipping_note).');
		}

		if ($meta['link'] !== '' && !preg_match('~^https?://[^\s"\'<>]+$~iD', $meta['link'])) {
			throw new ToolException('<link> must be an http(s) URL or empty.');
		}

		$meta['files'] = array();

		foreach ($root->getElementsByTagName('file') as $file) {
			$paths = explode('|', str_replace('\\', '/', $file->getAttribute('path')));
			$operations = $file->getElementsByTagName('operation');

			if (!$operations->length) {
				throw new ToolException('Every <file> needs at least one <operation>.');
			}

			foreach ($operations as $operation) {
				$search = $operation->getElementsByTagName('search')->item(0);

				if (!$search || !$operation->getElementsByTagName('add')->item(0) || trim($search->textContent) === '') {
					throw new ToolException('Every <operation> needs a non-empty <search> and an <add>.');
				}
			}

			foreach ($paths as $path) {
				$meta['files'][] = array('path' => trim($path), 'operations' => $operations);
			}
		}

		if (!$meta['files']) {
			throw new ToolException('The modification has no <file> element.');
		}

		if (count($meta['files']) > 30) {
			throw new ToolException('At most 30 files per modification.');
		}

		return $meta;
	}

	public static function load($xml) {
		$previous = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$dom = new \DOMDocument('1.0', 'UTF-8');
		$dom->preserveWhiteSpace = false;
		$ok = $xml !== '' && $dom->loadXML($xml, LIBXML_NONET);
		$errors = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		if (!$ok || !$dom->documentElement) {
			throw new ToolException('Invalid XML' . ($errors ? ' on line ' . $errors[0]->line . ': ' . trim($errors[0]->message) : '.'));
		}

		return $dom;
	}

	/**
	 * Applies one operation to file content, mirroring OpenCart's matching rules.
	 *
	 * @return array array(string $content, bool $found, bool $ignored)
	 */
	public static function operate($content, \DOMElement $operation) {
		$searchNode = $operation->getElementsByTagName('search')->item(0);
		$addNode = $operation->getElementsByTagName('add')->item(0);
		$ignoreif = $operation->getElementsByTagName('ignoreif')->item(0);

		if ($ignoreif) {
			$ignore = $ignoreif->getAttribute('regex') != 'true'
				? strpos($content, $ignoreif->textContent) !== false
				: (bool)@preg_match($ignoreif->textContent, $content);

			if ($ignore) {
				return array($content, true, true);
			}
		}

		if ($searchNode->getAttribute('regex') == 'true') {
			$search = trim($searchNode->textContent);
			$limit = $searchNode->getAttribute('limit');
			$limit = $limit ? (int)$limit : -1;
			$count = @preg_match_all($search, $content, $match);

			if ($count === false) {
				throw new ToolException('Invalid regular expression in <search>: ' . $search);
			}

			$result = @preg_replace($search, trim($addNode->textContent), $content, $limit);

			if ($result === null) {
				throw new ToolException('Regular expression failed: ' . $search);
			}

			return array($result, $count > 0, false);
		}

		$search = $searchNode->textContent;
		$trim = $searchNode->getAttribute('trim');

		if (!$trim || $trim == 'true') {
			$search = trim($search);
		}

		$index = $searchNode->getAttribute('index');
		$indexes = $index !== '' ? explode(',', $index) : array();
		$add = $addNode->textContent;

		if ($addNode->getAttribute('trim') == 'true') {
			$add = trim($add);
		}

		$position = $addNode->getAttribute('position');
		$offset = (int)$addNode->getAttribute('offset');
		$lines = explode("\n", $content);
		$found = false;
		$i = 0;

		for ($line_id = 0; $line_id < count($lines); $line_id++) {
			$line = $lines[$line_id];
			$match = false;

			if (stripos($line, $search) !== false) {
				if (!$indexes || in_array($i, $indexes)) {
					$match = true;
				}

				$i++;
			}

			if (!$match) {
				continue;
			}

			$found = true;

			if ($position === 'before' || $position === 'after') {
				$new = explode("\n", $add);
				array_splice($lines, $position === 'before' ? $line_id - $offset : ($line_id + 1) + $offset, 0, $new);
				$line_id += count($new);
			} elseif ($offset < 0) {
				array_splice($lines, $line_id + $offset, abs($offset) + 1, array(str_replace($search, $add, $line)));
				$line_id -= $offset;
			} else {
				array_splice($lines, $line_id, $offset + 1, array(str_replace($search, $add, $line)));
			}

			if (count($lines) > 100000) {
				throw new ToolException('The operation keeps matching its own output. Narrow <search> or use index.');
			}
		}

		return array(implode("\n", $lines), $found, false);
	}

	/**
	 * Applies an already-installed modification to the given in-memory files, the way
	 * OpenCart would before ours. Files it touches that we do not care about are skipped.
	 *
	 * @param array $contents key (catalog/..) => content, changed in place
	 */
	public static function applyExisting($xml, array &$contents) {
		try {
			$dom = self::load($xml);
		} catch (ToolException $e) {
			return;
		}

		$recovery = $contents;

		foreach ($dom->getElementsByTagName('file') as $file) {
			foreach (explode('|', str_replace('\\', '/', $file->getAttribute('path'))) as $path) {
				foreach ($contents as $key => $unused) {
					if (!self::pathMatches($path, $key)) {
						continue;
					}

					foreach ($file->getElementsByTagName('operation') as $operation) {
						if (!$operation->getElementsByTagName('search')->item(0) || !$operation->getElementsByTagName('add')->item(0)) {
							continue;
						}

						try {
							list($contents[$key], $found) = self::operate($contents[$key], $operation);
						} catch (ToolException $e) {
							$found = false;
						}

						if (!$found) {
							$error = $operation->getAttribute('error');

							if ($error === 'abort') {
								$contents = $recovery;

								return;
							}

							if ($error !== 'skip') {
								break;
							}
						}
					}
				}
			}
		}
	}

	/** OpenCart expands <file path> with glob(), including braces and wildcards. */
	public static function pathMatches($pattern, $key) {
		if (preg_match_all('/\{([^{}]*)\}/', $pattern, $m)) {
			foreach (explode(',', $m[1][0]) as $choice) {
				if (self::pathMatches(preg_replace('/\{[^{}]*\}/', $choice, $pattern, 1), $key)) {
					return true;
				}
			}

			return false;
		}

		$regex = strtr(preg_quote($pattern, '~'), array('\*' => '[^/]*', '\?' => '[^/]'));

		return (bool)preg_match('~^' . $regex . '$~D', $key);
	}

	/**
	 * Syntax check of a modified file. Only reports errors the change introduced.
	 *
	 * @return string error message, or '' if fine
	 */
	public static function lint($path, $before, $after) {
		$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

		if ($extension === 'php') {
			$check = function ($code) {
				try {
					token_get_all($code, TOKEN_PARSE);
				} catch (\ParseError $e) {
					return 'PHP syntax error on line ' . $e->getLine() . ': ' . $e->getMessage();
				}

				return '';
			};
		} elseif ($extension === 'twig' && class_exists('\\Twig\\Environment')) {
			$check = function ($code) {
				try {
					$twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader(array()), array('autoescape' => false));
					$twig->parse($twig->tokenize(new \Twig\Source($code, 'template')));
				} catch (\Twig\Error\SyntaxError $e) {
					return 'Twig syntax error on line ' . $e->getTemplateLine() . ': ' . $e->getRawMessage();
				}

				return '';
			};
		} else {
			return '';
		}

		$error = $check($after);

		return $error !== '' && $check($before) === '' ? $error : '';
	}

	/** Compact line diff for previews: "-12: old" / "+12: new". */
	public static function diff($before, $after, $max = 200) {
		$a = explode("\n", $before);
		$b = explode("\n", $after);
		$out = array();
		$i = 0;
		$j = 0;
		$na = count($a);
		$nb = count($b);

		while (($i < $na || $j < $nb) && count($out) < $max) {
			if ($i < $na && $j < $nb && $a[$i] === $b[$j]) {
				$i++;
				$j++;
				continue;
			}

			list($di, $dj) = self::resync($a, $b, $i, $j);

			for ($k = 0; $k < $di && $i < $na; $k++, $i++) {
				$out[] = '-' . ($i + 1) . ': ' . $a[$i];
			}

			for ($k = 0; $k < $dj && $j < $nb; $k++, $j++) {
				$out[] = '+' . ($j + 1) . ': ' . $b[$j];
			}
		}

		if ($i < $na || $j < $nb) {
			$out[] = '... [diff truncated]';
		}

		return implode("\n", $out);
	}

	/** Smallest number of lines to drop from each side so that both continue alike. */
	private static function resync(array $a, array $b, $i, $j) {
		for ($total = 1; $total <= 400; $total++) {
			for ($di = 0; $di <= $total; $di++) {
				$dj = $total - $di;
				$x = $i + $di;
				$y = $j + $dj;

				if (isset($a[$x], $b[$y]) && $a[$x] === $b[$y] && (!isset($a[$x + 1], $b[$y + 1]) || $a[$x + 1] === $b[$y + 1])) {
					return array($di, $dj);
				}
			}
		}

		return array(count($a) - $i, count($b) - $j);
	}
}
