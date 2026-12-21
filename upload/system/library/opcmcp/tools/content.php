<?php
namespace OpcMcp\Tools;

use OpcMcp\Schema as S;
use OpcMcp\ToolException;

/** SEO URLs and information (CMS) pages. */
class Content extends Base {
	public function definitions() {
		return array(
			array(
				'name' => 'list_seo_urls', 'title' => 'List SEO URLs', 'method' => 'listSeoUrls',
				'description' => 'SEO URL mappings (query like product_id=42 -> keyword). Filter by text or entity type.',
				'inputSchema' => S::obj(array(
					'search'      => S::str('Text contained in keyword or query'),
					'type'        => S::enum(array('product', 'category', 'information', 'manufacturer', 'other'), 'Entity type'),
					'store_id'    => S::int('Store ID', 0),
					'language_id' => S::int('Language ID', 1),
					'limit'       => S::limit(50, 500),
					'offset'      => S::offset(),
				)),
			),
			array(
				'name' => 'list_information_pages', 'title' => 'List information pages', 'method' => 'listInformation',
				'description' => 'CMS / information pages (About us, Terms, FAQ...) with title, status, sort order and SEO keyword.',
				'inputSchema' => S::obj(array('language_id' => S::languageId())),
			),
			array(
				'name' => 'get_information_page', 'title' => 'Get information page', 'method' => 'getInformation',
				'description' => 'Full information page: HTML content and meta for every language, stores and SEO URLs.',
				'inputSchema' => S::obj(array(
					'information_id'  => S::int('Information ID', 1),
					'description_max' => S::int('Truncate HTML to this many bytes (0 = no limit)', 0, null, 0),
				), array('information_id')),
			),

			// ------------------------------------------------------------ writes
			array(
				'name' => 'upsert_seo_url', 'title' => 'Create or update SEO URL', 'method' => 'upsertSeoUrl', 'write' => true,
				'description' => 'Set the SEO keyword for a query (e.g. product_id=42, category_id=7, information_id=4, manufacturer_id=3) in one store/language. '
					. 'Keywords must be unique per store and language (checked). Use dry_run to preview.',
				'inputSchema' => S::obj(array(
					'query'       => S::str('Route query, e.g. product_id=42'),
					'keyword'     => S::str('SEO keyword: lowercase letters, digits, "-", "_", "." or "/"'),
					'store_id'    => S::int('Store ID', 0, null, 0),
					'language_id' => S::languageId(),
					'dry_run'     => S::dryRun(),
				), array('query', 'keyword')),
			),
			array(
				'name' => 'update_information_page', 'title' => 'Update information page', 'method' => 'updateInformation', 'write' => true,
				'description' => 'Update an information page: status/sort_order/bottom and per-language title, meta fields or full HTML description. '
					. 'For small text edits use find/replace (exact, case-sensitive match in the HTML) instead of sending the whole page. Use dry_run to preview.',
				'inputSchema' => S::obj(array(
					'information_id' => S::int('Information ID', 1),
					'status'         => S::int('1 = enabled, 0 = disabled', 0, 1),
					'sort_order'     => S::int('Sort order'),
					'bottom'         => S::int('1 = show link in footer', 0, 1),
					'language_id'    => S::int('Language for find/replace and field updates (default store language)', 1),
					'title'          => S::str('New title'),
					'meta_title'     => S::str('New meta title'),
					'meta_description' => S::str('New meta description'),
					'meta_keyword'   => S::str('New meta keywords'),
					'description'    => S::str('Replace the whole HTML description'),
					'find'           => S::str('Exact text/HTML to find in the description'),
					'replace'        => S::str('Replacement text/HTML (required with find)'),
					'replace_all'    => S::bool('Replace every occurrence (default: only if it occurs exactly once)', false),
					'dry_run'        => S::dryRun(),
				), array('information_id')),
			),
		);
	}

	public function listSeoUrls(array $args) {
		$where = array();

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$s = $this->esc($search);
			$where[] = "(keyword LIKE '%" . $s . "%' OR `query` LIKE '%" . $s . "%')";
		}

		$type = $this->arg($args, 'type');

		if ($type === 'other') {
			$where[] = "`query` NOT LIKE 'product\\_id=%' AND `query` NOT LIKE 'category\\_id=%' AND `query` NOT LIKE 'information\\_id=%' AND `query` NOT LIKE 'manufacturer\\_id=%'";
		} elseif ($type) {
			$where[] = "`query` LIKE '" . $this->esc($type) . "\\_id=%'";
		}

		if (isset($args['store_id'])) {
			$where[] = "store_id = '" . (int)$args['store_id'] . "'";
		}

		if (isset($args['language_id'])) {
			$where[] = "language_id = '" . (int)$args['language_id'] . "'";
		}

		$limit = $this->limit($args, 50, 500);
		$offset = $this->offset($args);
		$from = " FROM " . $this->t('seo_url') . $this->where($where);

		return array(
			'total'    => (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total'),
			'offset'   => $offset,
			'seo_urls' => $this->rows("SELECT seo_url_id, store_id, language_id, `query`, keyword" . $from . " ORDER BY `query`, store_id, language_id LIMIT " . $offset . ", " . $limit),
		);
	}

	public function listInformation(array $args) {
		$lang = $this->lang($args);
		$rows = $this->rows("SELECT i.information_id, id.title, i.status, i.sort_order, i.bottom, CHAR_LENGTH(id.description) AS description_length,
				(SELECT su.keyword FROM " . $this->t('seo_url') . " su WHERE su.query = CONCAT('information_id=', i.information_id) AND su.store_id = '0' AND su.language_id = '" . $lang . "' LIMIT 1) AS seo_keyword
			FROM " . $this->t('information') . " i LEFT JOIN " . $this->t('information_description') . " id ON (id.information_id = i.information_id AND id.language_id = '" . $lang . "')
			ORDER BY i.sort_order, id.title");

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('title'));
		}

		return array('language_id' => $lang, 'pages' => $rows);
	}

	public function getInformation(array $args) {
		$id = (int)$args['information_id'];
		$page = $this->row("SELECT * FROM " . $this->t('information') . " WHERE information_id = '" . $id . "'");

		if (!$page) {
			throw new ToolException('Information page not found.');
		}

		$max = (int)$this->arg($args, 'description_max', 0);
		$descriptions = array();

		foreach ($this->rows("SELECT * FROM " . $this->t('information_description') . " WHERE information_id = '" . $id . "' ORDER BY language_id") as $row) {
			$row = $this->decodeFields($row, array('title', 'description', 'meta_title', 'meta_description', 'meta_keyword'));
			$row['description'] = $this->truncate($row['description'], $max);
			unset($row['information_id']);
			$descriptions[] = $row;
		}

		$stores = array();

		if ($this->hasTable('information_to_store')) {
			foreach ($this->rows("SELECT store_id FROM " . $this->t('information_to_store') . " WHERE information_id = '" . $id . "'") as $row) {
				$stores[] = (int)$row['store_id'];
			}
		}

		return array(
			'information'    => $page,
			'descriptions'   => $descriptions,
			'store_ids'      => $stores,
			'seo_urls'       => $this->seoKeywords('information_id=' . $id),
			'storefront_url' => $this->storeUrl() . 'index.php?route=information/information&information_id=' . $id,
		);
	}

	// ================================================================ writes

	public function upsertSeoUrl(array $args, array &$audit) {
		$query = trim($args['query']);
		$keyword = trim($args['keyword']);
		$store = (int)$this->arg($args, 'store_id', 0);
		$lang = $this->lang($args);

		if (!preg_match('/^(product_id|category_id|information_id|manufacturer_id)=\d+$|^[a-z0-9_\/]+(=[A-Za-z0-9_\-]+)?$/', $query)) {
			throw new ToolException('query must look like product_id=42, category_id=7, information_id=4, manufacturer_id=3 or a route such as common/home.');
		}

		if (!preg_match('/^[a-z0-9][a-z0-9\-_.\/]{0,254}$/', $keyword)) {
			throw new ToolException('keyword may contain only lowercase letters, digits, "-", "_", "." and "/", and must start with a letter or digit.');
		}

		if (!$this->row("SELECT language_id FROM " . $this->t('language') . " WHERE language_id = '" . $lang . "'")) {
			throw new ToolException('Unknown language_id ' . $lang . '.');
		}

		$this->assertEntityExists($query);

		$conflict = $this->row("SELECT seo_url_id, `query` FROM " . $this->t('seo_url') . " WHERE keyword = '" . $this->esc($keyword) . "' AND store_id = '" . $store . "' AND language_id = '" . $lang . "' AND `query` <> '" . $this->esc($query) . "' LIMIT 1");

		if ($conflict) {
			throw new ToolException('Keyword "' . $keyword . '" is already used by ' . $conflict['query'] . ' in this store/language.');
		}

		$existing = $this->rows("SELECT * FROM " . $this->t('seo_url') . " WHERE `query` = '" . $this->esc($query) . "' AND store_id = '" . $store . "' AND language_id = '" . $lang . "' ORDER BY seo_url_id");
		$audit['before'] = $existing;
		$action = $existing ? 'update' : 'insert';

		$result = array(
			'dry_run' => $this->dryRun($args), 'action' => $action, 'query' => $query, 'store_id' => $store, 'language_id' => $lang,
			'from' => $existing ? $existing[0]['keyword'] : null, 'to' => $keyword,
		);

		if ($existing && $existing[0]['keyword'] === $keyword && count($existing) === 1) {
			$result['action'] = 'unchanged';

			return $result;
		}

		if ($this->dryRun($args)) {
			return $result;
		}

		if ($existing) {
			$this->exec("UPDATE " . $this->t('seo_url') . " SET keyword = '" . $this->esc($keyword) . "' WHERE seo_url_id = '" . (int)$existing[0]['seo_url_id'] . "'");

			// Remove duplicates for the same query/store/language (OpenCart expects one row).
			if (count($existing) > 1) {
				$this->exec("DELETE FROM " . $this->t('seo_url') . " WHERE `query` = '" . $this->esc($query) . "' AND store_id = '" . $store . "' AND language_id = '" . $lang . "' AND seo_url_id <> '" . (int)$existing[0]['seo_url_id'] . "'");
				$result['duplicates_removed'] = count($existing) - 1;
			}
		} else {
			$this->exec("INSERT INTO " . $this->t('seo_url') . " SET store_id = '" . $store . "', language_id = '" . $lang . "', `query` = '" . $this->esc($query) . "', keyword = '" . $this->esc($keyword) . "'");
			$result['seo_url_id'] = (int)$this->db->getLastId();
		}

		$this->clearCacheKeys(array('seo_url', 'seo_pro', 'product', 'category', 'information'));
		$result['saved'] = true;

		return $result;
	}

	private function assertEntityExists($query) {
		if (!preg_match('/^(product|category|information|manufacturer)_id=(\d+)$/', $query, $m)) {
			return;
		}

		$table = $m[1];

		if (!$this->row("SELECT " . $table . "_id FROM " . $this->t($table) . " WHERE " . $table . "_id = '" . (int)$m[2] . "'")) {
			throw new ToolException(ucfirst($table) . ' ' . (int)$m[2] . ' does not exist.');
		}
	}

	public function updateInformation(array $args, array &$audit) {
		$id = (int)$args['information_id'];
		$page = $this->row("SELECT * FROM " . $this->t('information') . " WHERE information_id = '" . $id . "'");

		if (!$page) {
			throw new ToolException('Information page not found.');
		}

		$lang = $this->lang($args);
		$set = array();
		$changes = array();

		foreach (array('status', 'sort_order', 'bottom') as $field) {
			if (isset($args[$field])) {
				$set[] = $field . " = '" . (int)$args[$field] . "'";
				$changes[$field] = array('from' => $page[$field], 'to' => (int)$args[$field]);
			}
		}

		$descFields = array('title', 'meta_title', 'meta_description', 'meta_keyword', 'description', 'find');
		$touchesDesc = (bool)array_intersect($descFields, array_keys($args));
		$descSet = array();
		$before = array('information' => array_intersect_key($page, array_flip(array('status', 'sort_order', 'bottom'))));

		if ($touchesDesc) {
			$current = $this->row("SELECT * FROM " . $this->t('information_description') . " WHERE information_id = '" . $id . "' AND language_id = '" . $lang . "'");

			if (!$current) {
				throw new ToolException('No description for language_id ' . $lang . '.');
			}

			$before['description'] = array('language_id' => $lang) + array_intersect_key($current, array_flip(array('title', 'meta_title', 'meta_description', 'meta_keyword', 'description')));
			$limits = array('title' => 64, 'meta_title' => 255, 'meta_description' => 255, 'meta_keyword' => 255);

			foreach ($limits as $field => $max) {
				if (isset($args[$field])) {
					if ($field === 'title' && trim($args[$field]) === '') {
						throw new ToolException('title cannot be empty.');
					}

					$encoded = self::enc($args[$field]);

					if (self::charLen($encoded) > $max) {
						throw new ToolException($field . ' is too long (max ' . $max . ').');
					}

					$descSet[] = "`" . $field . "` = '" . $this->esc($encoded) . "'";
					$changes[$field] = array('from' => self::dec($current[$field]), 'to' => $args[$field]);
				}
			}

			$html = self::dec($current['description']);
			$newHtml = null;

			if (isset($args['description']) && isset($args['find'])) {
				throw new ToolException('Use either description or find/replace, not both.');
			}

			if (isset($args['description'])) {
				$newHtml = $args['description'];
			} elseif (isset($args['find'])) {
				if (!isset($args['replace'])) {
					throw new ToolException('replace is required with find.');
				}

				if ($args['find'] === '') {
					throw new ToolException('find cannot be empty.');
				}

				$count = substr_count($html, $args['find']);

				if ($count === 0) {
					throw new ToolException('find text not found in the description (match is exact and case-sensitive). Use get_information_page to copy the exact HTML.');
				}

				if ($count > 1 && empty($args['replace_all'])) {
					throw new ToolException('find text occurs ' . $count . ' times. Make it more specific or pass replace_all=true.');
				}

				$newHtml = str_replace($args['find'], $args['replace'], $html);
				$changes['replacements'] = $count;
			}

			if ($newHtml !== null) {
				$descSet[] = "description = '" . $this->esc(self::enc($newHtml)) . "'";
				$changes['description'] = array('from_length' => strlen($html), 'to_length' => strlen($newHtml), 'preview' => $this->diffPreview($html, $newHtml));
			}
		} elseif (isset($args['replace'])) {
			throw new ToolException('replace requires find.');
		}

		if (!$set && !$descSet) {
			throw new ToolException('Nothing to update: pass at least one field.');
		}

		$audit['before'] = $before;
		$result = array('information_id' => $id, 'language_id' => $lang, 'dry_run' => $this->dryRun($args), 'changes' => $changes);

		if ($this->dryRun($args)) {
			return $result;
		}

		if ($set) {
			$this->exec("UPDATE " . $this->t('information') . " SET " . implode(', ', $set) . " WHERE information_id = '" . $id . "'");
		}

		if ($descSet) {
			$this->exec("UPDATE " . $this->t('information_description') . " SET " . implode(', ', $descSet) . " WHERE information_id = '" . $id . "' AND language_id = '" . $lang . "'");
		}

		$this->clearCacheKeys(array('information'));
		$result['saved'] = true;

		return $result;
	}

	/** Short context around the first difference, to show what changed without dumping the whole page. */
	private function diffPreview($old, $new) {
		$len = min(strlen($old), strlen($new));
		$i = 0;

		while ($i < $len && $old[$i] === $new[$i]) {
			$i++;
		}

		$j = 0;

		while ($j < $len - $i && $old[strlen($old) - 1 - $j] === $new[strlen($new) - 1 - $j]) {
			$j++;
		}

		$start = max(0, $i - 80);

		return array(
			'before' => substr($old, $start, min(600, strlen($old) - $j - $start + 80)),
			'after'  => substr($new, $start, min(600, strlen($new) - $j - $start + 80)),
		);
	}
}
