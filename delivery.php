<?php
// Also used during a Spice Shaker upgrade, when the old functions.php may still be loaded.

function campaignDeliveryQuery($sql, $params = [])
{
    global $db;
    $query = $db->query($sql, $params);
    // UserSpice catches most PDO exceptions. An empty result alone does not imply success.
    if ($query->error()) {
        throw new RuntimeException('Campaign database operation failed.');
    }
    return $query;
}

function campaignDeliveryCounts($campaignId)
{
    $stats = ['queued' => 0, 'sent' => 0, 'failed' => 0, 'suppressed' => 0, 'uncertain' => 0, 'total' => 0];
    $rows = campaignDeliveryQuery(
        'SELECT Status, COUNT(*) c FROM campaign_sends WHERE fkCampaignID = ? GROUP BY Status',
        [(int)$campaignId]
    )->results();
    foreach ($rows as $row) {
        $stats[$row->Status] = (int)$row->c;
        $stats['total'] += (int)$row->c;
    }
    return $stats;
}

function campaignDeliveryStatus($stats)
{
    if ($stats['uncertain']) {
        return 'uncertain';
    }
    if ($stats['queued']) {
        return $stats['sent'] || $stats['failed'] ? 'sending' : 'queued';
    }
    if ($stats['failed']) {
        return $stats['sent'] ? 'partial' : 'failed';
    }
    if ($stats['sent']) {
        return 'sent';
    }
    return $stats['suppressed'] ? 'suppressed' : 'draft';
}

/**
 * Serialize summaries against the parent row. Never hold a transaction over the mailer.
 * This also clears any queued opt-outs left by an older version or an interrupted request.
 */
function campaignReconcile($campaignId)
{
    global $db;
    $campaignId = (int)$campaignId;
    if ($db->inTransaction() || !$db->beginTransaction()) {
        throw new RuntimeException('Campaign reconciliation needs its own transaction.');
    }
    try {
        $parent = campaignDeliveryQuery('SELECT id FROM campaigns WHERE id = ? FOR UPDATE', [$campaignId]);
        if (!$parent->count()) {
            throw new RuntimeException('Campaign not found.');
        }
        $skipped = campaignDeliveryQuery(
            "UPDATE campaign_sends s JOIN campaign_suppression x ON x.Email = s.Email
             SET s.Status = 'suppressed', s.Error = NULL, s.SentAt = NULL
             WHERE s.fkCampaignID = ? AND s.Status = 'queued'",
            [$campaignId]
        )->count();
        $stats = campaignDeliveryCounts($campaignId);
        $status = campaignDeliveryStatus($stats);
        campaignDeliveryQuery(
            "UPDATE campaigns SET Status = ?, SentAt = CASE WHEN ? = 'sent' THEN
                (SELECT MAX(SentAt) FROM campaign_sends WHERE fkCampaignID = ? AND Status = 'sent')
             ELSE NULL END WHERE id = ?",
            [$status, $status, $campaignId, $campaignId]
        );
        if (!$db->commit()) {
            throw new RuntimeException('Could not confirm campaign reconciliation.');
        }
        return ['status' => $status, 'remaining' => $stats['queued'], 'suppressed' => $skipped];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
