# Verification guide

## Automated checks

GitHub Actions checks PHP syntax and standalone notification lifecycle regressions on supported PHP versions:

```bash
php tests/notification-lifecycle-test.php
```

## Staging procedure (Gravity Forms required)

Use a disposable WordPress site with a licensed Gravity Forms 2.7-compatible and current release, fake submissions and a mail catcher or sandbox transport. Never use real client recipients.

1. Submit a form with two active notifications sharing a recipient. Confirm each has exactly one correct ledger row.
2. Force a transport failure; verify one failed row and one retry chain. Retry once with a successful transport; the original row should update, with no extra chains.
3. Verify a manual successful resend suppresses any stale scheduled retry. Verify missing send results are not counted as successes.
4. Verify a disabled notification, a false conditional rule, an explicitly aborted notification and spam entries are not automatically resent.
5. Test background notifications: delay the worker past the two-minute check, then process it. Ensure no premature retry. A background result that remains uncertain after the grace period should be recorded for review without automatic resend.
6. Test two different forms, disabled monitoring, multiple recipients, and both background and synchronous notification modes.
7. Verify independent alerts with a test email/webhook only. Confirm that mail-transport acceptance is not described as confirmed inbox delivery.
8. Run the scheduled reconciliation and retry events before and after simulated delays. Check that each entry's ledger state matches the observed outcome.

The automated suite uses stubs. These integration checks require the real paid plugin and a sandbox mail transport; do not consider them automatically passed.
