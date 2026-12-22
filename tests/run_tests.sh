#!/usr/bin/env bash
# Runs the test suite against a throwaway MariaDB/MySQL database. The database is DROPPED first.
# Usage: OC_ROOT=/path/to/opencart-3 ./tests/run_tests.sh
# Requires: php (7.0+ with mysqli, curl), the mysql client, and a user that can create the database.
set -euo pipefail
cd "$(dirname "$0")/.."
[ -n "${OC_ROOT:-}" ] || { echo "Set OC_ROOT to an OpenCart 3 root (the folder holding system/)" >&2; exit 1; }
export MCP_DB_HOST="${MCP_DB_HOST:-127.0.0.1}" MCP_DB_USER="${MCP_DB_USER:-oc}" MCP_DB_PASS="${MCP_DB_PASS-ocpass}" MCP_DB_NAME="${MCP_DB_NAME:-opcmcp_test}"
export MYSQL_PWD="$MCP_DB_PASS"
MYSQL=(mysql -h "$MCP_DB_HOST" -u "$MCP_DB_USER")
"${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$MCP_DB_NAME\`; CREATE DATABASE \`$MCP_DB_NAME\` CHARACTER SET utf8;"
for f in schema data; do
  "${MYSQL[@]}" --init-command="SET SESSION sql_mode=''" "$MCP_DB_NAME" < "tests/fixtures/$f.sql"
done
rm -rf "${TMPDIR:-/tmp}/opc_mcp_tools_test_storage"
php tests/updater_test.php
php tests/code_test.php
php tests/admin_test.php
php tests/audit_test.php
php -S 127.0.0.1:8765 tests/harness/index.php >/dev/null 2>&1 &
SERVER=$!
trap 'kill $SERVER' EXIT
sleep 1
php tests/endpoint_test.php
