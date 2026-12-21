<?php
namespace OpcMcp\Tools;

use OpcMcp\Schema as S;
use OpcMcp\ToolException;

/** Products and categories. */
class Catalog extends Base {
	/** Store option: copy model into sku on update (off by default). */
	private function skuFromModel() {
		return $this->config && (bool)$this->config->get('module_opc_mcp_tools_sku_from_model');
	}

	public function definitions() {
		return array(
			array(
				'name' => 'search_products', 'title' => 'Search products', 'method' => 'searchProducts',
				'description' => 'Search/list products with name, model, price, active special price, quantity, status and SEO keyword. Filters combine with AND.',
				'inputSchema' => S::obj(array(
					'search'          => S::str('Text contained in product name, model or SKU'),
					'model'           => S::str('Exact model code'),
					'category_id'     => S::int('Only products in this category', 1),
					'manufacturer_id' => S::int('Only products of this manufacturer', 0),
					'status'          => S::int('1 = enabled, 0 = disabled', 0, 1),
					'quantity_max'    => S::int('Only products with quantity <= this value'),
					'price_min'       => S::num('Minimum base price'),
					'price_max'       => S::num('Maximum base price'),
					'sort'            => S::enum(array('name', 'model', 'price', 'quantity', 'date_added', 'date_modified', 'product_id', 'sort_order'), 'Sort field', 'name'),
					'order'           => S::enum(array('asc', 'desc'), 'Sort direction', 'asc'),
					'limit'           => S::limit(20, 100),
					'offset'          => S::offset(),
					'language_id'     => S::languageId(),
				)),
			),
			array(
				'name' => 'get_product', 'title' => 'Get product details', 'method' => 'getProduct',
				'description' => 'Full product record: all product columns, descriptions for every language, specials, discounts, images, categories, stores, options, attributes, related products and SEO URLs. Pass product_id or model.',
				'inputSchema' => S::obj(array(
					'product_id'       => S::int('Product ID', 1),
					'model'            => S::str('Model code (used if product_id is not given)'),
					'description_max'  => S::int('Truncate HTML descriptions to this many bytes (0 = no limit)', 0, null, 3000),
				)),
			),
			array(
				'name' => 'stock_report', 'title' => 'Low stock report', 'method' => 'stockReport',
				'description' => 'Products at or below a stock threshold, lowest first.',
				'inputSchema' => S::obj(array(
					'threshold'        => S::int('Include products with quantity <= threshold', null, null, 5),
					'include_disabled' => S::bool('Also include disabled products', false),
					'limit'            => S::limit(50, 500),
					'offset'           => S::offset(),
					'language_id'      => S::languageId(),
				)),
			),
			array(
				'name' => 'list_categories', 'title' => 'List categories', 'method' => 'listCategories',
				'description' => 'Categories with full path name, parent, status, sort order, product count and SEO keyword.',
				'inputSchema' => S::obj(array(
					'parent_id'   => S::int('Only direct children of this category (0 = top level)', 0),
					'search'      => S::str('Text contained in the category name'),
					'status'      => S::int('1 = enabled, 0 = disabled', 0, 1),
					'limit'       => S::limit(200, 1000),
					'offset'      => S::offset(),
					'language_id' => S::languageId(),
				)),
			),
			array(
				'name' => 'get_category', 'title' => 'Get category details', 'method' => 'getCategory',
				'description' => 'Full category record with descriptions for every language, stores, SEO URLs, path and product count.',
				'inputSchema' => S::obj(array(
					'category_id'     => S::int('Category ID', 1),
					'description_max' => S::int('Truncate HTML descriptions to this many bytes (0 = no limit)', 0, null, 3000),
				), array('category_id')),
			),

			// ------------------------------------------------------------ writes
			array(
				'name' => 'update_product', 'title' => 'Update product', 'method' => 'updateProduct', 'write' => true,
				'description' => 'Update selected product fields: price, quantity, status, sort_order, model and/or per-language texts (name, meta_title, meta_description, meta_keyword, tag, description as HTML). '
					. 'Only fields you pass are changed. ' . ($this->skuFromModel() ? 'This store keeps SKU equal to model, so changing model also updates sku. ' : 'SKU is not changed when model changes. ') . 'Use dry_run to preview.',
				'inputSchema' => S::obj(array(
					'product_id'   => S::int('Product ID', 1),
					'price'        => S::num('New base price (store default currency, excl. tax)'),
					'quantity'     => S::int('New stock quantity'),
					'status'       => S::int('1 = enabled, 0 = disabled', 0, 1),
					'sort_order'   => S::int('Sort order'),
					'model'        => S::str($this->skuFromModel() ? 'New model code (also copied to sku)' : 'New model code'),
					'descriptions' => S::arr(S::obj(array(
						'language_id'      => S::int('Language ID', 1),
						'name'             => S::str('Product name'),
						'meta_title'       => S::str('Meta title'),
						'meta_description' => S::str('Meta description'),
						'meta_keyword'     => S::str('Meta keywords'),
						'tag'              => S::str('Comma separated tags'),
						'description'      => S::str('Full description (HTML)'),
					), array('language_id')), 'Per-language text changes'),
					'dry_run'      => S::dryRun(),
				), array('product_id')),
			),
			array(
				'name' => 'update_category', 'title' => 'Update category', 'method' => 'updateCategory', 'write' => true,
				'description' => 'Update category status, sort_order and/or per-language texts (name, meta_title, meta_description, meta_keyword, description as HTML). Only fields you pass are changed.',
				'inputSchema' => S::obj(array(
					'category_id'  => S::int('Category ID', 1),
					'status'       => S::int('1 = enabled, 0 = disabled', 0, 1),
					'sort_order'   => S::int('Sort order'),
					'descriptions' => S::arr(S::obj(array(
						'language_id'      => S::int('Language ID', 1),
						'name'             => S::str('Category name'),
						'meta_title'       => S::str('Meta title'),
						'meta_description' => S::str('Meta description'),
						'meta_keyword'     => S::str('Meta keywords'),
						'description'      => S::str('Description (HTML)'),
					), array('language_id')), 'Per-language text changes'),
					'dry_run'      => S::dryRun(),
				), array('category_id')),
			),
		);
	}

	// ================================================================ reads

	public function searchProducts(array $args) {
		$lang = $this->lang($args);
		$where = array();

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$like = $this->esc(addcslashes(self::enc($search), '%_'));
			$where[] = "(pd.name LIKE '%" . $like . "%' OR p.model LIKE '%" . $like . "%' OR p.sku LIKE '%" . $like . "%')";
		}

		if (isset($args['model'])) {
			$where[] = "p.model = '" . $this->esc(self::enc($args['model'])) . "'";
		}

		if (isset($args['category_id'])) {
			$where[] = "p.product_id IN (SELECT product_id FROM " . $this->t('product_to_category') . " WHERE category_id = '" . (int)$args['category_id'] . "')";
		}

		if (isset($args['manufacturer_id'])) {
			$where[] = "p.manufacturer_id = '" . (int)$args['manufacturer_id'] . "'";
		}

		if (isset($args['status'])) {
			$where[] = "p.status = '" . (int)$args['status'] . "'";
		}

		if (isset($args['quantity_max'])) {
			$where[] = "p.quantity <= '" . (int)$args['quantity_max'] . "'";
		}

		if (isset($args['price_min'])) {
			$where[] = "p.price >= '" . (float)$args['price_min'] . "'";
		}

		if (isset($args['price_max'])) {
			$where[] = "p.price <= '" . (float)$args['price_max'] . "'";
		}

		$sortMap = array(
			'name' => 'pd.name', 'model' => 'p.model', 'price' => 'p.price', 'quantity' => 'p.quantity',
			'date_added' => 'p.date_added', 'date_modified' => 'p.date_modified', 'product_id' => 'p.product_id', 'sort_order' => 'p.sort_order',
		);
		$sort = $sortMap[$this->arg($args, 'sort', 'name')];
		$order = $this->arg($args, 'order', 'asc') === 'desc' ? 'DESC' : 'ASC';
		$limit = $this->limit($args, 20, 100);
		$offset = $this->offset($args);

		$from = " FROM " . $this->t('product') . " p LEFT JOIN " . $this->t('product_description') . " pd ON (pd.product_id = p.product_id AND pd.language_id = '" . $lang . "')" . $this->where($where);

		$total = (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total');

		$extra = $this->hasColumn('product', 'quantity_us') ? ', p.quantity_us' : '';

		$rows = $this->rows("SELECT p.product_id, pd.name, p.model, p.sku, p.price, p.quantity" . $extra . ", p.status, p.image, p.sort_order, p.date_added, p.date_modified,
				(SELECT ps.price FROM " . $this->t('product_special') . " ps WHERE ps.product_id = p.product_id AND ps.customer_group_id = '" . (int)$this->defaultCustomerGroupId() . "'
					AND ((ps.date_start = '0000-00-00' OR ps.date_start <= CURDATE()) AND (ps.date_end = '0000-00-00' OR ps.date_end >= CURDATE()))
					ORDER BY ps.priority ASC, ps.price ASC LIMIT 1) AS special_price,
				(SELECT su.keyword FROM " . $this->t('seo_url') . " su WHERE su.query = CONCAT('product_id=', p.product_id) AND su.store_id = '0' AND su.language_id = '" . $lang . "' LIMIT 1) AS seo_keyword"
			. $from . " ORDER BY " . $sort . " " . $order . ", p.product_id ASC LIMIT " . $offset . ", " . $limit);

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('name'));
		}

		return array(
			'total' => $total, 'offset' => $offset, 'limit' => $limit, 'language_id' => $lang,
			'currency_code' => $this->defaultCurrency(), 'products' => $rows,
		);
	}

	public function getProduct(array $args) {
		if (!empty($args['product_id'])) {
			$product = $this->row("SELECT * FROM " . $this->t('product') . " WHERE product_id = '" . (int)$args['product_id'] . "'");
		} elseif (!empty($args['model'])) {
			$product = $this->row("SELECT * FROM " . $this->t('product') . " WHERE model = '" . $this->esc(self::enc($args['model'])) . "' ORDER BY product_id LIMIT 1");
		} else {
			throw new ToolException('Pass product_id or model.');
		}

		if (!$product) {
			throw new ToolException('Product not found.');
		}

		$id = (int)$product['product_id'];
		$max = (int)$this->arg($args, 'description_max', 3000);
		$lang = $this->defaultLanguageId();

		$descriptions = array();

		foreach ($this->rows("SELECT * FROM " . $this->t('product_description') . " WHERE product_id = '" . $id . "' ORDER BY language_id") as $row) {
			$row = $this->decodeFields($row, array('name', 'description', 'tag', 'meta_title', 'meta_description', 'meta_keyword', 'short_description', 'notes'));
			$row['description'] = $this->truncate($row['description'], $max);
			unset($row['product_id']);
			$descriptions[] = $row;
		}

		$categories = $this->rows("SELECT p2c.category_id, cd.name FROM " . $this->t('product_to_category') . " p2c
			LEFT JOIN " . $this->t('category_description') . " cd ON (cd.category_id = p2c.category_id AND cd.language_id = '" . $lang . "')
			WHERE p2c.product_id = '" . $id . "' ORDER BY cd.name");

		foreach ($categories as &$category) {
			$category = $this->decodeFields($category, array('name'));
		}

		unset($category);

		$stores = array();

		foreach ($this->rows("SELECT store_id FROM " . $this->t('product_to_store') . " WHERE product_id = '" . $id . "'") as $row) {
			$stores[] = (int)$row['store_id'];
		}

		$options = array();

		if ($this->hasTable('product_option') && $this->hasTable('option_description')) {
			foreach ($this->rows("SELECT po.*, od.name FROM " . $this->t('product_option') . " po
				LEFT JOIN " . $this->t('option_description') . " od ON (od.option_id = po.option_id AND od.language_id = '" . $lang . "')
				WHERE po.product_id = '" . $id . "' ORDER BY po.product_option_id") as $option) {
				$option = $this->decodeFields($option, array('name'));
				$option['values'] = array();

				if ($this->hasTable('product_option_value')) {
					$values = $this->rows("SELECT pov.*, ovd.name FROM " . $this->t('product_option_value') . " pov
						LEFT JOIN " . $this->t('option_value_description') . " ovd ON (ovd.option_value_id = pov.option_value_id AND ovd.language_id = '" . $lang . "')
						WHERE pov.product_option_id = '" . (int)$option['product_option_id'] . "' ORDER BY pov.product_option_value_id");

					foreach ($values as $value) {
						$option['values'][] = $this->decodeFields($value, array('name'));
					}
				}

				$options[] = $option;
			}
		}

		$attributes = array();

		if ($this->hasTable('product_attribute')) {
			foreach ($this->rows("SELECT pa.attribute_id, pa.language_id, ad.name, pa.text FROM " . $this->t('product_attribute') . " pa
				LEFT JOIN " . $this->t('attribute_description') . " ad ON (ad.attribute_id = pa.attribute_id AND ad.language_id = pa.language_id)
				WHERE pa.product_id = '" . $id . "' ORDER BY pa.language_id, ad.name") as $row) {
				$attributes[] = $this->decodeFields($row, array('name', 'text'));
			}
		}

		$related = array();

		if ($this->hasTable('product_related')) {
			foreach ($this->rows("SELECT related_id FROM " . $this->t('product_related') . " WHERE product_id = '" . $id . "'") as $row) {
				$related[] = (int)$row['related_id'];
			}
		}

		return array(
			'product'       => $product,
			'descriptions'  => $descriptions,
			'specials'      => $this->rows("SELECT * FROM " . $this->t('product_special') . " WHERE product_id = '" . $id . "' ORDER BY customer_group_id, priority, price"),
			'discounts'     => $this->hasTable('product_discount') ? $this->rows("SELECT * FROM " . $this->t('product_discount') . " WHERE product_id = '" . $id . "' ORDER BY customer_group_id, quantity, priority") : array(),
			'images'        => $this->hasTable('product_image') ? $this->rows("SELECT * FROM " . $this->t('product_image') . " WHERE product_id = '" . $id . "' ORDER BY sort_order") : array(),
			'categories'    => $categories,
			'store_ids'     => $stores,
			'options'       => $options,
			'attributes'    => $attributes,
			'related_ids'   => $related,
			'seo_urls'      => $this->seoKeywords('product_id=' . $id),
			'storefront_url'=> $this->storeUrl() . 'index.php?route=product/product&product_id=' . $id,
			'currency_code' => $this->defaultCurrency(),
		);
	}

	public function stockReport(array $args) {
		$lang = $this->lang($args);
		$threshold = (int)$this->arg($args, 'threshold', 5);
		$limit = $this->limit($args, 50, 500);
		$offset = $this->offset($args);
		$where = array("p.quantity <= '" . $threshold . "'");

		if (empty($args['include_disabled'])) {
			$where[] = "p.status = '1'";
		}

		$from = " FROM " . $this->t('product') . " p LEFT JOIN " . $this->t('product_description') . " pd ON (pd.product_id = p.product_id AND pd.language_id = '" . $lang . "')" . $this->where($where);
		$extra = $this->hasColumn('product', 'quantity_us') ? ', p.quantity_us' : '';

		$rows = $this->rows("SELECT p.product_id, pd.name, p.model, p.quantity" . $extra . ", p.price, p.status, p.stock_status_id, p.date_modified" . $from
			. " ORDER BY p.quantity ASC, p.product_id ASC LIMIT " . $offset . ", " . $limit);

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('name'));
		}

		return array(
			'threshold' => $threshold,
			'total'     => (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total'),
			'offset'    => $offset,
			'products'  => $rows,
		);
	}

	public function listCategories(array $args) {
		$lang = $this->lang($args);
		$where = array();

		if (isset($args['parent_id'])) {
			$where[] = "c.parent_id = '" . (int)$args['parent_id'] . "'";
		}

		if (isset($args['status'])) {
			$where[] = "c.status = '" . (int)$args['status'] . "'";
		}

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$where[] = "cd.name LIKE '%" . $this->esc(self::enc($search)) . "%'";
		}

		$limit = $this->limit($args, 200, 1000);
		$offset = $this->offset($args);
		$hasPath = $this->hasTable('category_path');

		$pathSelect = $hasPath
			? "(SELECT GROUP_CONCAT(cd2.name ORDER BY cp.level SEPARATOR ' > ') FROM " . $this->t('category_path') . " cp
				LEFT JOIN " . $this->t('category_description') . " cd2 ON (cd2.category_id = cp.path_id AND cd2.language_id = '" . $lang . "')
				WHERE cp.category_id = c.category_id) AS path"
			: "cd.name AS path";

		$from = " FROM " . $this->t('category') . " c LEFT JOIN " . $this->t('category_description') . " cd ON (cd.category_id = c.category_id AND cd.language_id = '" . $lang . "')" . $this->where($where);

		$rows = $this->rows("SELECT c.category_id, c.parent_id, cd.name, " . $pathSelect . ", c.status, c.sort_order, c.top,
				(SELECT COUNT(*) FROM " . $this->t('product_to_category') . " p2c WHERE p2c.category_id = c.category_id) AS product_count,
				(SELECT su.keyword FROM " . $this->t('seo_url') . " su WHERE su.query = CONCAT('category_id=', c.category_id) AND su.store_id = '0' AND su.language_id = '" . $lang . "' LIMIT 1) AS seo_keyword"
			. $from . " ORDER BY path ASC, c.sort_order ASC LIMIT " . $offset . ", " . $limit);

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('name', 'path'));
		}

		return array(
			'total'      => (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total'),
			'offset'     => $offset,
			'categories' => $rows,
		);
	}

	public function getCategory(array $args) {
		$id = (int)$args['category_id'];
		$category = $this->row("SELECT * FROM " . $this->t('category') . " WHERE category_id = '" . $id . "'");

		if (!$category) {
			throw new ToolException('Category not found.');
		}

		$max = (int)$this->arg($args, 'description_max', 3000);
		$descriptions = array();

		foreach ($this->rows("SELECT * FROM " . $this->t('category_description') . " WHERE category_id = '" . $id . "' ORDER BY language_id") as $row) {
			$row = $this->decodeFields($row, array('name', 'description', 'meta_title', 'meta_description', 'meta_keyword'));
			$row['description'] = $this->truncate($row['description'], $max);
			unset($row['category_id']);
			$descriptions[] = $row;
		}

		$stores = array();

		if ($this->hasTable('category_to_store')) {
			foreach ($this->rows("SELECT store_id FROM " . $this->t('category_to_store') . " WHERE category_id = '" . $id . "'") as $row) {
				$stores[] = (int)$row['store_id'];
			}
		}

		$path = array();

		if ($this->hasTable('category_path')) {
			foreach ($this->rows("SELECT cp.path_id, cd.name FROM " . $this->t('category_path') . " cp
				LEFT JOIN " . $this->t('category_description') . " cd ON (cd.category_id = cp.path_id AND cd.language_id = '" . $this->defaultLanguageId() . "')
				WHERE cp.category_id = '" . $id . "' ORDER BY cp.level") as $row) {
				$path[] = $this->decodeFields($row, array('name'));
			}
		}

		return array(
			'category'      => $category,
			'descriptions'  => $descriptions,
			'path'          => $path,
			'store_ids'     => $stores,
			'product_count' => (int)$this->value("SELECT COUNT(*) AS total FROM " . $this->t('product_to_category') . " WHERE category_id = '" . $id . "'", 'total'),
			'seo_urls'      => $this->seoKeywords('category_id=' . $id),
		);
	}

	// ================================================================ writes

	public function updateProduct(array $args, array &$audit) {
		$id = (int)$args['product_id'];
		$before = $this->row("SELECT * FROM " . $this->t('product') . " WHERE product_id = '" . $id . "'");

		if (!$before) {
			throw new ToolException('Product not found.');
		}

		$set = array();
		$changes = array();

		if (isset($args['price'])) {
			if ($args['price'] < 0) {
				throw new ToolException('price cannot be negative.');
			}

			$set[] = "price = '" . (float)$args['price'] . "'";
			$changes['price'] = array('from' => $before['price'], 'to' => (float)$args['price']);
		}

		if (isset($args['quantity'])) {
			$set[] = "quantity = '" . (int)$args['quantity'] . "'";
			$changes['quantity'] = array('from' => $before['quantity'], 'to' => (int)$args['quantity']);
		}

		if (isset($args['status'])) {
			$set[] = "status = '" . (int)$args['status'] . "'";
			$changes['status'] = array('from' => $before['status'], 'to' => (int)$args['status']);
		}

		if (isset($args['sort_order'])) {
			$set[] = "sort_order = '" . (int)$args['sort_order'] . "'";
			$changes['sort_order'] = array('from' => $before['sort_order'], 'to' => (int)$args['sort_order']);
		}

		if (isset($args['model'])) {
			$model = trim($args['model']);

			if ($model === '' || strlen($model) > 64) {
				throw new ToolException('model must be 1-64 characters.');
			}

			// Stored HTML-escaped like every admin text field (admin form input passes through Request::clean).
			$set[] = "model = '" . $this->esc(self::enc($model)) . "'";
			$changes['model'] = array('from' => $before['model'], 'to' => $model);

			if ($this->skuFromModel()) {
				$set[] = "sku = '" . $this->esc(self::enc($model)) . "'";
				$changes['sku'] = array('from' => $before['sku'], 'to' => $model);
			}
		}

		list($descSql, $descChanges, $descBefore) = $this->planDescriptions('product_description', 'product_id', $id,
			$this->arg($args, 'descriptions', array()), array('name' => 255, 'meta_title' => 255, 'meta_description' => 255, 'meta_keyword' => 255, 'tag' => 65535, 'description' => 65535));

		if (!$set && !$descSql) {
			throw new ToolException('Nothing to update: pass at least one field.');
		}

		$audit['before'] = array('product' => array_intersect_key($before, array_flip(array('product_id', 'price', 'quantity', 'status', 'sort_order', 'model', 'sku'))), 'descriptions' => $descBefore);

		$result = array('product_id' => $id, 'dry_run' => $this->dryRun($args), 'changes' => $changes, 'description_changes' => $descChanges);

		if ($this->dryRun($args)) {
			return $result;
		}

		if ($set) {
			$set[] = 'date_modified = NOW()';
			$this->exec("UPDATE " . $this->t('product') . " SET " . implode(', ', $set) . " WHERE product_id = '" . $id . "'");
		} else {
			$this->exec("UPDATE " . $this->t('product') . " SET date_modified = NOW() WHERE product_id = '" . $id . "'");
		}

		foreach ($descSql as $sql) {
			$this->exec($sql);
		}

		$this->clearCacheKeys(array('product'));
		$result['saved'] = true;

		return $result;
	}

	public function updateCategory(array $args, array &$audit) {
		$id = (int)$args['category_id'];
		$before = $this->row("SELECT * FROM " . $this->t('category') . " WHERE category_id = '" . $id . "'");

		if (!$before) {
			throw new ToolException('Category not found.');
		}

		$set = array();
		$changes = array();

		foreach (array('status', 'sort_order') as $field) {
			if (isset($args[$field])) {
				$set[] = $field . " = '" . (int)$args[$field] . "'";
				$changes[$field] = array('from' => $before[$field], 'to' => (int)$args[$field]);
			}
		}

		list($descSql, $descChanges, $descBefore) = $this->planDescriptions('category_description', 'category_id', $id,
			$this->arg($args, 'descriptions', array()), array('name' => 255, 'meta_title' => 255, 'meta_description' => 255, 'meta_keyword' => 255, 'description' => 65535));

		if (!$set && !$descSql) {
			throw new ToolException('Nothing to update: pass at least one field.');
		}

		$audit['before'] = array('category' => array_intersect_key($before, array_flip(array('category_id', 'status', 'sort_order'))), 'descriptions' => $descBefore);
		$result = array('category_id' => $id, 'dry_run' => $this->dryRun($args), 'changes' => $changes, 'description_changes' => $descChanges);

		if ($this->dryRun($args)) {
			return $result;
		}

		$set[] = 'date_modified = NOW()';
		$this->exec("UPDATE " . $this->t('category') . " SET " . implode(', ', $set) . " WHERE category_id = '" . $id . "'");

		foreach ($descSql as $sql) {
			$this->exec($sql);
		}

		$this->clearCacheKeys(array('category', 'product'));
		$result['saved'] = true;

		return $result;
	}

	/**
	 * Plan per-language description updates. Returns array(sqlList, changes, beforeSnapshot).
	 * Only existing (id, language) rows are updated; missing rows are an error.
	 */
	protected function planDescriptions($table, $idColumn, $id, array $items, array $fields) {
		$sql = array();
		$changes = array();
		$before = array();
		$columns = $this->columns($table);

		foreach ($items as $item) {
			if (!is_array($item) || empty($item['language_id'])) {
				throw new ToolException('Each descriptions item needs language_id.');
			}

			$lang = (int)$item['language_id'];
			$current = $this->row("SELECT * FROM " . $this->t($table) . " WHERE " . $idColumn . " = '" . (int)$id . "' AND language_id = '" . $lang . "'");

			if (!$current) {
				throw new ToolException('No ' . $table . ' row for language_id ' . $lang . '.');
			}

			$set = array();

			foreach ($item as $field => $value) {
				if ($field === 'language_id') {
					continue;
				}

				if (!isset($fields[$field]) || !in_array($field, $columns, true)) {
					throw new ToolException('Field not editable in ' . $table . ': ' . $field);
				}

				if (!is_string($value)) {
					throw new ToolException($field . ' must be a string.');
				}

				if ($field === 'name' && trim($value) === '') {
					throw new ToolException('name cannot be empty.');
				}

				$encoded = self::enc($value);

				$length = $fields[$field] >= 65535 ? strlen($encoded) : self::charLen($encoded); // TEXT limits are bytes, VARCHAR limits are characters

				if ($length > $fields[$field]) {
					throw new ToolException($field . ' is too long (max ' . $fields[$field] . ' characters after HTML escaping).');
				}

				$set[] = "`" . $field . "` = '" . $this->esc($encoded) . "'";
				$changes[] = array(
					'language_id' => $lang, 'field' => $field,
					'from' => $this->truncate(self::dec($current[$field]), 500), 'to' => $this->truncate($value, 500),
				);
				$before[$lang][$field] = $current[$field];
			}

			if ($set) {
				$sql[] = "UPDATE " . $this->t($table) . " SET " . implode(', ', $set) . " WHERE " . $idColumn . " = '" . (int)$id . "' AND language_id = '" . $lang . "'";
			}
		}

		return array($sql, $changes, $before);
	}

	private function defaultCustomerGroupId() {
		$id = $this->value("SELECT `value` FROM " . $this->t('setting') . " WHERE store_id = '0' AND `key` = 'config_customer_group_id'", 'value');

		return $id ? (int)$id : 1;
	}
}
