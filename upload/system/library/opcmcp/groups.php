<?php
namespace OpcMcp;

/** Tool groups that can be switched on and off in the admin. */
class Groups {
	const ALL = array(
		'system'  => array('class' => '\\OpcMcp\\Tools\\System', 'label' => 'System', 'help' => 'Store info, settings (secrets hidden), extensions, database tables, read-only SQL, logs, clear cache.'),
		'catalog' => array('class' => '\\OpcMcp\\Tools\\Catalog', 'label' => 'Catalog', 'help' => 'Products, stock and categories.'),
		'sales'   => array('class' => '\\OpcMcp\\Tools\\Sales', 'label' => 'Sales', 'help' => 'Orders, customers, sales reports and coupons (read only, contains personal data).'),
		'content' => array('class' => '\\OpcMcp\\Tools\\Content', 'label' => 'Content', 'help' => 'SEO URLs and information pages.'),
		'code'    => array('class' => '\\OpcMcp\\Tools\\Code', 'label' => 'Code', 'help' => 'Read and search source code, draft OCMOD modifications (saved disabled for your review). Off by default: code can contain API secrets, and an enabled modification runs on your server.', 'optin' => true),
		'audit'   => array('class' => '\\OpcMcp\\Tools\\Audit', 'label' => 'Audit', 'help' => 'Read-only view of the audit trail: admin actions, database changes and the integrity check. Off by default: it shows IP addresses and admin usernames.', 'optin' => true),
	);

	/**
	 * Opt-in groups stay off until listed in $optin, so an update never switches them on.
	 *
	 * @param string $disabled comma separated group keys
	 * @param string $optin    comma separated opt-in group keys the admin switched on
	 */
	public static function enabled($disabled, $optin = '') {
		$on = explode(',', (string)$optin);
		$list = array_diff_key(self::ALL, array_flip(explode(',', (string)$disabled)));

		foreach ($list as $key => $group) {
			if (!empty($group['optin']) && !in_array($key, $on, true)) {
				unset($list[$key]);
			}
		}

		return $list;
	}

	public static function instances($registry, $disabled = '', $optin = '') {
		$list = array();

		foreach (self::enabled($disabled, $optin) as $group) {
			$list[] = new $group['class']($registry);
		}

		return $list;
	}
}
