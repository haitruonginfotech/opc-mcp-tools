<?php
namespace OpcMcp;

/**
 * Collects tool definitions from tool-group classes and dispatches calls.
 *
 * Each group extends OpcMcp\Tools\Base and implements definitions(), returning
 * a list of: array(name, title, description, inputSchema, write(bool), method, destructive(bool)).
 */
class ToolRegistry {
	private $tools = array();
	private $groups = array();

	public function __construct(array $groups) {
		foreach ($groups as $group) {
			$this->groups[get_class($group)] = $group;

			foreach ($group->definitions() as $def) {
				$def['group'] = get_class($group);
				$def += array('write' => false, 'destructive' => false, 'title' => $def['name']);
				$this->tools[$def['name']] = $def;
			}
		}
	}

	public function get($name) {
		return isset($this->tools[$name]) ? $this->tools[$name] : null;
	}

	public function names($includeWrite = true) {
		$names = array();

		foreach ($this->tools as $name => $tool) {
			if ($includeWrite || !$tool['write']) {
				$names[] = $name;
			}
		}

		return $names;
	}

	public function listTools($includeWrite) {
		$list = array();

		foreach ($this->tools as $tool) {
			if ($tool['write'] && !$includeWrite) {
				continue;
			}

			$list[] = array(
				'name'        => $tool['name'],
				'title'       => $tool['title'],
				'description' => $tool['description'],
				'inputSchema' => $tool['inputSchema'],
				'annotations' => array(
					'title'           => $tool['title'],
					'readOnlyHint'    => !$tool['write'],
					'destructiveHint' => (bool)$tool['destructive'],
					'idempotentHint'  => !$tool['write'],
					'openWorldHint'   => false,
				),
			);
		}

		return $list;
	}

	/**
	 * @param array $audit by-reference bag; write tools set $audit['before'] to the pre-change snapshot
	 */
	public function call($name, array &$args, array &$audit) {
		$tool = $this->get($name);

		if (!$tool) {
			throw new ToolException('Unknown tool: ' . $name);
		}

		$group = $this->groups[$tool['group']];
		$group->validate($tool['inputSchema'], $args);

		return $group->{$tool['method']}($args, $audit);
	}
}
