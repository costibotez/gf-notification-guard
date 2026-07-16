# CLAUDE.md — Gravity Forms Notification Guard

Guidance for working in this repository. Read this before changing capture,
retry, alert, or schema code.

## What this plugin is

A Gravity Forms add-on that reconciles **every entry** against the notifications
that *should* have fired, retries failures, and alerts the site owner on an
**independent channel** when a lead exists but no email went out.

The differentiator is entry↔notification **reconciliation** ("was a send even
attempted?"), not SMTP/mail logging. Never position or design it as a mail log —
SMTP plugins already log transport; none of them know an entry existed for which
no notification was ever attempted.

- **Stack:** WordPress plugin · PHP 8.0+ · WP 6.4+ · Gravity Forms 2.7+
- **Framework:** official GF Add-On Framework (`GFAddOn`) for settings, per-form
  tab, logging, and uninstall
- **Text domain:** `gf-notification-guard` (all strings translatable)
- **Coding standard:** PHPCS `WordPress-Extra` (`phpcs.xml.dist`)

## Architecture

```
gf-notification-guard.php     Bootstrap: constants, GFAddOn registration on
                              gform_loaded, activation/deactivation, no-GF notice.
includes/
  class-gfng-addon.php        GFAddOn subclass. Global + per-form settings,
                              Forms submenu (Dashboard/Ledger tabs), Resend
                              handler, admin CSS. Boots the four subsystems.
  class-gfng-ledger.php       Data-access layer for {prefix}gfng_ledger:
                              dbDelta schema, CRUD, filtered queries, per-form
                              stats, retention prune, drop.
  class-gfng-capture.php      The core. Snapshots expected notifications,
                              records attempts, reconciles silent failures.
  class-gfng-retry.php        WP-Cron backoff retries + manual resend.
  class-gfng-alerts.php       Independent alerts (email + webhook), throttled.
  class-gfng-report.php       Weekly HTML Lead Delivery Report + daily prune.
  class-gfng-ledger-table.php WP_List_Table for the Ledger tab.
uninstall.php                 Drop table, delete options, clear cron.
```

### Subsystem boot

`GFNG_Addon::init()` runs on every request (front end included, so submissions
are captured) and calls `GFNG_Capture::init()`, `GFNG_Retry::init()`,
`GFNG_Alerts::init()`, `GFNG_Report::init()`. Admin-only wiring (menu, Resend,
CSS) lives in `init_admin()`.

## Database schema — `{prefix}gfng_ledger`

Created via `dbDelta` in `GFNG_Ledger::install()` (idempotent; runs on activate
and upgrade). Formatting matters — dbDelta needs two spaces after `PRIMARY KEY`
and one field per line.

| Column              | Type                     | Notes                                   |
|---------------------|--------------------------|-----------------------------------------|
| `id`                | BIGINT UNSIGNED AI PK    |                                         |
| `entry_id`          | BIGINT UNSIGNED, idx     | GF entry                                |
| `form_id`           | BIGINT UNSIGNED, idx     | GF form                                 |
| `notification_id`   | VARCHAR(191)             | GF notification GUID                     |
| `notification_name` | VARCHAR(255)             | display name / subject / id fallback     |
| `recipient`         | TEXT                     | resolved to-address                      |
| `status`            | VARCHAR(20), idx         | `sent` / `failed` / `skipped` / `retrying` |
| `reason`            | TEXT                     | plain-English explanation                |
| `attempts`          | TINYINT UNSIGNED         | send attempts so far                     |
| `created_at`        | DATETIME, idx            |                                         |
| `updated_at`        | DATETIME                 |                                         |

Statuses are the fixed set in `GFNG_Ledger::statuses()`. `retrying` is a
transient state a row sits in between a failure and its next scheduled attempt.

## Hook map

### Capture (`GFNG_Capture`)
| Hook                        | Type   | Purpose                                                        |
|-----------------------------|--------|----------------------------------------------------------------|
| `gform_after_submission`    | action | Snapshot expected notifications; write `skipped` rows for disabled / conditional-logic-failed; stash expected set; schedule reconcile (+2 min). |
| `gform_pre_send_email`      | filter | Remember the in-flight notification so `wp_mail_failed` can be attributed. |
| `wp_mail_failed`            | action | Capture the transport error message for the current send.      |
| `gform_send_email_failed`   | action | Capture the GF-level failure reason only (GF fires this *and* `gform_after_email` for one failure — recording here too would double-count). |
| `gform_after_email`         | action | **Sole** attempt recorder → `sent` or `failed`; drop from expected set. |
| `gfng_reconcile`            | cron   | Anything still expected was never attempted → `failed` (silent failure). |

Internal event: `gfng_notification_failed` fires on every failure and drives
both retry scheduling and alerts.

### Retry (`GFNG_Retry`)
| Hook                       | Type   | Purpose                                    |
|----------------------------|--------|--------------------------------------------|
| `gfng_notification_failed` | action | Schedule the next retry (backoff).         |
| `gfng_retry`               | cron   | Execute one attempt; reschedule or resolve. |

Backoff: attempt 1 → 5 min, 2 → 30 min, 3 → 120 min. Max 3 attempts. Retries and
manual resend both re-run `GFCommon::send_notification()`.

### Alerts (`GFNG_Alerts`)
| Hook                       | Type   | Purpose                                              |
|----------------------------|--------|------------------------------------------------------|
| `gfng_notification_failed` | action | Send now (first hit) or enqueue for the batch.       |
| `gfng_alert_flush`         | cron   | Flush the 15-min batch as one message.               |

Throttle: max 1 alert per form per 15 min. First failure alerts immediately and
opens the window; further failures batch into the scheduled flush. Webhook
payload is privacy-safe by default (entry IDs + form title only); enabling
"webhook detail" adds notification names. Filter: `gfng_webhook_payload`.

### Report (`GFNG_Report`)
| Hook                 | Type | Purpose                                     |
|----------------------|------|---------------------------------------------|
| `gfng_weekly_report` | cron | Build + send the weekly HTML report.        |
| `gfng_daily_prune`   | cron | Retention prune (default 90 days).          |

## Reconciliation model (why it works)

A submission may fire notifications synchronously *or* asynchronously (some SMTP
plugins defer). We cannot decide "never attempted" at submission time. So:

1. At submission, classify each notification bound to the submission event:
   - inactive → `skipped` ("disabled") **now**
   - conditional logic false → `skipped` ("conditional logic") **now**
   - otherwise → **expected**: added to a transient set, no row yet
2. As real send results arrive (`gform_after_email` / `gform_send_email_failed`),
   write `sent`/`failed` and remove that notification from the expected set.
3. Two minutes later, `gfng_reconcile` fires: whatever remains in the expected
   set was never attempted → `failed` (silent failure, likely merge-tag/PHP
   error). This is the reconciliation the SMTP-log competitors cannot do.

The expected set lives in a transient keyed by entry id
(`gfng_expected_{entry_id}`, 15-min TTL).

## Security & hygiene

- Capability gate `gravityforms_edit_forms` on every admin surface and the
  Resend action.
- Resend is nonce-verified (`gfng_resend_{row_id}`) and goes through
  `check_admin_referer` + `wp_safe_redirect`.
- All `$_GET` reads are sanitised; all output escaped. Direct-DB queries use
  `$wpdb->prepare` with a fixed WHERE allow-list; table name derives from
  `$wpdb->prefix` (never user input).
- Webhook URL is validated `https://` on save (`validate_webhook`).
- Graceful degradation when GF is inactive: registration is skipped and an
  admin notice shows — zero fatals.
- Retention prune runs daily; uninstall drops the table and clears cron.

## Conventions

- Prefixes: functions/hooks/options `gfng_`, classes `GFNG_`, constants `GFNG_`.
- Ledger access is always through `GFNG_Ledger` static methods — never touch the
  table directly elsewhere.
- New failure sources should emit `gfng_notification_failed` so retry + alerts
  pick them up automatically, rather than calling those subsystems directly.
- Inline comments only where the logic is non-obvious (async reconciliation,
  dbDelta formatting, throttle window).

## Manual test plan

See [`TESTING.md`](TESTING.md) for the full walkthrough: simulated `wp_mail`
failure, conditional-logic skip, and disabled-notification skip, each verifying
the ledger row, alert, retry, and resend.
