# Manual Test Plan — Gravity Forms Notification Guard

Run against a WordPress 6.4+ site with Gravity Forms 2.7+ active and WP-Cron
working (or trigger cron manually with WP-CLI). Every scenario ends by checking
**Forms → Notification Guard → Ledger**.

## 0. Setup

1. Copy the plugin folder to `wp-content/plugins/gf-notification-guard/` and
   activate it. Confirm no PHP notices at `WP_DEBUG = true`.
2. Confirm the ledger table exists:
   `wp db query "SHOW TABLES LIKE '%gfng_ledger';"`
3. Create a form **"Contact"** with fields Name, Email, Message.
4. Go to **Forms → Notification Guard → Settings** and set:
   - Enable alerts ✔, Secondary alert email = an inbox on a *different* mail
     system from your form notifications.
   - (Optional) Webhook URL = a Slack incoming webhook (or https://webhook.site).
   - Enable retries ✔, Enable weekly report ✔, Retention = 90.
5. Submit one normal entry. Expect a **`sent`** ledger row (green badge),
   attempts 0, reason "Delivered to the mail server." This is the baseline.

---

## Scenario A — Simulated `wp_mail` failure (retry + resend)

**Goal:** a transport failure is logged, alerted, retried, and manually
resendable.

1. Force `wp_mail` to fail. Drop this in a must-use plugin
   (`wp-content/mu-plugins/gfng-fail.php`) or your theme's `functions.php`:

   ```php
   add_action( 'phpmailer_init', function () {
       throw new \PHPMailer\PHPMailer\Exception( 'Simulated SMTP failure' );
   } );
   ```

   (This makes `wp_mail()` return `false` and fire `wp_mail_failed`.)

2. Submit the Contact form.

3. **Verify ledger:** a **`failed`** row (red badge) for the admin notification,
   reason carrying the simulated error, attempts 1.

4. **Verify alert:** the secondary inbox receives
   `[Notification Guard] 1 lead notification failed on Contact`, and/or the
   webhook receives a JSON POST whose `text` names the form and lists the entry
   ID. Confirm the default payload contains **no** recipient PII — entry ID +
   form title only.

5. **Verify retry:** the row moves to **`retrying`** with reason
   "Retry 1 of 3 scheduled in ~5 minutes." Advance cron:
   `wp cron event run gfng_retry` (or wait). With the failure still forced it
   returns to `failed` with attempts incremented; after 3 attempts it stops
   retrying.

6. **Verify resend:** remove the mu-plugin from step 1. In the Ledger, hover the
   failed row → **Resend**. The row flips to **`sent`**, reason "Resent manually
   from the ledger," attempts +1. Confirm the email actually arrives.

---

## Scenario B — Conditional-logic skip (silent skip detection)

**Goal:** a notification whose conditional logic isn't met is recorded as an
intentional skip, not a failure.

1. Edit the Contact form's admin notification → **Enable conditional logic**:
   *Send this notification if Email is `vip@example.com`.*

2. Submit the form with a **different** email (e.g. `someone@example.com`).

3. **Verify ledger:** a **`skipped`** row (amber badge), reason
   "Skipped by conditional logic — its conditions were not met by this entry."
   No alert fires unless you enabled alerts-on-skip behaviour; no retry is
   scheduled (skips are intentional).

4. Submit again with `vip@example.com`. Expect a **`sent`** row — proving the
   conditional path still delivers.

---

## Scenario C — Disabled notification (expected-but-off detection)

**Goal:** an operator-disabled notification is surfaced, so "I turned it off by
accident" is visible.

1. Edit the Contact form's admin notification → toggle it **Inactive** (disabled).

2. Submit the form.

3. **Verify ledger:** a **`skipped`** row (amber badge), reason
   "Notification is disabled — no email was sent." This is the accidental-disable
   case Persona A described.

---

## Scenario D — Silent failure / never attempted (reconciliation)

**Goal:** an active notification that is expected but never attempted is caught
by the 2-minute reconciliation pass.

1. Simulate a swallowed send by short-circuiting GF's send for one notification:

   ```php
   add_filter( 'gform_pre_send_email', function ( $email ) {
       $email['abort_email'] = true; // GF skips the send silently.
       return $email;
   } );
   ```

2. Submit the form. No `sent`/`failed` row appears immediately (the send was
   aborted before `gform_after_email`).

3. Advance the reconcile event: `wp cron event run gfng_reconcile` (or wait ~2
   min for WP-Cron).

4. **Verify ledger:** a **`failed`** row, reason "A notification was expected for
   this entry but no send was ever attempted…". Confirm an alert fired for it.

5. Remove the filter from step 1.

---

## Scenario E — Dashboard, report, retention

1. **Dashboard:** open **Forms → Notification Guard → Dashboard**. The Contact
   card shows a delivery-rate %, a traffic-light dot (green healthy / amber has
   skips / red has failures), and sent/failed/skipped counts. "View ledger"
   deep-links filtered to that form.

2. **Weekly report:** run `wp cron event run gfng_weekly_report`. The report
   recipient (or admin email) receives an HTML summary with per-form sent/
   failed/skipped and a rate column. Switch License tier to **Agency**, set a
   logo URL + footer, re-run — confirm they appear.

3. **Retention:** set Retention to 1 day, run `wp cron event run gfng_daily_prune`,
   confirm rows older than 1 day are removed and recent rows remain.

---

## Scenario F — Graceful degradation & cleanup

1. Deactivate Gravity Forms. Confirm the admin notice "requires Gravity Forms
   2.7 or newer" shows and there are **no fatals**. Reactivate GF.

2. Confirm no conflict with an SMTP plugin: activate FluentSMTP / WP Mail SMTP /
   Gravity SMTP and re-run Scenario A step 5–6 — ledger and resend still work.

3. Delete the plugin from the Plugins screen. Confirm the ledger table is
   dropped (`SHOW TABLES LIKE '%gfng_ledger';` returns nothing) and the
   `gravityformsaddon_gf-notification-guard_settings` option is gone.

---

## Pass criteria

- [ ] A: failed row + alert + backoff retry + working manual resend
- [ ] B: conditional-logic skip recorded as `skipped`, delivers when met
- [ ] C: disabled notification recorded as `skipped` with the disabled reason
- [ ] D: never-attempted notification caught as `failed` by reconciliation
- [ ] E: dashboard cards, weekly report (+ white-label), retention prune
- [ ] F: no fatals without GF, no SMTP-plugin conflict, clean uninstall
- [ ] No PHP notices at `WP_DEBUG` throughout
