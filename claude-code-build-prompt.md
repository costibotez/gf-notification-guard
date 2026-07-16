# Build Brief: Gravity Forms Notification Guard v1.0
*(Template 8B, adapted for a WordPress plugin build target)*

**Role:** You are an Expert WordPress Plugin Engineer. Transform the brief below into a production-quality Gravity Forms add-on. Build the best possible version, not the minimum literal implementation.

## Stack (fixed — do not substitute)
- WordPress plugin, PHP 8.0+, WP 6.4+, Gravity Forms 2.7+
- Official Gravity Forms Add-On Framework (`GFAddOn`) for settings, per-form settings tab, logging, uninstall
- Custom DB table via `dbDelta`; WP-Cron for retries and weekly reports
- Vanilla JS + WP admin styles only (no frontend framework, no jQuery beyond WP defaults)
- Text domain: `gf-notification-guard`; all strings translatable
- PHPCS WordPress-Extra standard

## Scope
Functional MVP — the 5 core features below, fully working. No deliverability/DNS checks, no multisite dashboard, no SMS.

## Core features
1. **Notification Ledger** — log every notification attempt per entry (notification name, recipient, status sent/failed/skipped/retrying, plain-English reason, attempts, timestamps) in `{prefix}gfng_ledger`, indexed on entry_id, form_id, status, created_at.
2. **Silent-Failure Detection** — on `gform_after_submission`, snapshot the form's active notifications and evaluate their conditional logic; schedule a reconciliation single event ~2 min later; flag notifications that were expected but never attempted, with the reason (conditional logic skipped / notification disabled / error).
3. **Auto-Retry + Resend** — hook `wp_mail_failed` and `gform_send_email_failed`; retry failed sends max 3 times with 5/30/120-minute backoff via WP-Cron; "Resend" row action in the ledger.
4. **Independent Alerts** — on failure/skip, fire `gfng_alert`: email to a configurable secondary address and/or webhook (Slack-compatible JSON POST). Throttle: max 1 batched alert per form per 15 minutes. Privacy-safe payload by default (entry ID + form title only).
5. **Weekly Lead Delivery Report** — weekly cron; HTML email summarising per form: entries, sent, failed, skipped, resends; optional white-label logo/footer fields (Agency tier).

## Admin UI
Submenu under Forms → "Notification Guard":
- **Dashboard:** per-form health cards (last-7-days delivery rate, traffic-light badge: green sent / amber skipped / red failed).
- **Ledger:** `WP_List_Table`, filterable by form/status/date, Resend row action.
- **Settings:** global (alert channels, retention, report schedule) + per-form overrides via GF form settings tab.

## Security & hygiene
- Capability gate `gravityforms_edit_forms`; nonces on every action; sanitise/escape everything; validated webhook URL.
- Ledger retention setting (default 90 days) with daily auto-prune.
- Graceful degradation if Gravity Forms is inactive (admin notice, zero fatals).
- Full cleanup on uninstall per GF add-on conventions.

## Quality bar
- Empty, loading, and error states in all admin views.
- No PHP notices at WP_DEBUG; works with any SMTP plugin present (FluentSMTP, WP Mail SMTP, Gravity SMTP) without conflict.
- Inline comments only where logic is non-obvious.

## Working instructions
1. Initialize git; commit per logical unit with clear messages.
2. Write a CLAUDE.md at repo root: architecture decisions, hook map, DB schema, conventions.
3. Scaffold: main plugin file + `includes/` (class-gfng-addon.php, class-gfng-ledger.php, class-gfng-capture.php, class-gfng-retry.php, class-gfng-alerts.php, class-gfng-report.php, class-gfng-ledger-table.php) + `uninstall.php`.
4. Provide a manual test plan: simulate wp_mail failure (filter returning WP_Error), conditional-logic skip, and disabled notification; verify ledger rows, alert, retry, resend.
5. End with a file-tree summary.

## Design direction (admin UI)
WP-native. Status colours: sent `#10B981`, skipped `#F59E0B`, failed `#EF4444`. Vibe: vigilant, operational, trustworthy.

## Full context
See `mvp-validation-and-spec.md` in this folder — Prompt #7B contains the authoritative architecture spec; Prompt #3 the feature table; Prompt #3B pricing (Single Site £29 / Agency £79, licence + update mechanism reused from Smart Spam Cleaner).
