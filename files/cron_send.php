<?php
/**
 * Background batch sender. Point your scheduler at:
 *   https://yoursite.com/usersc/plugins/campaigns/files/cron_send.php
 *
 * Drains the queue for every campaign that still has queued recipients, one batch per run.
 * If the Cron Heartbeat plugin is installed, the run is gated by its IP allowlist and recorded.
 */
require_once dirname(__DIR__, 4) . '/users/init.php';

if (function_exists('cronGuard')) {
    cronGuard(['slug' => 'campaigns-send', 'admin_ok' => true]);
} else {
    // Fallback gate when Cron Heartbeat is not installed: master account in browser only.
    if (!isset($user) || !$user->isLoggedIn() || !hasPerm([2], $user->data()->id)) {
        http_response_code(403);
        exit('Forbidden - install the Cron Heartbeat plugin to allow scheduler access by IP.');
    }
}

// Recover interrupted summaries even if the final recipient was recorded before a crash.
$totals = ['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'uncertain' => 0];
$errors = 0;
try {
    $pending = campaignDeliveryQuery(
        "SELECT c.id FROM campaigns c
         WHERE c.Status IN ('queued', 'sending', 'uncertain')
            OR EXISTS (SELECT 1 FROM campaign_sends s WHERE s.fkCampaignID = c.id AND s.Status = 'queued')"
    )->results();
    foreach ($pending as $p) {
        $res = campaignSendBatch((int)$p->id);
        foreach ($totals as $key => $count) {
            $totals[$key] += $res[$key];
        }
        if ($res['error'] || in_array($res['status'], ['failed', 'partial', 'uncertain'], true) || $res['failed']) {
            ++$errors;
        }
    }
} catch (Throwable $e) {
    ++$errors;
}
$summary = "{$totals['sent']} sent, {$totals['failed']} failed, {$totals['suppressed']} suppressed, "
    . "{$totals['uncertain']} uncertain this run. {$errors} issue(s) require review.";
if (function_exists('cronBeat')) {
    cronBeat('campaigns-send', $errors ? 'fail' : 'ok', $summary);
}
if ($errors) {
    http_response_code(503);
}
echo "campaigns-send ran. {$summary}\n";
if ($errors && PHP_SAPI === 'cli') {
    exit(1);
}
