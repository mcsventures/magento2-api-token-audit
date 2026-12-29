# Magento 2 API Token Audit

Free Magento 2 module from M-Connect Media. It lists every API integration and stored OAuth token on your store, flags the ones with full access or old tokens, emails you when new API access appears, and can revoke admin, customer or single tokens.

- Product page: [mconnectmedia.com/magento-2-api-token-audit.html](https://www.mconnectmedia.com/magento-2-api-token-audit.html)
- Background and manual checks: [Audit Magento API tokens and integrations](https://www.mconnectmedia.com/blog/magento-api-token-integration-audit/)

## The problem

Integration access tokens in Magento never expire. They are stored in the `oauth_token` table and keep working until someone revokes the token or deletes the integration. Changing the encryption key does not touch them.

After the CosmicSting attacks in 2024, many stores patched, rotated the crypt key and reset admin passwords. Sansec found that attackers had also added API integrations, and that those tokens [survive key rotation](https://sansec.io/research/cosmicsting-fallout). The core Integrations grid shows a name and a status. It does not show which integrations can call every API resource, how old their tokens are, or that a new one appeared last night. There is no screen that lists all tokens and no button to revoke them in bulk.

## What this module does

- Adds **System > Extensions > API Token Audit** with four parts:
  - An Integrations list with ID, name, status, who added it (admin or a module config file), created date, contact email, endpoint, access token date and flags.
  - A list of stored tokens from `oauth_token` with token ID, type, owner type, owner (integration name, admin username or customer email), created date and flags. Filter by owner, 50 rows per page. Token values and secrets are never shown.
  - An admin and customer JWT tokens part that lists each admin user with the time before which Magento refuses their API tokens, and the number of customers with such a time.
  - A recent audit log with the last 20 scans, alerts and revokes.
- Flags rows as **Full access** (the integration has `Magento_Backend::all`), **Not on known list** (name is not in your Known Integrations setting), **Old token** (older than 180 days), **Inactive with live token**, **Stored admin token** and **Revoked**.
- Scans every 15 minutes from cron. When a new integration, a new integration access token, a new stored admin token or a new full-access grant shows up, it sends one email that lists them. If that email fails it isn't sent again; the items are still in the audit log on the page. The first scan only records what exists, so you get no email on day one.
- Revoke actions on the admin page, off by default:
  - **Revoke** one stored token. It sets `revoked = 1`, which Magento's token readers refuse. Reauthorize the integration in the core grid to get a new token.
  - **Revoke all admin tokens** refuses every admin JWT issued before now (through Magento's own `UserTokenRevokerInterface`, which writes `jwt_auth_revoked`) and revokes stored admin tokens.
  - **Revoke all customer tokens** revokes stored customer tokens at once and queues JWT revocation for every customer. A cron job works through the queue every 5 minutes and stops after 40 seconds per run, so it never holds up other cron jobs for long.
- CLI: `bin/magento mconnect:tokens:list` prints the same report, and can revoke with `--revoke-token=<id>`, `--revoke-admin` or `--revoke-customers`. The command asks before it revokes (`--force` skips the question). It doesn't look at the Revoke Actions setting, so anyone who can run `bin/magento` can use it.
- Writes every revoke to the table `mconnect_api_token_audit_log`. A daily cron job deletes rows older than 365 days.

Nothing runs on storefront or API requests. The module adds no observers and no plugins.

<!-- mcm-screenshots:start -->
## Video guide

[![Api Token Audit for Magento 2 video guide](docs/guide-poster.jpg)](docs/guide.mp4)

Click the image to watch the video guide (MP4).

## Screenshots

![Api Token Audit for Magento 2: Integrations and what they can reach](docs/audit-integrations.png)
*Integrations and what they can reach* Each integration shows who added it, when its token was created and flags for full access, revoked tokens and names not on your known list. Integration tokens never expire, so this list matters.

![Api Token Audit for Magento 2: Stored integration tokens](docs/audit-stored-tokens.png)
*Stored integration tokens* Every live token in oauth_token with its owner and age, filtered to integrations. Token values and secrets are never shown, and each live token has its own Revoke button.

![Api Token Audit for Magento 2: JWT revoke times and bulk revoke](docs/audit-jwt-revoke.png)
*JWT revoke times and bulk revoke* Magento does not store admin and customer JWTs, so the page shows when each admin's tokens were last refused. Two buttons revoke all admin or all customer tokens after a confirm.

![Api Token Audit for Magento 2: Audit log](docs/audit-log.png)
*Audit log* New integrations, new tokens, full-access grants and every revoke are written here with who did it, from the admin, CLI or cron.

![Api Token Audit for Magento 2: Settings](docs/settings.png)
*Settings* Set the age at which a token counts as old, list the integrations you have checked, and turn on the email for new API access.

![Api Token Audit for Magento 2, step by step](docs/flow.gif)

<!-- mcm-screenshots:end -->

## What it does not do

- It cannot list JWT tokens. Since 2.4.4, tokens from `/V1/integration/admin/token` and `/V1/integration/customer/token` are JWTs, and Magento does not store them. The module shows when each admin's tokens were last revoked instead.
- It does not know when a token was last used. Magento keeps no record of that, and we did not want to add database writes to every API call.
- It does not delete integrations, rotate the encryption key or reset passwords. Delete integrations in System > Extensions > Integrations.
- Revoking a token stops every system that uses it. Check the owner before you press the button.
- Revoking all customer tokens signs customers out of a headless storefront or mobile app. The normal storefront session is not affected.
- Revoking all admin tokens does not end admin panel sessions.
- Nothing is sent to any outside server. Emails go only to the addresses you set.

## Settings

Stores > Configuration > M-Connect Media > API Token Audit. All settings are global (default scope).

| Setting | Config path | Default |
|---|---|---|
| Enabled (scan and alerts) | `mconnect_api_token_audit/general/enabled` | `1` |
| Flag Tokens Older Than (Days) | `mconnect_api_token_audit/general/stale_days` | `180` |
| Known Integrations (one name per line) | `mconnect_api_token_audit/general/known_integrations` | empty |
| New API Access Alert: Enabled | `mconnect_api_token_audit/alert/enabled` | `1` |
| Send Alerts To (comma separated) | `mconnect_api_token_audit/alert/recipients` | empty, uses the General Contact email |
| Email Sender | `mconnect_api_token_audit/alert/sender` | `general` |
| Revoke Actions: Enabled | `mconnect_api_token_audit/revoke/enabled` | `0` |
| Keep Audit Log For (Days) | `mconnect_api_token_audit/log/retention_days` | `365` |

The report page needs the role resource **API Token Audit**. The revoke buttons also need **Revoke API Tokens** and the Revoke Actions setting. With Enabled set to No there is no scan and no email, and the page still shows the current data.

The email template is "API Token Audit: New API Access" (Marketing > Email Templates > Add New Template > Load Template).

## Requirements

| | |
|---|---|
| Magento | Open Source or Adobe Commerce 2.4.4 or later |
| Tested on | 2.4.8 and 2.4.9 |
| PHP | 7.4 or later (any version your Magento release supports) |
| Modules | `Magento_Integration`, `Magento_Authorization`, `Magento_User`, `Magento_Customer`, `Magento_Backend`, `Magento_Email`, `Magento_Config`, `Magento_Store` |

Magento cron must run for the scan, the alerts, the customer revoke queue and the log cleanup.

## Install with Composer

```bash
composer config repositories.magento2-api-token-audit vcs https://github.com/mcsventures/magento2-api-token-audit
composer require mconnect/module-api-token-audit:^1.0
bin/magento module:enable Mconnect_ApiTokenAudit
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

## Install manually

Copy the repository contents to `app/code/Mconnect/ApiTokenAudit`, then run the same `bin/magento` commands as above.

## Check that it works

1. Print the report:

```bash
bin/magento mconnect:tokens:list
bin/magento mconnect:tokens:list --owner=integration --format=json
```

2. Open **System > Extensions > API Token Audit** in the admin. Compare the Integrations table with System > Extensions > Integrations.

3. Run the scan once by hand, or wait for cron:

```bash
bin/magento cron:run --group=default
```

The audit log on the page shows a `baseline` row. Now create and activate a test integration in System > Extensions > Integrations. Within 15 minutes you get a "New API access" email naming the integration and its token.

4. Check the tables:

```bash
mysql -e "SELECT kind, ref_id, label, first_seen_at FROM mconnect_api_token_seen" your_database
mysql -e "SELECT created_at, action, actor, affected FROM mconnect_api_token_audit_log ORDER BY entity_id DESC LIMIT 10" your_database
```

5. To try a revoke, set Revoke Actions to Yes, press **Revoke token** on the test integration and confirm. A call with that token now fails with HTTP 401.

Times in the tables are UTC. The admin page shows your store time zone. Emails and errors are logged in `var/log/api_token_audit.log`.

## Uninstall

```bash
bin/magento module:disable Mconnect_ApiTokenAudit
composer remove mconnect/module-api-token-audit
bin/magento setup:upgrade
bin/magento cache:flush
```

Revoked tokens stay revoked after uninstall. If the tables `mconnect_api_token_seen` and `mconnect_api_token_audit_log` are still there and you do not need them, drop them with `DROP TABLE`.

## Need help with your store?

This module is free under the MIT license and comes without warranty. Report problems in [GitHub issues](https://github.com/mcsventures/magento2-api-token-audit/issues).

M-Connect Media builds and maintains Magento 2 stores and extensions. If you found an integration nobody recognises, or you want a second pair of eyes after a break-in, see our [Magento security audit](https://www.mconnectmedia.com/magento-security-audit) and [Magento support services](https://www.mconnectmedia.com/magento-support-services), or [contact us](https://www.mconnectmedia.com/contact).

Need the alerts in Slack, or a last-used column for your own API clients? Our [Magento module development](https://www.mconnectmedia.com/magento-module-development) team can add it.

## Related data

The flaw behind CosmicSting is CVE-2024-34102. It's in [magento-vulnerability-data](https://github.com/mcsventures/magento-vulnerability-data), our CSV list of the 436 Magento holes published from 2015 to 2026.

## More free extensions from M-Connect Media

- Payflow Guard: [GitHub](https://github.com/mcsventures/magento2-payflow-guard), [product page](https://www.mconnectmedia.com/magento-2-payflow-guard.html)
- Store Health Check: [GitHub](https://github.com/mcsventures/magento2-store-health-check), [product page](https://www.mconnectmedia.com/magento-2-store-health-check.html)
- Admin Login Alert: [GitHub](https://github.com/mcsventures/magento2-admin-login-alert), [product page](https://www.mconnectmedia.com/magento-2-admin-login-alert.html)
- CMS Script Watch: [GitHub](https://github.com/mcsventures/magento2-cms-script-watch), [product page](https://www.mconnectmedia.com/magento-2-cms-script-watch.html)
- Admin Account Alert: [GitHub](https://github.com/mcsventures/magento2-admin-account-alert), [product page](https://www.mconnectmedia.com/magento-2-admin-account-alert.html)
- Media Webshell Guard: [GitHub](https://github.com/mcsventures/magento2-media-webshell-guard), [product page](https://www.mconnectmedia.com/magento-2-media-webshell-guard.html)

- CSP Report Collector: [GitHub](https://github.com/mcsventures/magento2-csp-report-collector) | [Product page](https://www.mconnectmedia.com/magento-2-csp-report-collector.html)

- Failed Payment Log: [GitHub](https://github.com/mcsventures/magento2-failed-payment-log) | [Product page](https://www.mconnectmedia.com/magento-2-failed-payment-log.html)

- Pending Order Cancel: [GitHub](https://github.com/mcsventures/magento2-pending-order-cancel) | [Product page](https://www.mconnectmedia.com/magento-2-pending-order-cancel.html)

- Email Log: [GitHub](https://github.com/mcsventures/magento2-email-log) | [Product page](https://www.mconnectmedia.com/magento-2-email-log.html)

- CMS Revision History: [GitHub](https://github.com/mcsventures/magento2-cms-revision-history) | [Product page](https://www.mconnectmedia.com/magento-2-cms-revision-history.html)

- Low Stock Digest: [GitHub](https://github.com/mcsventures/magento2-low-stock-digest) | [Product page](https://www.mconnectmedia.com/magento-2-low-stock-digest.html)

- Guest Cart Guard: [GitHub](https://github.com/mcsventures/magento2-guest-cart-guard) | [Product page](https://www.mconnectmedia.com/magento-2-guest-cart-guard.html)

- Admin Action Log: [GitHub](https://github.com/mcsventures/magento2-admin-action-log) | [Product page](https://www.mconnectmedia.com/magento-2-admin-action-log.html)

- Admin Session Manager: [GitHub](https://github.com/mcsventures/magento2-admin-session-manager) | [Product page](https://www.mconnectmedia.com/magento-2-admin-session-manager.html)

- Category Mass Assign: [GitHub](https://github.com/mcsventures/magento2-category-mass-assign) | [Product page](https://www.mconnectmedia.com/magento-2-category-mass-assign.html)

- Order Fraud Hold: [GitHub](https://github.com/mcsventures/magento2-order-fraud-hold) | [Product page](https://www.mconnectmedia.com/magento-2-order-fraud-hold.html)

- Guest Coupon Limit: [GitHub](https://github.com/mcsventures/magento2-guest-coupon-limit) | [Product page](https://www.mconnectmedia.com/magento-2-guest-coupon-limit.html)

- Order Comment Author: [GitHub](https://github.com/mcsventures/magento2-order-comment-author) | [Product page](https://www.mconnectmedia.com/magento-2-order-comment-author.html)

- Group Minimum Order: [GitHub](https://github.com/mcsventures/magento2-group-minimum-order) | [Product page](https://www.mconnectmedia.com/magento-2-group-minimum-order.html)

- Salable Qty Fixer: [GitHub](https://github.com/mcsventures/magento2-salable-qty-fixer) | [Product page](https://www.mconnectmedia.com/magento-2-salable-qty-fixer.html)

- Promo Mass Actions: [GitHub](https://github.com/mcsventures/magento2-promo-mass-actions) | [Product page](https://www.mconnectmedia.com/magento-2-promo-mass-actions.html)

All our Magento 2 extensions: [https://www.mconnectmedia.com/magento-2-extensions.html](https://www.mconnectmedia.com/magento-2-extensions.html)

## License

MIT. See [LICENSE](LICENSE).
