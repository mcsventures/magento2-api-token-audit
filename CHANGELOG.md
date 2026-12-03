# Changelog

## 1.0.0 - 2026-12-13
- First release.
- Admin page System > Extensions > API Token Audit: integrations with status, who added them, created date, endpoint, access to all API resources, access token date and flags; stored tokens from `oauth_token` with owner and flags, filter by owner, 50 rows per page; admin users with their JWT revoke time; recent audit log.
- Flags: Full access, Not on known list, Old token (180 days, configurable), Inactive with live token, Stored admin token, Revoked.
- Scan every 15 minutes (cron) that emails when a new integration, integration access token, stored admin token or full-access grant appears. The first scan records a baseline without email.
- Revoke one stored token, all admin tokens (JWT and stored) or all customer tokens (stored now, JWT in cron batches of 1,000). Off by default, with its own role resource, a confirm step and a form key.
- CLI `bin/magento mconnect:tokens:list` with `--owner`, `--format=json`, `--revoke-token`, `--revoke-admin`, `--revoke-customers` and `--force`.
- Audit log table `mconnect_api_token_audit_log` with a daily purge (365 days, configurable).
- Never shows token values or secrets. Nothing runs on storefront or API requests.
