<?php
namespace OpcMcp;

/** Tool groups that can be switched on and off in the admin. */
class Groups {
	const ALL = array(
		'system'  => array('class' => '\\OpcMcp\\Tools\\System', 'label' => 'System', 'help' => 'Store info, settings (secrets hidden), extensions, database tables, read-only SQL, logs, clear cache.'),
		'catalog' => array('class' => '\\OpcMcp\\Tools\\Catalog', 'label' => 'Catalog', 'help' => 'Products, stock and categories.'),
		'sales'   => array('class' => '\\OpcMcp\\Tools\\Sales', 'label' => 'Sales', 'help' => 'Orders, customers, sales reports and coupons (read only, contains personal data).'),
		'content' => array('class' => '\\OpcMcp\\Tools\\Content', 'label' => 'Content', 'help' => 'SEO URLs and information pages.'),
	);

	/** @param string $disabled comma separated group keys */
	public static function enabled($disabled) {
		return array_diff_key(self::ALL, array_flip(explode(',', (string)$disabled)));
	}

	public static function instances($registry, $disabled = '') {
		$list = array();

		foreach (self::enabled($disabled) as $group) {
			$list[] = new $group['class']($registry);
		}

		return $list;
	}
}
