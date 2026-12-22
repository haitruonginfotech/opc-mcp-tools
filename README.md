<p align="center">
  <img src="docs/images/banner.svg" alt="OpenCart MCP Tools" width="100%">
</p>

<h3 align="center">Turn your OpenCart store into an MCP server for AI</h3>

<p align="center"><b>English</b> · <a href="README.vi.md">Tiếng Việt</a></p>

<p align="center">
  <a href="https://github.com/haitruonginfotech/opc-mcp-tools/releases"><img alt="Release" src="https://img.shields.io/github/v/release/haitruonginfotech/opc-mcp-tools?color=0f766e"></a>
  <img alt="OpenCart" src="https://img.shields.io/badge/OpenCart-3.0.x-23a1d1">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-7.0%20to%208.3-777bb4">
  <img alt="MCP" src="https://img.shields.io/badge/MCP-Streamable%20HTTP-0f766e">
</p>

An OpenCart 3.0.x extension (tests pass on 3.0.3.9 and 3.0.5.1 / PHP 8.3; written for 3.0.2.0+ / PHP 7.0+) that exposes the store to AI assistants (Claude, Claude Code and other MCP clients) through the **Model Context Protocol** over HTTPS. It runs inside OpenCart, so it needs no SSH, no remote MySQL and no extra ports. It works like the MCP plugins on the WordPress sites.

- Source: `upload/` (OpenCart Extension Installer layout)
- Installer: `python build.py` → `dist/opc-mcp-tools.ocmod.zip`
- Tests: `tests/` (see [Testing](#testing))
- OpenCart 4 is **not supported yet** (planned).

## Screenshots

**Connection: API keys and a connect guide for each AI client**

![Connection](docs/images/connection.png)

**Tools: choose which tool groups the AI may use**

![Tools](docs/images/tools.png)

**Audit check: finds database changes that no admin or MCP key made**

![Audit check](docs/images/audit-check.png)

**Audit: every admin action and database change, with before and after**

![Admin actions](docs/images/audit-admin.png)

![Database changes](docs/images/audit-database.png)

**Audit setup: hooks, triggers and the file monitor**

![Audit setup](docs/images/audit-setup.png)

**Updates: signed GitHub releases with a changelog**

![Updates](docs/images/updates.png)

**Illustration: an AI assistant investigating a suspicious change through MCP**

![Chat](docs/images/chat.png)

> Screenshots use sample data from a test store.

## Install (staging first, then live)

1. Admin → **Extensions → Installer** → upload `dist/opc-mcp-tools.ocmod.zip`. The package has no `install.xml`, so it needs no Modifications refresh.
   - Alternative: upload the *contents* of `upload/` over FTP to the store root. Nothing is overwritten: all files are new.
2. Admin → **Extensions → Extensions → Modules** → *OPC MCP Tools (AI connector)* → **Install**. This creates the tables `opc_mcp_tools_key` and `opc_mcp_tools_log` (with DB prefix), adds default settings and leaves the module **Disabled**.
3. **Edit** → Settings tab → Status **Enabled** → Save.
4. **API keys** tab → create a key, starting with **Read only**. The full key is shown once. Only its SHA-256 hash is stored.

Endpoint: `https://<store>/index.php?route=extension/opc_mcp_tools/server`

## Connect

**Claude custom connector** (claude.ai or the desktop app: Settings → Connectors → Add custom connector)
URL: `https://<store>/index.php?route=extension/opc_mcp_tools/server&key=<KEY>`. Leave the OAuth fields empty.

**Claude Code**
```
claude mcp add --transport http mystore "https://<store>/index.php?route=extension/opc_mcp_tools/server" --header "Authorization: Bearer <KEY>"
```

**Claude Desktop (JSON config)**: use the connector UI above (remote HTTP). Alternatively use `npx mcp-remote <url-with-key>` as a stdio bridge.

Auth sources, checked in this order: `Authorization: Bearer`, `X-MCP-Key` header, `&key=` query parameter. The query parameter can be switched off in settings.

## Admin menu

The module adds **MCP Tools** to the left menu (upgrading from 1.1.0: open the module once from Extensions > Modules to add it).

- **Connection:** status, API keys, client setup, updates.
- **Tools:** switch tool groups (System, Catalog, Sales, Content, Code, Audit) on or off. **Code and Audit are off until you switch them on.**
- **Code:** review the OCMOD modifications the AI drafted, then enable or disable them.
- **Activity:** request log of the MCP endpoint.
- **Audit:** who changed what (admin, database, files), see [Audit](#audit-who-changed-what).
- **Security:** key in URL, IP allow list, Cloudflare client IP, logging.
- **Updates:** installed and latest version, a list of releases with notes from `CHANGELOG.md`, and a button to install or roll back to any version.

## Updates

The Connection page asks GitHub for a newer release at most once a day, when the page is opened (or with *Check now*). An admin with modify permission installs it with one button. Nothing is installed automatically and no MCP tool can trigger it.

A release is installed only if its zip is signed with the project key, contains only this module's files and is newer than the installed version. Replaced files are copied to `storage/opcmcp_backup/` first; **Restore** puts them back. If PHP cannot write the files, or the server lacks the `openssl` or `zip` extension, upload the release zip with the Extension Installer.

## Tools (v1.4.2)

Read-only tools are available to every key. Write tools are listed and allowed **only for keys with the "Read + write" permission**.

| Group | Read | Write |
|---|---|---|
| System | `store_info`, `get_settings` (secrets redacted), `list_extensions`, `list_modifications`, `list_tables`, `describe_table`, `run_select_query`, `read_log` | `clear_cache` |
| Catalog | `search_products`, `get_product`, `stock_report`, `list_categories`, `get_category` | `update_product`, `update_category` |
| Sales | `dashboard`, `list_orders`, `get_order`, `list_order_statuses`, `search_customers`, `get_customer`, `sales_report`, `list_coupons` | none |
| Content | `list_seo_urls`, `list_information_pages`, `get_information_page` | `upsert_seo_url`, `update_information_page` |
| Code (opt-in) | `list_code_files`, `search_code`, `read_code_file` | `save_modification` |
| Audit (opt-in) | `audit_verify`, `audit_admin_actions`, `audit_db_changes`, `audit_file_changes` | none |

## Audit: who changed what

Opt-in, off by default. **MCP Tools > Audit** answers "who did this?" when a site is hacked or changed. It has three layers:

1. **Admin actions** (47 OpenCart event hooks, no core file edited): settings, extensions, OCMOD, users, API access, layouts, file uploads and logins, with user, IP and time. Secret values are never stored, only a hash and a length. Risky actions (new extension or user, code in a setting, login from a new IP) are flagged and can be e-mailed (throttled).
2. **Database triggers** (39 `AFTER` triggers on 14 sensitive tables, named `opcaud_*`): record every change whoever makes it: admin, MCP, a script or phpMyAdmin. Each row keeps the database user, the connection and an *actor*: `admin:<user>@<ip>`, `mcp:key#<id> <name>`, or empty when the change came from outside the admin and MCP. Triggers never block a change. They need the `TRIGGER` privilege (and sometimes `log_bin_trust_function_creators` on servers with binary logging: error 1419); the page explains the error if installing fails. Rows of this module's own settings group are not logged.
3. **Checks**: the Check tab lists database changes with no matching admin or MCP action, scripts injected into settings and content, flagged admin actions and repeated login failures. `system/library/opcmcp/monitor.php` is a CLI-only monitor for cron (`baseline`, `check`, `dbcheck`, `run`) that compares code files with a baseline, looks for shells in `image/` and injected scripts, and e-mails only when the result changes. Its baseline is kept in `storage/`, outside the web root; over HTTP it answers 404.

   The **Setup** tab guesses your hosting panel (cPanel, Hostinger hPanel, Plesk, DirectAdmin or plain SSH) and gives the exact PHP path, schedule and command with Copy buttons. The monitor writes a heartbeat on every `run`, so the page shows **Running**, or warns on every Audit tab when the cron job was never added or has stopped.

The opt-in **Audit** tool group gives the AI read-only access: `audit_verify`, `audit_admin_actions`, `audit_db_changes`, `audit_file_changes`. The audit tables cannot be read with `run_select_query`. A finding is a lead, not proof: deployments and your own SQL also appear.

### Code tools and OCMOD

Source files are never written. The AI reads and searches `catalog/`, `admin/` and `system/` (never `config.php`, storage or hidden files) and drafts OpenCart 3 modifications:

1. `save_modification` checks the XML (`code` must start with `opcmcp_`, exact file paths, every search must match, PHP and Twig must still parse) and saves it **disabled**. `dry_run` shows the diff.
2. You read it in **MCP Tools > Code** and enable it.
3. You press **Refresh** in Extensions > Modifications. To undo, disable it and Refresh again.

Authentication, the loader, the Modifications page and this module cannot be modified. **This is still code running on your server:** the checks catch syntax errors, not bad logic or malicious code, so read it before enabling and try it on staging first. Source files of third-party extensions may contain API secrets, which any key can read while the group is on.

All write tools accept `dry_run: true`. Every write, error and denied call goes to the audit log together with a **before** snapshot of the changed rows. The log is in Admin → OPC MCP Tools → Audit log. Reads are logged only if "Log read tools" is on.

### Deliberately NOT included

- **Order status changes.** Stores often hook their own logic (emails, stock, external sync) into order history, so duplicating it here is unsafe. Change order status in Admin.
- **Arbitrary write SQL and direct file writes.** Code changes go through reviewed OCMOD only.
- **Settings writes.**

## Behaviour notes (important for future changes)

- **Text encoding:** OpenCart admin stores text HTML-escaped (`Request::clean` → `htmlspecialchars(ENT_COMPAT)`). Tools **decode on read** (`Base::dec`) and **encode on write** (`Base::enc`), so values match admin edits exactly. `update_information_page` find/replace works on the decoded HTML and then re-encodes it.
- **SKU and model:** by default `update_product` leaves `sku` alone. Enable *Keep SKU equal to model* in the module settings if the store always uses the model code as SKU (upgrading from 1.0.0 and relying on this: turn it on).
- **Direct SQL, not admin models:** the admin models are not loadable from the catalog side. Write tools update only the listed columns and clear the related data cache (`product`, `category`, `information`, `seo_url`). Admin `editProduct` events are **not** triggered. Check that no extension on your store depends on them.
- **Sales figures** use `config_processing_status` + `config_complete_status`. `order_status_id = 0` means an unfinished checkout ("missing order") and is excluded by default.
- **`run_select_query` protections (`SqlGuard`):**
  - The SQL is tokenized first: string literals, `"..."` and backtick identifiers are parsed, and backtick identifiers containing anything other than `[A-Za-z0-9_$]` are rejected. This closes the backtick-quote bypass found in review.
  - Accepted: exactly one statement (a `;` inside a string literal is fine), no comments. Statement types SELECT / DESCRIBE / EXPLAIN / WITH, plus SHOW only in the forms `SHOW [FULL] TABLES|COLUMNS|INDEX|CREATE TABLE|TABLE STATUS`.
  - Refused: write/DDL keywords, `INTO`, `PROCEDURE`, `SLEEP`/`BENCHMARK`/`LOAD_FILE`, `@` variables, system schemas, and `PROCESSLIST`/`ENGINE STATUS`/`VARIABLES`, because those could expose other sessions' SQL.
  - Blocked tables: `customer`, `customer_login`, `customer_online`, `customer_affiliate`, `customer_approval`, `setting`, `user`, `user_login`, `api*`, `session`, `opc_mcp_tools_key`, `opc_mcp_tools_log`. Aliases and functions could otherwise rename secret columns (password, salt, reset `code`, SMTP/payment credentials). Use the dedicated tools for these tables instead.
  - Row limit: when the outer (depth-0) query has no LIMIT, `LIMIT max_rows+1` is added and `truncated` reports overflow. An explicit outer LIMIT larger than `max_rows` is rejected, and a LIMIT inside a subquery does not count.
  - Execution: the query runs inside `START TRANSACTION READ ONLY`, and on MariaDB always under `SET STATEMENT max_statement_time=15`. Result columns named like password/salt/token/secret/api_key are redacted.
  - This is defence in depth, not a hard sandbox. The strongest extra layer would be a separate MySQL user with SELECT-only rights and no FILE privilege; that would need a second DB connection, which is not implemented.
- **Response size** is capped at about 400 KB per tool result, and a JSON-RPC batch may hold at most 20 messages. Use limit/offset.
- **Keys in URLs** (`&key=`) are allowed only when the setting is on. Install turns it on because Claude custom connectors need it; a missing setting counts as off.
- **Protocol:** MCP Streamable HTTP, stateless, JSON responses (no SSE). Supported versions: 2025-06-18, 2025-03-26 and 2024-11-05. JSON-RPC batches are accepted. `GET` returns 405, which the spec allows for servers without an SSE stream.
- **PHP notices** raised during a request are written to the OpenCart error log rather than into the JSON body. The code is compatible with PHP 7.0+ (tested on 8.3).

## Security checklist for live

- Use a **read-only key** for day-to-day use. Create a separate write key only when needed, and disable it afterwards.
- Keys in URLs can end up in access logs and profiler logs. Rotate (delete and recreate) a key if a URL leaks. Prefer the Bearer header where the client supports it.
- **Cloudflare:** if Bot Fight Mode or WAF challenges block Claude's requests, add a WAF *Skip* rule for `http.request.uri.query contains "route=extension/opc_mcp_tools/server"`. Turn on "Use Cloudflare client IP" only if the origin accepts web traffic from Cloudflare only.
- The optional IP allow list accepts IPs and CIDRs (IPv4 and IPv6). The `CF-Connecting-IP` header is used only when "Use Cloudflare client IP" is on **and** the TCP peer is inside Cloudflare's published ranges (hardcoded in the controller; update them if Cloudflare changes its list).
- **Maintenance mode** blocks the endpoint (OpenCart's maintenance startup).
- To uninstall: Extensions → Modules → Uninstall. This drops both tables and the settings. Then delete the files listed in `upload/`.

## Troubleshooting

| Symptom | Check |
|---|---|
| 404 plain text | Module status is Disabled |
| 401 | Key wrong or disabled, or the host strips the `Authorization` header. Use `&key=` or `X-MCP-Key` instead |
| 405 on POST | A redirect turned the POST into a GET. An SEO module or `.htaccess` may be redirecting `index.php?route=` URLs. Test with `curl -i -X POST` and whitelist the route |
| HTML instead of JSON | Maintenance mode, a Cloudflare challenge, or a PHP fatal error. See the OpenCart error log |
| 500 "tables are missing" | Module files were uploaded but the module was not installed. Install it in Extensions → Modules |

Quick manual test:
```
curl -i -X POST "https://<store>/index.php?route=extension/opc_mcp_tools/server" \
  -H "Authorization: Bearer <KEY>" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"store_info","arguments":{}}}'
```

## Architecture

```
catalog/controller/extension/opc_mcp_tools/server.php   HTTP entry: status/IP/auth checks, runs OpcMcp\Server, keeps notices out of JSON
system/library/opcmcp/server.php                  JSON-RPC + MCP methods (initialize, ping, tools/list, tools/call), logging hook
system/library/opcmcp/toolregistry.php            collects tool definitions, validates args, dispatches
system/library/opcmcp/tools/{base,system,catalog,sales,content,code,audit}.php   tool groups (Base = DB/text/validation helpers)
system/library/opcmcp/ocmod.php, codefiles.php     OCMOD preview/validation, safe source access
system/library/opcmcp/sqlguard.php                read-only SQL validator for run_select_query
system/library/opcmcp/keystore.php                key hashing/auth + audit log tables (shared by admin and catalog)
system/library/opcmcp/audit.php                  audit hooks, DB triggers, checks (shared by admin, MCP tools and monitor)
system/library/opcmcp/monitor.php                 CLI-only file and database monitor for cron
system/library/opcmcp/schema.php, toolexception.php
admin/controller|model|view|language/.../opc_mcp_tools   settings, keys, audit log UI
```
Classes load through OpenCart's `library()` autoloader (`OpcMcp\Tools\Catalog` → `system/library/opcmcp/tools/catalog.php`).

**To add a tool:** add a definition entry (`name`, `title`, `description`, `inputSchema` built with `OpcMcp\Schema`, `method`, `write`) to the right group's `definitions()`. Implement `method(array $args, array &$audit)`, and for writes set `$audit['before']` and honour `dry_run`. Add a case to `tests/endpoint_test.php`.

## Testing

`tests/run_tests.sh` drops and rebuilds a throwaway database from `fixtures/schema.sql` (stock OpenCart 3.0.3.9 table definitions) and `fixtures/data.sql` (fictional rows), then runs:

- `updater_test.php`: signature, package contents, backup and restore (8 checks).
- `code_test.php`: source path rules and OCMOD preview.
- `admin_test.php`: install/uninstall, menu, settings pages, keys and permissions (27 checks).
- `audit_test.php`: audit tables, hooks, triggers, actor tag, checks (18 checks, creates its own tables).
- `endpoint_test.php`: auth, protocol, every tool, SQL guard, write tools, request log, IP allow list (164 checks).

It needs `OC_ROOT` (an OpenCart 3 root, for `system/engine` and `system/library`) and a MySQL/MariaDB user that can create the test database. **Never point it at production.**

```
OC_ROOT=/path/to/opencart-3 MCP_DB_USER=root MCP_DB_PASS=secret bash tests/run_tests.sh
```

## Releasing

1. Raise `VERSION` in `upload/system/library/opcmcp/server.php` and add a changelog row here and in `README.vi.md`.
2. The repository secret `OPCMCP_SIGNING_KEY` holds the private key matching `upload/system/library/opcmcp/release-public.pem`. Keep a copy of the private key outside the repository: without it, installed shops cannot be updated from the admin.
3. Commit, then tag `vX.Y.Z` (must equal `VERSION`) and push the tag. `.github/workflows/release.yml` runs the tests, builds `opc-mcp-tools-X.Y.Z.ocmod.zip`, signs it and attaches both to a GitHub release.

## Changelog

| Version | Changes |
|---|---|
| 1.4.2 | Updates page: Version section with a list of releases and Rollback to any version, Changelog section read from `CHANGELOG.md`. New banner. |
| 1.4.1 | File monitor: Copy buttons, cron status with a warning when it is missing or stopped, hosting panel detection (cPanel, hPanel, Plesk, DirectAdmin) with the right PHP path. New README banner and screenshots. |
| 1.4.0 | Audit: admin action hooks, database triggers with MCP key attribution, integrity check, CLI file monitor for cron, opt-in read-only Audit tool group. |
| 1.3.3 | Check now, Update and Restore run in the background with a spinner. Wider URL field. New installs start with the endpoint on (it still needs a key). |
| 1.3.2 | Admin pages use the full width; the MCP Tools menu item stays highlighted. |
| 1.3.1 | Redesigned admin pages. |
| 1.3.0 | Code tool group (opt-in): read/search source, draft OCMOD modifications saved disabled for review; Code page. |
| 1.2.0 | MCP Tools menu (Connection, Tools, Activity, Security), tool group switches, one-click signed updates with restore. |
| 1.1.0 | "SKU = model" is now an option, off by default. First repository version and release workflow. |
| 1.0.0 | First version: 29 tools, API keys, audit log. |

## License

MIT, see [LICENSE](LICENSE). Copyright (c) 2026 Hai Truong IT.
