<?php
// php -S 127.0.0.1:8765 tests/opc_mcp_tools/harness/index.php   (router script)
require __DIR__ . '/bootstrap.php';

$registry = mcp_test_registry();
require_once dirname(__DIR__, 2) . '/upload/catalog/controller/extension/opc_mcp_tools/server.php';

$controller = new ControllerExtensionOpcMcpToolsServer($registry);
$controller->index();
$registry->get('response')->output();
