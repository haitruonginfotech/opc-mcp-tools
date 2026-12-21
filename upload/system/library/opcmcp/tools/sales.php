<?php
namespace OpcMcp\Tools;

use OpcMcp\Schema as S;
use OpcMcp\ToolException;

/** Orders, customers, coupons and sales reporting (read-only). */
class Sales extends Base {
	public function definitions() {
		return array(
			array(
				'name' => 'dashboard', 'title' => 'Store dashboard', 'method' => 'dashboard',
				'description' => 'One-call overview: sales today / last N days (orders in processing+complete statuses), orders by status, low-stock products and latest orders.',
				'inputSchema' => S::obj(array(
					'days'            => S::int('Period length in days for the summary', 1, 365, 7),
					'stock_threshold' => S::int('Low stock threshold', null, null, 5),
				)),
			),
			array(
				'name' => 'list_orders', 'title' => 'List orders', 'method' => 'listOrders',
				'description' => 'List orders newest first with customer, status, total and store. Orders with order_status_id 0 are unfinished checkouts ("missing orders") and are excluded unless include_missing=true.',
				'inputSchema' => S::obj(array(
					'order_status_id' => S::int('Only this order status (see list_order_statuses)', 0),
					'include_missing' => S::bool('Include unfinished checkouts (status 0)', false),
					'date_from'       => S::date('Added on/after'),
					'date_to'         => S::date('Added on/before'),
					'customer'        => S::str('Text contained in customer name, email or telephone'),
					'customer_id'     => S::int('Customer ID', 0),
					'min_total'       => S::num('Minimum order total'),
					'store_id'        => S::int('Store ID', 0),
					'limit'           => S::limit(20, 200),
					'offset'          => S::offset(),
				)),
			),
			array(
				'name' => 'get_order', 'title' => 'Get order details', 'method' => 'getOrder',
				'description' => 'Full order: header (customer, addresses, payment/shipping methods), products with options, totals and status history.',
				'inputSchema' => S::obj(array('order_id' => S::int('Order ID', 1)), array('order_id')),
			),
			array(
				'name' => 'list_order_statuses', 'title' => 'List order statuses', 'method' => 'listOrderStatuses',
				'description' => 'All order statuses with IDs, plus which ones count as processing / complete in store settings.',
				'inputSchema' => S::obj(array('language_id' => S::languageId())),
			),
			array(
				'name' => 'search_customers', 'title' => 'Search customers', 'method' => 'searchCustomers',
				'description' => 'Search customers by name, email or telephone, with number of orders and total spent (orders with status > 0). Passwords/tokens are never returned.',
				'inputSchema' => S::obj(array(
					'search' => S::str('Text contained in name, email or telephone'),
					'status' => S::int('1 = enabled, 0 = disabled', 0, 1),
					'limit'  => S::limit(20, 100),
					'offset' => S::offset(),
				)),
			),
			array(
				'name' => 'get_customer', 'title' => 'Get customer details', 'method' => 'getCustomer',
				'description' => 'Customer profile (secrets redacted), addresses, customer group and the 20 latest orders. Pass customer_id or email.',
				'inputSchema' => S::obj(array(
					'customer_id' => S::int('Customer ID', 1),
					'email'       => S::str('Exact email address'),
				)),
			),
			array(
				'name' => 'sales_report', 'title' => 'Sales report', 'method' => 'salesReport',
				'description' => 'Revenue, order count and average order value grouped by day/week/month, plus top products by quantity and revenue. Counts orders in processing+complete statuses unless status_scope says otherwise.',
				'inputSchema' => S::obj(array(
					'date_from'    => S::date('Start date (default: 30 days ago)'),
					'date_to'      => S::date('End date (default: today)'),
					'group_by'     => S::enum(array('day', 'week', 'month'), 'Grouping', 'day'),
					'status_scope' => S::enum(array('sales', 'complete', 'all'), 'sales = processing+complete statuses, complete = complete only, all = any status > 0', 'sales'),
					'store_id'     => S::int('Only this store', 0),
					'top'          => S::int('Number of top products', 1, 100, 10),
				)),
			),
			array(
				'name' => 'list_coupons', 'title' => 'List coupons', 'method' => 'listCoupons',
				'description' => 'Discount coupons with type, discount, dates, status and times used.',
				'inputSchema' => S::obj(array(
					'status' => S::int('1 = enabled, 0 = disabled', 0, 1),
					'search' => S::str('Text contained in coupon name or code'),
					'limit'  => S::limit(50, 200),
					'offset' => S::offset(),
				)),
			),
		);
	}

	private function statusNameJoin($alias, $lang) {
		return " LEFT JOIN " . $this->t('order_status') . " os ON (os.order_status_id = " . $alias . ".order_status_id AND os.language_id = '" . (int)$lang . "')";
	}

	public function dashboard(array $args) {
		$days = (int)$this->arg($args, 'days', 7);
		$threshold = (int)$this->arg($args, 'stock_threshold', 5);
		$lang = $this->defaultLanguageId();
		$sale = implode(',', $this->saleStatusIds());
		$o = $this->t('order');

		$today = $this->row("SELECT COUNT(*) AS orders, COALESCE(SUM(total), 0) AS revenue FROM " . $o . " WHERE order_status_id IN (" . $sale . ") AND DATE(date_added) = CURDATE()");
		$period = $this->row("SELECT COUNT(*) AS orders, COALESCE(SUM(total), 0) AS revenue, COALESCE(AVG(total), 0) AS average_order_value FROM " . $o . "
			WHERE order_status_id IN (" . $sale . ") AND date_added >= DATE_SUB(CURDATE(), INTERVAL " . ($days - 1) . " DAY)");

		$byStatus = $this->rows("SELECT o.order_status_id, os.name AS status, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS total FROM " . $o . " o" . $this->statusNameJoin('o', $lang) . "
			WHERE o.order_status_id > 0 AND o.date_added >= DATE_SUB(CURDATE(), INTERVAL " . ($days - 1) . " DAY)
			GROUP BY o.order_status_id, os.name ORDER BY orders DESC");

		$latest = $this->rows("SELECT o.order_id, CONCAT(o.firstname, ' ', o.lastname) AS customer, o.email, os.name AS status, o.total, o.currency_code, o.store_id, o.date_added
			FROM " . $o . " o" . $this->statusNameJoin('o', $lang) . " WHERE o.order_status_id > 0 ORDER BY o.order_id DESC LIMIT 10");

		$lowStock = $this->rows("SELECT p.product_id, pd.name, p.model, p.quantity FROM " . $this->t('product') . " p
			LEFT JOIN " . $this->t('product_description') . " pd ON (pd.product_id = p.product_id AND pd.language_id = '" . $lang . "')
			WHERE p.status = '1' AND p.quantity <= '" . $threshold . "' ORDER BY p.quantity ASC, p.product_id ASC LIMIT 10");

		foreach ($lowStock as &$row) {
			$row = $this->decodeFields($row, array('name'));
		}

		unset($row);

		return array(
			'currency_code'      => $this->defaultCurrency(),
			'sale_status_ids'    => $this->saleStatusIds(),
			'today'              => $today,
			'period_days'        => $days,
			'period'             => $period,
			'orders_by_status'   => $byStatus,
			'missing_orders_in_period' => (int)$this->value("SELECT COUNT(*) AS total FROM " . $o . " WHERE order_status_id = '0' AND date_added >= DATE_SUB(CURDATE(), INTERVAL " . ($days - 1) . " DAY)", 'total'),
			'low_stock_count'    => (int)$this->value("SELECT COUNT(*) AS total FROM " . $this->t('product') . " WHERE status = '1' AND quantity <= '" . $threshold . "'", 'total'),
			'low_stock_sample'   => $lowStock,
			'latest_orders'      => $latest,
		);
	}

	public function listOrders(array $args) {
		$lang = $this->defaultLanguageId();
		$where = array();

		if (isset($args['order_status_id'])) {
			$where[] = "o.order_status_id = '" . (int)$args['order_status_id'] . "'";
		} elseif (empty($args['include_missing'])) {
			$where[] = "o.order_status_id > '0'";
		}

		if ($from = $this->dateArg($args, 'date_from')) {
			$where[] = "o.date_added >= '" . $this->esc($from) . " 00:00:00'";
		}

		if ($to = $this->dateArg($args, 'date_to')) {
			$where[] = "o.date_added <= '" . $this->esc($to) . " 23:59:59'";
		}

		if (($customer = trim((string)$this->arg($args, 'customer', ''))) !== '') {
			$c = $this->esc($customer);
			$where[] = "(CONCAT(o.firstname, ' ', o.lastname) LIKE '%" . $c . "%' OR o.email LIKE '%" . $c . "%' OR o.telephone LIKE '%" . $c . "%')";
		}

		if (isset($args['customer_id'])) {
			$where[] = "o.customer_id = '" . (int)$args['customer_id'] . "'";
		}

		if (isset($args['min_total'])) {
			$where[] = "o.total >= '" . (float)$args['min_total'] . "'";
		}

		if (isset($args['store_id'])) {
			$where[] = "o.store_id = '" . (int)$args['store_id'] . "'";
		}

		$limit = $this->limit($args, 20, 200);
		$offset = $this->offset($args);
		$from = " FROM " . $this->t('order') . " o" . $this->where($where);

		$rows = $this->rows("SELECT o.order_id, o.store_id, o.customer_id, CONCAT(o.firstname, ' ', o.lastname) AS customer, o.email, o.telephone,
				o.order_status_id, os.name AS status, o.total, o.currency_code, o.currency_value, o.payment_method, o.shipping_method, o.date_added, o.date_modified
			FROM " . $this->t('order') . " o" . $this->statusNameJoin('o', $lang) . $this->where($where) . "
			ORDER BY o.order_id DESC LIMIT " . $offset . ", " . $limit);

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('customer', 'payment_method', 'shipping_method'));
		}

		return array('total' => (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total'), 'offset' => $offset, 'limit' => $limit, 'orders' => $rows);
	}

	public function getOrder(array $args) {
		$id = (int)$args['order_id'];
		$lang = $this->defaultLanguageId();
		$order = $this->row("SELECT o.*, os.name AS order_status FROM " . $this->t('order') . " o" . $this->statusNameJoin('o', $lang) . " WHERE o.order_id = '" . $id . "'");

		if (!$order) {
			throw new ToolException('Order not found.');
		}

		$order = self::redactRow($order);

		$products = $this->rows("SELECT * FROM " . $this->t('order_product') . " WHERE order_id = '" . $id . "' ORDER BY order_product_id");

		foreach ($products as &$product) {
			$product = $this->decodeFields($product, array('name'));
			$product['options'] = $this->hasTable('order_option')
				? $this->rows("SELECT name, value, type, product_option_id, product_option_value_id FROM " . $this->t('order_option') . " WHERE order_id = '" . $id . "' AND order_product_id = '" . (int)$product['order_product_id'] . "'")
				: array();
		}

		unset($product);

		$history = $this->rows("SELECT oh.order_history_id, oh.order_status_id, os.name AS status, oh.notify, oh.comment, oh.date_added
			FROM " . $this->t('order_history') . " oh" . $this->statusNameJoin('oh', $lang) . " WHERE oh.order_id = '" . $id . "' ORDER BY oh.date_added, oh.order_history_id");

		return array(
			'order'    => $order,
			'products' => $products,
			'totals'   => $this->rows("SELECT code, title, value, sort_order FROM " . $this->t('order_total') . " WHERE order_id = '" . $id . "' ORDER BY sort_order"),
			'history'  => $history,
		);
	}

	public function listOrderStatuses(array $args) {
		$lang = $this->lang($args);
		$rows = $this->rows("SELECT order_status_id, name FROM " . $this->t('order_status') . " WHERE language_id = '" . $lang . "' ORDER BY order_status_id");
		$processing = $this->config ? (array)$this->config->get('config_processing_status') : array();
		$complete = $this->config ? (array)$this->config->get('config_complete_status') : array();

		return array(
			'statuses'              => $rows,
			'processing_status_ids' => array_map('intval', $processing),
			'complete_status_ids'   => array_map('intval', $complete),
			'note'                  => 'order_status_id 0 = unfinished checkout ("missing order").',
		);
	}

	public function searchCustomers(array $args) {
		$where = array();

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$s = $this->esc($search);
			$where[] = "(CONCAT(c.firstname, ' ', c.lastname) LIKE '%" . $s . "%' OR c.email LIKE '%" . $s . "%' OR c.telephone LIKE '%" . $s . "%')";
		}

		if (isset($args['status'])) {
			$where[] = "c.status = '" . (int)$args['status'] . "'";
		}

		$limit = $this->limit($args, 20, 100);
		$offset = $this->offset($args);
		$from = " FROM " . $this->t('customer') . " c" . $this->where($where);

		$rows = $this->rows("SELECT c.customer_id, CONCAT(c.firstname, ' ', c.lastname) AS name, c.email, c.telephone, c.customer_group_id, c.status, c.newsletter, c.date_added,
				(SELECT COUNT(*) FROM " . $this->t('order') . " o WHERE o.customer_id = c.customer_id AND o.order_status_id > '0') AS order_count,
				(SELECT COALESCE(SUM(o.total), 0) FROM " . $this->t('order') . " o WHERE o.customer_id = c.customer_id AND o.order_status_id > '0') AS total_spent"
			. $from . " ORDER BY c.customer_id DESC LIMIT " . $offset . ", " . $limit);

		foreach ($rows as &$row) {
			$row = $this->decodeFields($row, array('name'));
		}

		return array('total' => (int)$this->value("SELECT COUNT(*) AS total" . $from, 'total'), 'offset' => $offset, 'customers' => $rows);
	}

	public function getCustomer(array $args) {
		if (!empty($args['customer_id'])) {
			$customer = $this->row("SELECT * FROM " . $this->t('customer') . " WHERE customer_id = '" . (int)$args['customer_id'] . "'");
		} elseif (!empty($args['email'])) {
			$customer = $this->row("SELECT * FROM " . $this->t('customer') . " WHERE LOWER(email) = '" . $this->esc(strtolower($args['email'])) . "' LIMIT 1");
		} else {
			throw new ToolException('Pass customer_id or email.');
		}

		if (!$customer) {
			throw new ToolException('Customer not found.');
		}

		$id = (int)$customer['customer_id'];

		foreach (array('password', 'salt', 'token', 'code', 'cart', 'wishlist') as $secret) {
			unset($customer[$secret]);
		}

		$customer = self::redactRow($customer);

		$group = $this->hasTable('customer_group_description')
			? $this->value("SELECT name FROM " . $this->t('customer_group_description') . " WHERE customer_group_id = '" . (int)$customer['customer_group_id'] . "' AND language_id = '" . $this->defaultLanguageId() . "'", 'name')
			: null;

		$orders = $this->listOrders(array('customer_id' => $id, 'limit' => 20));

		return array(
			'customer'       => $customer,
			'customer_group' => $group,
			'addresses'      => $this->hasTable('address') ? $this->rows("SELECT * FROM " . $this->t('address') . " WHERE customer_id = '" . $id . "'") : array(),
			'order_count'    => $orders['total'],
			'latest_orders'  => $orders['orders'],
		);
	}

	public function salesReport(array $args) {
		$to = $this->dateArg($args, 'date_to') ?: date('Y-m-d');
		$from = $this->dateArg($args, 'date_from') ?: date('Y-m-d', strtotime($to . ' -29 days'));

		if ($from > $to) {
			throw new ToolException('date_from must be before date_to.');
		}

		$scope = $this->arg($args, 'status_scope', 'sales');

		if ($scope === 'all') {
			$statusSql = "o.order_status_id > '0'";
		} elseif ($scope === 'complete') {
			$complete = $this->config ? array_map('intval', (array)$this->config->get('config_complete_status')) : array();
			$statusSql = "o.order_status_id IN (" . implode(',', $complete ? $complete : array(-1)) . ")";
		} else {
			$statusSql = "o.order_status_id IN (" . implode(',', $this->saleStatusIds()) . ")";
		}

		$where = array($statusSql, "o.date_added >= '" . $this->esc($from) . " 00:00:00'", "o.date_added <= '" . $this->esc($to) . " 23:59:59'");

		if (isset($args['store_id'])) {
			$where[] = "o.store_id = '" . (int)$args['store_id'] . "'";
		}

		$groupBy = $this->arg($args, 'group_by', 'day');
		$periodExpr = $groupBy === 'month' ? "DATE_FORMAT(o.date_added, '%Y-%m')" : ($groupBy === 'week' ? "DATE_FORMAT(o.date_added, '%x-W%v')" : "DATE(o.date_added)");
		$w = $this->where($where);

		$summary = $this->row("SELECT COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue, COALESCE(AVG(o.total), 0) AS average_order_value FROM " . $this->t('order') . " o" . $w);
		$periods = $this->rows("SELECT " . $periodExpr . " AS period, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue FROM " . $this->t('order') . " o" . $w . " GROUP BY period ORDER BY period");

		$top = (int)$this->arg($args, 'top', 10);
		$topProducts = $this->rows("SELECT op.product_id, op.name, op.model, SUM(op.quantity) AS quantity, SUM(op.total + op.tax * op.quantity) AS revenue_incl_tax, COUNT(DISTINCT op.order_id) AS orders
			FROM " . $this->t('order_product') . " op JOIN " . $this->t('order') . " o ON (o.order_id = op.order_id)" . $w . "
			GROUP BY op.product_id, op.name, op.model ORDER BY quantity DESC LIMIT " . $top);

		foreach ($topProducts as &$row) {
			$row = $this->decodeFields($row, array('name'));
		}

		return array(
			'date_from' => $from, 'date_to' => $to, 'status_scope' => $scope, 'currency_code' => $this->defaultCurrency(),
			'note' => 'Order totals are summed in the store default currency (order.total is stored in default currency).',
			'summary' => $summary, 'by_' . $groupBy => $periods, 'top_products' => $topProducts,
		);
	}

	public function listCoupons(array $args) {
		$where = array();

		if (isset($args['status'])) {
			$where[] = "c.status = '" . (int)$args['status'] . "'";
		}

		if (($search = trim((string)$this->arg($args, 'search', ''))) !== '') {
			$s = $this->esc($search);
			$where[] = "(c.name LIKE '%" . $s . "%' OR c.code LIKE '%" . $s . "%')";
		}

		$limit = $this->limit($args, 50, 200);
		$offset = $this->offset($args);
		$used = $this->hasTable('coupon_history') ? "(SELECT COUNT(*) FROM " . $this->t('coupon_history') . " ch WHERE ch.coupon_id = c.coupon_id)" : "NULL";

		$rows = $this->rows("SELECT c.coupon_id, c.name, c.code, c.type, c.discount, c.total AS min_total, c.logged, c.shipping, c.date_start, c.date_end,
				c.uses_total, c.uses_customer, c.status, c.date_added, " . $used . " AS times_used
			FROM " . $this->t('coupon') . " c" . $this->where($where) . " ORDER BY c.coupon_id DESC LIMIT " . $offset . ", " . $limit);

		return array('total' => (int)$this->value("SELECT COUNT(*) AS total FROM " . $this->t('coupon') . " c" . $this->where($where), 'total'), 'coupons' => $rows, 'note' => 'type P = percentage, F = fixed amount');
	}
}
