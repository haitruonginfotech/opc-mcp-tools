<?php
namespace OpcMcp;

/** Tiny JSON-Schema builders for tool inputSchema definitions. */
class Schema {
	public static function obj(array $properties = array(), array $required = array()) {
		$schema = array('type' => 'object', 'properties' => $properties ? $properties : new \stdClass());

		if ($required) {
			$schema['required'] = $required;
		}

		return $schema;
	}

	public static function int($description, $minimum = null, $maximum = null, $default = null) {
		$s = array('type' => 'integer', 'description' => $description);

		if ($minimum !== null) $s['minimum'] = $minimum;
		if ($maximum !== null) $s['maximum'] = $maximum;
		if ($default !== null) $s['default'] = $default;

		return $s;
	}

	public static function num($description) {
		return array('type' => 'number', 'description' => $description);
	}

	public static function str($description, $default = null) {
		$s = array('type' => 'string', 'description' => $description);

		if ($default !== null) $s['default'] = $default;

		return $s;
	}

	public static function bool($description, $default = null) {
		$s = array('type' => 'boolean', 'description' => $description);

		if ($default !== null) $s['default'] = $default;

		return $s;
	}

	public static function enum(array $values, $description, $default = null) {
		$s = array('type' => 'string', 'enum' => $values, 'description' => $description);

		if ($default !== null) $s['default'] = $default;

		return $s;
	}

	public static function arr(array $items, $description) {
		return array('type' => 'array', 'items' => $items, 'description' => $description);
	}

	public static function date($description) {
		return array('type' => 'string', 'description' => $description . ' (YYYY-MM-DD)', 'pattern' => '^\d{4}-\d{2}-\d{2}$');
	}

	public static function limit($default = 20, $max = 100) {
		return self::int('Max rows to return (1-' . $max . ')', 1, $max, $default);
	}

	public static function offset() {
		return self::int('Rows to skip, for paging', 0, null, 0);
	}

	public static function languageId() {
		return self::int('Language ID. Defaults to the store default language (see store_info).', 1);
	}

	public static function dryRun() {
		return self::bool('Preview only: return the planned change without saving.', false);
	}
}
