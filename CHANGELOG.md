# Changelog

Newest first. The admin page **MCP Tools → Updates** reads this file from the repository, so keep the heading format `## x.y.z - YYYY-MM-DD` and use `-` bullets.

## 1.4.2 - 2026-12-22
- Updates: a Releases list where you can install any version, including an older one to roll back. The single Restore button is gone.
- Updates: release notes come from this file instead of the GitHub generated notes.
- Updates: two sections, Version (check, update, list of releases with Rollback) and Changelog.
- New README banner: plug connecting to the store icon.
- Release workflow: the GitHub release text is the matching section of this file.

## 1.4.1 - 2026-12-22
- File monitor: Copy buttons on every command and clearer steps.
- File monitor: shows whether the cron job is running, and warns on every Audit tab when it was never added or has stopped.
- File monitor: detects cPanel, Hostinger hPanel, Plesk and DirectAdmin and gives the right PHP path, schedule and command.
- New README banner and screenshots.

## 1.4.0 - 2026-12-22
- Audit menu: records admin actions with before and after values.
- Database triggers on 14 sensitive tables, with the MCP key that made each change.
- Check tab: finds database changes that no admin or MCP action explains.
- Command line file monitor for cron: new or changed code files, shells in image folders, injected scripts.
- Opt-in read-only Audit tool group for the AI.

## 1.3.3 - 2026-12-22
- Check now, Update and Restore run in the background with a spinner.
- Per-client connect tabs with the real app icons.
- Wider URL field. New installs start with the endpoint on; it still needs a key.

## 1.3.2 - 2026-12-21
- Admin pages use the full width.
- The MCP Tools menu item stays highlighted.

## 1.3.1 - 2026-12-21
- Redesigned admin pages.

## 1.3.0 - 2026-12-21
- Code tool group (opt-in): read and search source files.
- Draft OCMOD modifications, always saved disabled for review.
- Code page in the admin.

## 1.2.0 - 2026-12-21
- MCP Tools menu: Connection, Tools, Activity, Security.
- Tool group switches.
- One-click signed updates with restore.

## 1.1.0 - 2026-12-20
- "Keep SKU equal to model" is now an option, off by default.
- First repository version and release workflow.

## 1.0.0 - 2026-12-20
- First version: 29 tools, API keys, audit log.
