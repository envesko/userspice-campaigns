<?php
/**
 * Email Campaigns - engine. Auto-loaded globally for the active plugin.
 *
 * Segments are described by a small assoc array and translated to SQL through a strict
 * whitelist (campaignSegmentSql). User input never reaches SQL as a string.
 */

require_once __DIR__ . '/delivery.php';

if (!function_exists('campaignsConfig')) {
    function campaignsConfig()
    {
        global $db;
        static $cfg = null;
        if ($cfg !== null) {
            return $cfg ?: null;
        }
        try {
            $q = $db->query('SELECT * FROM campaigns_config WHERE id = 1');
            $cfg = $q->count() ? $q->first() : false;
        } catch (Exception $e) {
            $cfg = false;
        }
        return $cfg ?: null;
    }
}

if (!function_exists('campaignSegmentSql')) {
    /**
     * Translate a segment array into a parameterised WHERE clause against `users`.
     * Allowed keys ONLY: permission (int), joined_before (date), joined_after (date),
     * active_only (bool), logged_in_only (bool). Anything else is ignored.
     *
     * Returns ['joins' => '', 'where' => '...', 'params' => [...]].
     */
    function campaignSegmentSql($segment)
    {
        $joins = '';
        $where = ['1=1'];
        $params = [];

        if (!is_array($segment)) {
            $segment = [];
        }

        if (!empty($segment['permission']) && (int)$segment['permission'] > 0) {
            // user must hold this permission via the matches table
            $joins .= ' INNER JOIN user_permission_matches upm ON upm.user_id = u.id ';
            $where[] = 'upm.permission_id = ?';
            $params[] = (int)$segment['permission'];
        }

        if (!empty($segment['joined_after']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $segment['joined_after'])) {
            $where[] = 'u.join_date >= ?';
            $params[] = $segment['joined_after'] . ' 00:00:00';
        }

        if (!empty($segment['joined_before']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $segment['joined_before'])) {
            $where[] = 'u.join_date <= ?';
            $params[] = $segment['joined_before'] . ' 23:59:59';
        }

        if (!empty($segment['active_only'])) {
            $where[] = 'u.active = 1';
        }

        if (!empty($segment['logged_in_only'])) {
            $where[] = 'u.logins > 0';
        }

        // Always require a non-empty email
        $where[] = "u.email IS NOT NULL AND u.email != ''";

        return ['joins' => $joins, 'where' => implode(' AND ', $where), 'params' => $params];
    }
}

if (!function_exists('campaignRecipients')) {
    /** Return distinct recipient rows (id, email, fname) for a segment, excluding suppressed emails. */
    function campaignRecipients($segment)
    {
        global $db;
        $s = campaignSegmentSql($segment);
        // UserSpice and plugin tables can inherit different collations on the same site.
        // Compare both sides as case-insensitive UTF-8 without changing the site's schema.
        $sql = "SELECT DISTINCT u.id, u.email, u.fname
                FROM users u {$s['joins']}
                WHERE {$s['where']}
                AND CONVERT(u.email USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    NOT IN (SELECT CONVERT(Email USING utf8mb4) FROM campaign_suppression)
                ORDER BY u.id ASC";
        try {
            return $db->query($sql, $s['params'])->results();
        } catch (Exception $e) {
            return [];
        }
    }
}

if (!function_exists('campaignRecipientCount')) {
    function campaignRecipientCount($segment)
    {
        return count(campaignRecipients($segment));
    }
}

if (!function_exists('campaignQueue')) {
    /** Add new recipients only, retaining every prior attempt even if Queue is clicked again. */
    function campaignQueue($campaignId)
    {
        global $db;
        $campaignId = (int)$campaignId;
        try {
            $campaign = campaignDeliveryQuery('SELECT SegmentJson FROM campaigns WHERE id = ?', [$campaignId])->first();
            if (!$campaign || $db->inTransaction()) {
                return false;
            }
            $segment = json_decode($campaign->SegmentJson ?? '[]', true);
            if (!is_array($segment)) {
                return false;
            }
            $recipients = campaignRecipients($segment);
            if ($db->error()) {
                return false;
            }
            $queued = 0;
            foreach ($recipients as $r) {
                // Check eligibility again on insert and let the unique key arbitrate concurrent queues.
                $queued += campaignDeliveryQuery(
                    "INSERT INTO campaign_sends (fkCampaignID, fkUserID, Email, Status)
                     SELECT c.id, ?, ?, 'queued' FROM campaigns c
                     WHERE c.id = ? AND NOT EXISTS (SELECT 1 FROM campaign_suppression WHERE Email = ?)
                     ON DUPLICATE KEY UPDATE fkCampaignID = fkCampaignID",
                    [(int)$r->id, $r->email, $campaignId, $r->email]
                )->count();
            }
            campaignReconcile($campaignId);
            return $queued;
        } catch (Throwable $e) {
            return false;
        }
    }
}

// The site URL used by UserSpice verification emails includes any subdirectory.
// A scheduler has no reliable browser host. Resolve it once per nonempty batch.
function campaignUnsubBase()
{
    $settings = campaignDeliveryQuery('SELECT verify_url FROM email LIMIT 1')->first();
    $url = trim((string)($settings->verify_url ?? ''));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $url)
        || strpbrk($url, '?#') !== false || parse_url($url, PHP_URL_USER) !== null) {
        throw new UnexpectedValueException('Configure an absolute site URL in UserSpice email settings.');
    }
    return rtrim($url, '/') . '/';
}

if (!function_exists('campaignUnsubUrl')) {
    function campaignUnsubUrl($email, $base = null)
    {
        $cfg = campaignsConfig();
        if (empty($cfg->Secret)) {
            throw new RuntimeException('Campaign settings unavailable.');
        }
        $token = hash_hmac('sha256', strtolower(trim($email)), $cfg->Secret);
        return ($base ?? campaignUnsubBase()) . 'usersc/plugins/campaigns/files/unsubscribe.php?e=' . urlencode($email) . '&t=' . $token;
    }
}

if (!function_exists('campaignVerifyUnsub')) {
    function campaignVerifyUnsub($email, $token)
    {
        $cfg = campaignsConfig();
        if (empty($cfg->Secret)) {
            return false;
        }
        $expected = hash_hmac('sha256', strtolower(trim($email)), $cfg->Secret);
        return hash_equals($expected, (string)$token);
    }
}

if (!function_exists('campaignSuppress')) {
    function campaignSuppress($email, $reason = 'unsubscribe')
    {
        $email = trim((string)$email);
        if ($email === '' || strlen($email) > 190) {
            return false;
        }
        try {
            // Persist the opt-out first. Even if cleanup fails, dispatch consults this table.
            campaignDeliveryQuery(
                'INSERT INTO campaign_suppression (Email, Reason, Created) VALUES (?, ?, NOW())
                 ON DUPLICATE KEY UPDATE id = id',
                [$email, substr((string)$reason, 0, 100)]
            );
            $parents = campaignDeliveryQuery(
                "SELECT DISTINCT fkCampaignID FROM campaign_sends WHERE Email = ? AND Status = 'queued'",
                [$email]
            )->results();
            foreach ($parents as $parent) {
                campaignReconcile($parent->fkCampaignID);
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/**
 * The conditional write is the dispatch boundary. An interrupted call might already have
 * reached the transport, so its durable state must not be eligible for a second attempt.
 */
function campaignDeliverRow($row, $subject, $body, $opts)
{
    $claim = campaignDeliveryQuery(
        "UPDATE campaign_sends s
         JOIN campaigns c ON c.id = s.fkCampaignID
         LEFT JOIN campaign_suppression x ON x.Email = s.Email
         SET s.Status = 'uncertain', s.Error = 'Delivery has not been confirmed', s.SentAt = NULL,
             c.Status = 'uncertain', c.SentAt = NULL
         WHERE s.id = ? AND s.fkCampaignID = ? AND s.Status = 'queued' AND x.id IS NULL",
        [$row->id, $row->fkCampaignID]
    );
    // A multi-table update can change both the send and the parent on the first claim.
    if (!$claim->count()) {
        return null;
    }
    try {
        $ok = email($row->Email, $subject, $body, $opts);
        if (!is_bool($ok)) {
            return 'uncertain';
        }
        $status = $ok ? 'sent' : 'failed';
        $saved = campaignDeliveryQuery(
            "UPDATE campaign_sends SET Status = ?, SentAt = ?, Error = ? WHERE id = ? AND Status = 'uncertain'",
            [$status, $ok ? date('Y-m-d H:i:s') : null, $ok ? null : 'Mailer returned failure', $row->id]
        );
        return $saved->count() === 1 ? $status : 'uncertain';
    } catch (Throwable $e) {
        return 'uncertain';
    }
}

if (!function_exists('campaignSendBatch')) {
    /** Counts are for this batch. Status and remaining include other workers and earlier batches. */
    function campaignSendBatch($campaignId, $limit = null)
    {
        global $db;
        $campaignId = (int)$campaignId;
        $result = [
            'sent' => 0, 'failed' => 0, 'suppressed' => 0, 'uncertain' => 0,
            'remaining' => null, 'status' => 'error', 'error' => null,
        ];
        try {
            $cfg = campaignsConfig();
            // A caller rollback after sending would erase the claim and permit a duplicate.
            if ($db->inTransaction() || !$cfg || empty($cfg->Secret) || !function_exists('email')) {
                throw new RuntimeException('Campaign sender unavailable.');
            }
            $campaign = campaignDeliveryQuery('SELECT * FROM campaigns WHERE id = ?', [$campaignId])->first();
            if (!$campaign) {
                throw new RuntimeException('Campaign not found.');
            }
            $limit = max(1, (int)($limit ?? $cfg->BatchSize));
            $rows = campaignDeliveryQuery(
                "SELECT * FROM campaign_sends WHERE fkCampaignID = ? AND Status = 'queued' ORDER BY id LIMIT " . $limit,
                [$campaignId]
            )->results();
            $base = $rows ? campaignUnsubBase() : null;
            $opts = [];
            if ($cfg->FromEmail) {
                $opts['email'] = $cfg->FromEmail;
            }
            if ($cfg->FromName) {
                $opts['name'] = $cfg->FromName;
            }
            foreach ($rows as $row) {
                $tokens = ['{{email}}' => $row->Email, '{{fname}}' => '', '{{lname}}' => '', '{{username}}' => ''];
                if (!empty($row->fkUserID)) {
                    $u = campaignDeliveryQuery('SELECT fname, lname, username FROM users WHERE id = ?', [(int)$row->fkUserID])->first();
                    if ($u) {
                        $tokens['{{fname}}'] = (string)$u->fname;
                        $tokens['{{lname}}'] = (string)$u->lname;
                        $tokens['{{username}}'] = (string)$u->username;
                    }
                }
                $esc = array_map(function ($v) {
                    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
                }, $tokens);
                $subject = strtr($campaign->Subject, $esc);
                $body = strtr((string)$campaign->Body, $esc);
                $body .= '<br><br><hr><small>If you no longer wish to receive these emails, '
                    . '<a href="' . htmlspecialchars(campaignUnsubUrl($row->Email, $base), ENT_QUOTES, 'UTF-8') . '">unsubscribe here</a>.</small>';

                $outcome = campaignDeliverRow($row, $subject, $body, $opts);
                if ($outcome !== null) {
                    ++$result[$outcome];
                }
                if ($outcome === 'uncertain') {
                    break; // Stop this batch if the transport or persistence outcome is unknown.
                }
            }
            $result = array_merge($result, campaignReconcile($campaignId));
        } catch (UnexpectedValueException $e) {
            $result['error'] = 'Check the site URL in UserSpice email settings before sending.';
        } catch (Throwable $e) {
            $result['error'] = 'Unable to complete the batch. Check campaign records before continuing.';
        }
        if (function_exists('logger')) {
            logger(0, 'Campaigns', "Campaign #{$campaignId} batch {$result['status']}, {$result['sent']} sent, {$result['failed']} failed, {$result['uncertain']} uncertain, {$result['suppressed']} suppressed");
        }
        return $result;
    }
}

if (!function_exists('campaignRateAllow')) {
    /**
     * Throttle a campaign action via the core RateLimit class. Reuses UserSpice's DB-backed limiter;
     * we inject our own action definitions into the global $rateLimits config (without editing core).
     * Returns true if allowed, false if the caller should back off.
     */
    function campaignRateAllow($action, $identifiers = [])
    {
        global $rateLimits, $abs_us_root, $us_url_root;
        if (!class_exists('RateLimit')) {
            return true; // limiter unavailable - fail open rather than block legitimate users
        }
        if (!isset($rateLimits)) {
            @require_once $abs_us_root . $us_url_root . 'users/includes/rate_limits.php';
        }
        if (!isset($rateLimits['campaign_unsub'])) {
            $rateLimits['campaign_unsub'] = ['ip_max' => 30, 'ip_window' => 3600, 'total_max' => 60, 'total_window' => 3600];
        }
        if (!isset($rateLimits['campaign_send'])) {
            $rateLimits['campaign_send'] = ['ip_max' => 200, 'ip_window' => 3600, 'total_max' => 300, 'total_window' => 3600];
        }
        try {
            $rl = new RateLimit();
            $ok = $rl->check($action, $identifiers);
            $rl->record($action, $identifiers, $ok);
            return $ok;
        } catch (Exception $e) {
            return true;
        }
    }
}

if (!function_exists('campaignStats')) {
    function campaignStats($campaignId)
    {
        try {
            return campaignDeliveryCounts($campaignId);
        } catch (Throwable $e) {
            return false;
        }
    }
}
