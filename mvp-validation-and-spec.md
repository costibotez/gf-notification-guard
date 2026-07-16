# Gravity Forms Notification Guard — MVP Validation & Spec
*Nomad Developer Rapid Idea → MVP Workflow v1 · Express run · 16 July 2026*

---

## Prompt #1 Output — Product Strategist

**Idea restated:** A Gravity Forms add-on that watches every form entry, verifies the notifications that *should* have fired actually did, retries failures automatically, and alerts the site owner through an independent channel when a lead exists but no email went out.

**Core problem:** Gravity Forms notifications fail silently. Causes include wp_mail()/SMTP failures, misconfigured conditional logic on notifications, merge-tag errors, accidentally disabled notifications, and deliverability blocks. SMTP plugins log the *email transport* — none of them know an entry existed for which no notification was ever *attempted*. Businesses typically discover lost leads weeks later, by accident.

**ICP:** Ops-minded site admins and small agencies running lead-generation WordPress sites on Gravity Forms (contact, quote, booking enquiry forms). Not developers — the person who answers the leads. Secondary: freelancers/agencies managing client sites under care plans who need proof that "all leads were delivered." Same buyer who purchased Smart Spam Cleaner.

---

## Prompt #2 Output — Customer Personas ⚠️ SYNTHETIC — simulated feedback, not real customer data

**Persona A — Sarah, marketing manager, UK home-improvement firm (12 staff).**
"Last quarter we found 9 quote requests that never reached the sales inbox — conditional logic was routing them nowhere after a form edit. I'd pay for this the day I found that out. I need the alert to go somewhere *other* than the email system that's failing."

**Persona B — Dan, freelance WP developer, 20 care-plan clients.**
"Clients blame me when 'the form stopped working.' A monthly 'all 47 leads delivered' report I can forward is worth more to me than the retry feature. One-off pricing per site matters — subscriptions don't fit care-plan margins."

**Persona C — Alina, ops lead at a 6-person agency.**
"We already run FluentSMTP. What I can't see is whether Gravity Forms even *tried* to send. If this shows 'entry #341: admin notification skipped — conditional logic' I'm sold. If it's just another mail log, no."

**Top 3 insights:**
1. The differentiator is **entry↔notification reconciliation** (was a send even attempted?), not mail logging — never position it as an SMTP/logging tool.
2. Alerts must travel on an **independent channel** (secondary address, webhook) — alerting through the failing pipe is useless.
3. The **delivery report is a trust artifact** agencies forward to clients — it sells the plugin twice.

---

## Prompt #3 Output — UI/UX Product Manager

**Frontend promise:** "Know within minutes — not weeks — when a lead didn't reach your inbox."

**Primary persona:** Sarah (in-house ops/marketing admin).

**Top 3 user flows:**
1. **Install → instant baseline:** activate → plugin scans all forms → health dashboard shows each form's notification status and last-7-days delivery rate.
2. **Failure → alert → fix:** entry arrives, notification fails or is silently skipped → alert fires to independent channel → admin opens entry, sees the reason in plain English, clicks **Resend**.
3. **Weekly report:** every Monday, a Lead Delivery Report (per form: entries, sent, failed, skipped, resends) lands in the admin's inbox; agencies forward it to clients.

**Core features (MVP):**

| # | Feature | Description |
|---|---------|-------------|
| 1 | Notification Ledger | Logs every notification attempt per entry: notification name, recipient, status (sent / failed / skipped), reason, timestamp. Custom DB table. |
| 2 | Silent-Failure Detection | After each submission, reconciles entry against the form's active notifications; flags "expected but never attempted" (conditional logic, disabled notification, merge-tag/PHP error). |
| 3 | Auto-Retry + One-Click Resend | Failed wp_mail sends retried (3 attempts, backoff via WP-Cron); manual Resend button on any ledger row. |
| 4 | Independent Alerts | On failure/skip: alert to a secondary email address and/or webhook URL (Slack-compatible). Throttled to avoid storms. |
| 5 | Weekly Lead Delivery Report | Scheduled per-form summary email; white-label-friendly (agency can set logo/footer). |

Out of scope for v1: deliverability/DNS checks, multi-site network dashboard, SMS alerts, historical backfill beyond activation date.

---

## Prompt #3B Output — Pricing Strategist

**Model:** One-off purchase (house style, differentiates against the subscription-fatigued GF add-on market — Entry Automation is $129/yr, WP Mail SMTP Pro $49+/yr).

| Tier | Price | Includes | Segment |
|------|-------|----------|---------|
| Single Site | **£29** | All features, 1 site, updates 12 months | In-house admins |
| Agency | **£79** | Unlimited sites, white-label weekly report, priority email support | Freelancers & agencies with care plans |

**Landing-page conversion goal:** direct purchase (Stripe Buy Now), consistent with existing plugin pages. Secondary CTA: newsletter for a free "GF Notification Health Checklist" (lead magnet, reuses idea #6 content).

---

## Prompt #4 Output — Creative Director

Matches nomad-developer.co.uk plugin-page identity; plugin admin UI is deliberately WP-native.

- **Palette:** Primary `#0F172A` (slate ink), Secondary `#10B981` (delivery-green for "sent", with `#EF4444` reserved for failures), Neutral `#F8FAFC`.
- **Typography:** site defaults (Inter-style sans for headings and body); admin UI inherits WP admin styles.
- **Vibe keywords:** vigilant, operational, trustworthy.

---

## Prompt #5 Output — Market & Competitive Research (web-verified, July 2026)

| Competitor | URL | Positioning | Their gap vs us | Pricing |
|------------|-----|-------------|-----------------|---------|
| Gravity SMTP | gravityforms.com (bundled with GF licenses) | Official SMTP/transport layer; email log + activity digest (v2.0) | Logs transport only; no concept of an entry whose notification was never attempted; no conditional-logic/skip detection | Included with GF license |
| FluentSMTP | fluentsmtp.com | Free SMTP router with logs + resend | Generic wp_mail — no GF entry linkage, no reconciliation | Free |
| WP Mail SMTP Pro | wpmailsmtp.com | Market-leader SMTP with logs, resend, weekly summary | Same: transport-level, not GF-aware | from ~$49/yr |
| WP Mail Logging | wordpress.org | Free mail log | Log only; no alerts, retry, or GF context | Free |
| ForGravity Entry Automation | forgravity.com | Scheduled export/delete automation for GF | Automation, not failure monitoring | $129–$299/yr |

**Market signals & trends:**
1. "Gravity Forms not sending email" is one of the highest-volume GF support topics (official docs page, community threads, multiple vendor SEO posts targeting it) — persistent, searchable pain.
2. Gmail/Yahoo sender requirements (SPF/DKIM/DMARC enforcement) have raised deliverability anxiety since 2024 — silent failure is more common, not less.
3. GF ecosystem is subscription-heavy; one-off £29 is a deliberate wedge for single-site buyers priced out of $129/yr tools.

**Positioning line:** *"SMTP plugins watch your email. Nothing watches your leads. Notification Guard reconciles every entry against the emails that should have gone out — and tells you the moment one doesn't."*

---

## Prompt #6 Output — Visual Research

No competitor screenshots supplied — direction derived from Phases 4–5: WP-native admin tables (WP_List_Table), traffic-light status badges (green sent / amber skipped / red failed), plain-English failure reasons, single health-score card per form. Sales page follows existing nomad-developer.co.uk plugin card + detail-page pattern.

---

## Prompt #7B Output — Plugin Development Brief (WP plugin adaptation)

**1. Product:** Gravity Forms Notification Guard v1.0 — GF add-on, single plugin file structure per WP standards.

**2. Requirements:** WP 6.4+, PHP 8.0+, Gravity Forms 2.7+. Built on the official **GF Add-On Framework** (`GFAddOn`), so settings, logging and uninstall behave like native GF add-ons.

**3. Architecture:**
- **Custom table** `{prefix}gfng_ledger`: `id, entry_id, form_id, notification_id, notification_name, recipient, status ENUM(sent|failed|skipped|retrying), reason TEXT, attempts TINYINT, created_at, updated_at`. Indexed on `entry_id`, `form_id`, `status`, `created_at`.
- **Capture hooks:** `gform_after_submission` (snapshot expected notifications + evaluate conditional logic), `gform_pre_send_email` (mark attempted), `wp_mail_failed` (mark failed + reason), `gform_send_email_failed` (GF-level failure). Reconciliation pass runs 2 min post-submission via a scheduled single event to catch async sends.
- **Retry engine:** WP-Cron single events, max 3 attempts, backoff 5/30/120 min; stores last error per attempt.
- **Alerts:** `gfng_alert` action → email channel (secondary address) + webhook channel (JSON POST, Slack-compatible payload). Throttle: max 1 alert per form per 15 min, batched.
- **Weekly report:** WP-Cron weekly event; HTML email built from ledger aggregates; agency tier unlocks logo/footer fields.
- **Admin UI:** top-level under Forms → "Notification Guard": Dashboard (per-form health cards), Ledger (WP_List_Table, filterable by form/status/date, Resend row action), Settings (global + per-form overrides via GF form settings tab).
- **Data hygiene:** ledger retention setting (default 90 days, auto-prune); full cleanup on uninstall (respect GF add-on uninstall convention).

**4. Security:** capability `gravityforms_edit_forms` gate; nonces on all actions; sanitised webhook URL; no PII in webhook payload beyond entry ID + form title (privacy-safe default, toggle for detail).

**5. Licensing/updates:** reuse the update/licence mechanism from Smart Spam Cleaner (same delivery pipeline, Stripe checkout, zip delivery).

**6. Quality bar:** no jQuery beyond WP admin defaults; all strings translatable (`gf-notification-guard` text domain); PHPCS WordPress standard; degrade gracefully if GF inactive (admin notice, no fatals).

**7. SEO (sales page, existing Next.js site):** target queries "gravity forms not sending email", "gravity forms notification failed", "gravity forms lost leads"; per-route metadata + OG image; FAQ schema on the FAQ section.

---

## Phase 9 — Validation plan (do this before writing code)

Phase 2 feedback above is **synthetic**. Cheapest real test:
1. Publish the sales page (copy provided) with a live £29 Stripe link *or* a "get notified at launch" capture — a pre-order beats a waitlist signal.
2. Write one SEO/support-intent blog post: "Gravity Forms not sending emails? How to find the leads you already lost" → CTA to the plugin. This query has proven, durable volume.
3. Post in r/Wordpress + GF community answering notification-failure threads with the checklist lead magnet.
4. Judge by real conversions in 3–4 weeks, not by the personas above.
