# Email Campaigns - AI instructions

Segmented bulk email for UserSpice with per-recipient tracking, suppression, and a safe whitelist
segment builder. Sends through core `email()` (so it respects Brevo/SendGrid/SMTP overrides).

## Public functions (functions.php, auto-loaded when active)
- `campaignSegmentSql($segment)` - translates a whitelisted segment array to a bound WHERE clause.
  Allowed keys ONLY: `permission`, `joined_after`, `joined_before`, `active_only`, `logged_in_only`.
- `campaignRecipients($segment)` / `campaignRecipientCount($segment)` - recipients minus suppressed.
- `campaignQueue($campaignId)` - returns the number newly queued, or false on error.
- `campaignSendBatch($campaignId, $limit=null)` - send a batch via `email()`; personalizes
  `{{fname}}/{{lname}}/{{username}}/{{email}}` (HTML-escaped). Returns batch counts for
  sent, failed, suppressed and uncertain, plus campaign status, remaining and error.
  A failed operation can leave remaining unknown (null). Check error before reporting success.
- Run queue and send helpers outside caller transactions. A durable, conditional claim
  must commit before handing mail to the transport. Only queued recipients can be claimed.
  Never retry an uncertain attempt automatically. See the README for reconciliation.
- `campaignSuppress($email, $reason)` · `campaignUnsubUrl($email)` / `campaignVerifyUnsub($email,$token)`
  (HMAC-signed) · `campaignStats($id)` · `campaignRateAllow($action, $ids)` (core RateLimit wrapper).

## Tables
`campaigns` (Name, Subject, Body, SegmentJson, Status) · `campaign_sends` (per-recipient status) ·
`campaign_suppression` (unsubscribed) · `campaigns_config` (FromEmail, FromName, BatchSize, Secret).

## Lifecycle files
install/activate/uninstall (retain data)/delete (drop tables)/migrate/configure. Public unsubscribe
page `files/unsubscribe.php` (themed, HMAC + rate-limited). Check the boolean suppression
result before reporting success. `campaignStats` returns false if counts are unavailable.
Migration 00001 uses `delivery.php` to reconcile old summaries without dispatching.
Optional background sender
`files/cron_send.php` (integrates with Cron Heartbeat).

## Key conventions
NEVER accept raw SQL from the UI - segments are whitelist-only. Unsubscribe is HMAC-signed +
rate-limited. Suppression is always excluded from sends. `email()` requires a configured mailer.
Dashboard widget at `usersc/widgets/campaigns`.
