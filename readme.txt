=== Gravity Forms Notification Guard ===
Contributors: nomaddeveloper
Author: Nomad Developer
Author URI: https://www.nomad-developer.co.uk/
Plugin URI: https://www.nomad-developer.co.uk/plugins/gravity-forms-notification-guard
Tags: gravity forms, notifications, email, leads, monitoring
Requires at least: 6.4
Tested up to: 6.5
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Know within minutes — not weeks — when a Gravity Forms lead didn't reach your inbox. Reconciles every entry against the emails that should have gone out.

== Description ==

SMTP plugins watch your email. Nothing watches your leads. Notification Guard
reconciles every Gravity Forms entry against the notifications that *should*
have fired — and tells you the moment one doesn't.

Unlike SMTP logs, it knows when an entry existed for which **no notification was
ever attempted** (a disabled notification, a conditional-logic misroute after a
form edit, or a merge-tag/PHP error that swallowed the send).

**Features**

* **Notification Ledger** — every attempt per entry: notification, recipient,
  status (sent / failed / skipped / retrying), plain-English reason, attempts.
* **Silent-Failure Detection** — reconciles each entry ~2 minutes after
  submission and flags notifications that were expected but never attempted.
* **Auto-Retry + One-Click Resend** — failed sends retried 3× with 5/30/120-min
  backoff; Resend any row from the ledger.
* **Independent Alerts** — email a secondary address and/or POST a
  Slack-compatible webhook when a lead's notification fails. Throttled and
  privacy-safe by default.
* **Weekly Lead Delivery Report** — per-form sent/failed/skipped summary;
  white-label logo + footer on the Agency tier.

Built on the official Gravity Forms Add-On Framework.

== Installation ==

1. Upload the `gf-notification-guard` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Go to **Forms → Notification Guard → Settings** and configure your
   independent alert channel (a secondary email on a different mail system,
   and/or a Slack webhook).

Requires Gravity Forms 2.7 or newer.

== Changelog ==

= 1.0.0 =
* Initial release: ledger, silent-failure detection, auto-retry + resend,
  independent alerts, weekly delivery report.
