# Gravity Forms Notification Guard

> Know within minutes — not weeks — when a Gravity Forms lead didn't reach your inbox.

**SMTP plugins watch your email. Nothing watches your leads.** Notification Guard
reconciles every Gravity Forms entry against the notifications that *should* have
fired — and tells you the moment one doesn't.

Unlike SMTP logs, it knows when an entry existed for which **no notification was
ever attempted** — a disabled notification, a conditional-logic misroute after a
form edit, or a merge-tag / PHP error that silently swallowed the send.

<p>
  <img alt="Version" src="https://img.shields.io/badge/version-1.0.0-0F172A">
  <img alt="WordPress" src="https://img.shields.io/badge/WordPress-6.4%2B-21759B">
  <img alt="Gravity Forms" src="https://img.shields.io/badge/Gravity%20Forms-2.7%2B-F15A2B">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.0%2B-777BB4">
  <img alt="License" src="https://img.shields.io/badge/license-GPL--2.0--or--later-10B981">
</p>

---

## Why it exists

Gravity Forms notifications fail **silently**. `wp_mail()` / SMTP failures,
misconfigured conditional logic, merge-tag errors, an accidentally disabled
notification, deliverability blocks — none of them raise an alarm. SMTP plugins
log the *email transport*; none of them know an entry existed for which no
notification was ever *attempted*. Businesses usually discover lost leads weeks
later, by accident.

Notification Guard closes that gap with entry↔notification **reconciliation**:
was a send even attempted, and if so, did it succeed?

## Features

| Feature | What it does |
|---|---|
| **Notification Ledger** | Logs every attempt per entry — notification, recipient, status (`sent` / `failed` / `skipped` / `retrying`), a plain-English reason, and attempt count — in a custom, indexed database table. |
| **Silent-Failure Detection** | Snapshots the notifications that *should* fire on submission, then reconciles ~2 minutes later and flags any that were **expected but never attempted**. |
| **Auto-Retry + One-Click Resend** | Failed sends are retried automatically (3 attempts, 5 / 30 / 120-minute backoff via WP-Cron). Resend any row straight from the ledger. |
| **Independent Alerts** | On failure, alerts a **secondary email** and/or a **Slack-compatible webhook** — a channel separate from the mail system that may be failing. Throttled (1 / form / 15 min) and privacy-safe by default. |
| **Weekly Lead Delivery Report** | A per-form HTML summary (entries sent / failed / skipped, delivery rate) emailed each Monday. Agency tier adds a white-label logo and footer. |

## Admin UI

Under **Forms → Notification Guard**:

- **Dashboard** — per-form health cards with a 7-day delivery rate and a
  traffic-light badge (green sent · amber skipped · red failed).
- **Ledger** — a filterable `WP_List_Table` (by form, status, date), recipient
  search, and a Resend row action.
- **Settings** — global options (alert channels, retention, report schedule)
  plus per-form overrides via the Gravity Forms form-settings tab.

## Requirements

- WordPress **6.4+**
- PHP **8.0+**
- Gravity Forms **2.7+**

## Installation

1. Copy this repository into `wp-content/plugins/gf-notification-guard/`
   (or upload a zip of it via **Plugins → Add New → Upload Plugin**).
2. Activate **Gravity Forms Notification Guard** from the Plugins screen.
3. Go to **Forms → Notification Guard → Settings** and configure your
   independent alert channel — a secondary email on a *different* mail system
   from your form notifications, and/or a Slack incoming webhook.

## How reconciliation works

A submission may fire notifications synchronously *or* asynchronously (some SMTP
plugins defer sends), so "never attempted" can't be decided at submission time:

1. **At submission** — each notification bound to the submission event is
   classified: disabled → `skipped` now; conditional logic not met → `skipped`
   now; otherwise **expected** (tracked in a transient, no row yet).
2. **As real results arrive** (`gform_after_email`) — write `sent` / `failed`
   and drop the notification from the expected set.
3. **Two minutes later** (`gfng_reconcile` cron) — anything still expected was
   never attempted → `failed` (a silent failure). This is the reconciliation the
   SMTP-log competitors can't do.

## Architecture

```
gf-notification-guard.php     Bootstrap: GFAddOn registration, activation,
                              graceful degradation when Gravity Forms is inactive
includes/
  class-gfng-addon.php        GFAddOn: settings, per-form tab, admin UI, boot
  class-gfng-ledger.php       {prefix}gfng_ledger schema, CRUD, stats, prune
  class-gfng-capture.php      Snapshot → attempt recording → reconciliation
  class-gfng-retry.php        WP-Cron backoff retries + manual resend
  class-gfng-alerts.php       Independent alerts (email + webhook), throttled
  class-gfng-report.php       Weekly HTML report + daily retention prune
  class-gfng-ledger-table.php WP_List_Table for the Ledger tab
uninstall.php                 Drop table, delete options, clear cron
```

Built on the official **Gravity Forms Add-On Framework** (`GFAddOn`), so
settings, logging and uninstall behave like a native GF add-on. Text domain
`gf-notification-guard`; coded to the PHPCS `WordPress-Extra` standard
(`phpcs.xml.dist`).

## Security & privacy

- Capability gate `gravityforms_edit_forms` on every admin surface and the
  Resend action; nonces on all actions.
- Input sanitised, output escaped; direct DB access uses `$wpdb->prepare` with a
  fixed column allow-list.
- Webhook URL validated as `https://`; the default webhook payload contains only
  the entry ID and form title — no recipient PII unless you opt in.
- Ledger retention (default 90 days) with a daily auto-prune; full cleanup on
  uninstall.

## Testing

See [`TESTING.md`](TESTING.md) for the manual test plan: simulated `wp_mail`
failure (retry + resend), conditional-logic skip, disabled notification,
silent-failure reconciliation, dashboard / report / retention, and graceful
degradation + clean uninstall.

## Pricing

One-off purchase (no subscription):

| Tier | Price | Includes |
|---|---|---|
| **Single Site** | £29 | All features, 1 site, 12 months of updates |
| **Agency** | £79 | Unlimited sites, white-label weekly report, priority support |

## License

GPL-2.0-or-later. See [license](https://www.gnu.org/licenses/gpl-2.0.html).

---

By [Nomad Developer](https://www.nomad-developer.co.uk/).
