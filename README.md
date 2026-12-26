# Email Campaigns (UserSpice plugin)

Send segmented email campaigns to your users with per-recipient tracking and one-click
unsubscribe suppression. Uses UserSpice's core `email()` mailer, so it respects whatever
transport you have configured (PHPMailer/SMTP, Brevo, SendGrid, …).

## Changes in 1.0.1 (beta)

- Audience selection works when UserSpice and the plugin use different MySQL email collations.
- Unsubscribing cancels pending mail. Each worker checks suppression again
  before handing a message to the mailer.
- Scheduled and manual workers claim recipients individually to prevent duplicate sends.
- Delivery summaries distinguish suppressed, partial, failed and uncertain outcomes.
  Unconfirmed attempts require review before another send.

[Pause sending before upgrading from 1.0.0](#upgrading-from-100).

## Install
1. Copy this folder to `usersc/plugins/campaigns/`.
2. Admin → Plugin Manager → activate **Email Campaigns**.
3. Configure a From name/email and batch size on the config page.
4. Set the verification URL in UserSpice email settings to the site's public
   HTTP or HTTPS root, including any subdirectory. Scheduled and manual sends
   use this URL for unsubscribe links. Missing or invalid URLs leave mail queued.

## Use
On the plugin's config page:
- **New campaign** - name, subject, HTML body, and a **segment** built from safe, whitelisted
  criteria (permission level, join date, active, has-logged-in). No raw SQL is ever accepted.
- **Queue** - builds the recipient list (skips suppressed/unsubscribed + dupes).
- **Send batch** - sends up to your batch size per click, or point a scheduler at
  `files/cron_send.php` to drain the queue automatically (gated by Cron Heartbeat if installed).

Every email gets an unsubscribe link (`files/unsubscribe.php`). Both this link and manual
suppression cancel queued messages across campaigns. A message already being handed to
the mailer can still arrive. The sender checks suppression again when claiming each message.
If the site cannot confirm an opt-out, try the same link again.

## Upgrading from 1.0.0

Pause scheduled sends and let active batches finish before replacing files. Older workers
do not claim messages. Use the UserSpice updater or activate the updated plugin to run
migration 00001. It cancels queued opt-outs and recalculates campaign summaries from the
send log without sending mail or changing the schema. If one campaign fails, the
update continues with the others and leaves the migration pending for a retry. Review any old, interrupted batches against mail records before resuming.
Version 1.0.0 may have left an accepted message marked queued.

## Reading delivery results

- A queued message is eligible for one send attempt. Clicking Queue again adds new
  recipients only. Suppressed, failed and unconfirmed messages stay out of the queue.
- Sent means the configured mailer returned true. It does not prove inbox delivery.
  Failed means the mailer returned false. Partial means some messages succeeded and
  some failed across batches. A fully opted-out campaign is marked suppressed.
- Uncertain means a handoff is in progress or the site could not confirm its outcome.
  This can happen if a worker stops, the mailer throws or the result cannot be saved.
  No automatic retry occurs. Deleting a campaign with unconfirmed attempts is blocked.

If uncertain remains after all workers have stopped, compare the affected
`campaign_sends` rows with the provider or SMTP log. Preserve the record if the evidence
is inconclusive. Have the site maintainer reconcile only confirmed outcomes under the
site's data-change controls. Never reset an unconfirmed attempt to queued. The next
scheduler run recalculates the campaign summary. No provider lookup is built in.

Cron reports one combined result per run. Failed or unconfirmed outcomes and processing
errors produce a failed heartbeat, HTTP 503 or a nonzero CLI exit. Subsequent runs can
continue with other queued recipients.

**Personalization:** use `{{fname}}` `{{lname}}` `{{username}}` `{{email}}` in the subject or body -
each is substituted (HTML-escaped) per recipient at send time.

**Abuse controls:** the public unsubscribe endpoint and the manual "Send batch" action are both
rate-limited via the core `RateLimit` class. The first send of a batch shows a confirm with the
recipient count.

## Local regression test

Use PHP CLI with PDO MySQL and `proc_open`, a disposable loopback MySQL server
on a nonstandard port, and a UserSpice source tree. Set `US_TEST_SOURCE` to
the directory containing `users/`, and set `US_TEST_PORT`, `US_TEST_USER` and
`US_TEST_PASSWORD` for a test account permitted to create and drop `us_plugin_test_*`
schemas and run triggers. Run `php .github/tests/delivery.php`. The test uses
the framework database class, a temporary site and a simulated mailer. It cleans
up the schema and site without loading your site's `init.php` or sending email.

## Tables
`campaigns`, `campaign_sends` (per-recipient status), `campaign_suppression`, `campaigns_config`.
Deactivation preserves these four tables, including send history and the suppression list.
Deleting the plugin drops all four. Back up the tables before an upgrade.

## Integrations
- **Cron Heartbeat** - `files/cron_send.php` records a heartbeat each run.
- Email transport - any plugin that overrides the core `email()` function (Brevo, SendGrid).

---

© 2026 **Envesko** - released under the MIT License (see `LICENSE`). Author, maintainer, and code owner: Envesko.
