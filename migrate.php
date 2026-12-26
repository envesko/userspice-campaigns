<?php
// Numbered migrations, applied after a Spice Shaker update (and on activation).
// Add future schema changes as uniquely-numbered blocks (oldest at top); applied state is
// tracked in us_plugins.updates so each runs once. Wrapped in the master_account check for security.

include 'plugin_info.php';
if (in_array($user->data()->id, $master_account) && pluginActive($plugin_name, true)) {
    $count = 0;
    $db = DB::getInstance();

    $checkQ = $db->query('SELECT id, updates FROM us_plugins WHERE plugin = ?', [$plugin_name]);
    if ($checkQ->count() > 0) {
        $check = $checkQ->first();
        $existing = ($check->updates == '') ? [] : json_decode($check->updates, true);
        if (!is_array($existing)) {
            usError('Campaign migration history is unreadable. Check plugin updates before continuing.');
            return;
        }

        // 1.0.0 marked fully failed batches sent and could leave opted-out recipients queued.
        // No mail is sent here. Each summary is safe to repeat after an interruption.
        if (!in_array('00001', $existing, true)) {
            require_once __DIR__ . '/delivery.php';
            try {
                $campaignIds = campaignDeliveryQuery('SELECT id FROM campaigns ORDER BY id')->results();
            } catch (Throwable $e) {
                usError('Campaign history could not be read. Retry the plugin update.');
                return;
            }
            $campaignFailures = 0;
            foreach ($campaignIds as $campaignRow) {
                try {
                    campaignReconcile($campaignRow->id);
                } catch (Throwable $e) {
                    // Each campaign has its own transaction. Keep processing independent rows.
                    ++$campaignFailures;
                }
            }
            if ($campaignFailures > 0) {
                usError('Some campaign histories could not be reconciled. Retry the plugin update.');
                logger($user->data()->id, 'Migrations', "Campaigns migration 00001 incomplete for $campaignFailures campaign(s)");
                return;
            }
            $existing[] = '00001';
            $count++;
        }

        $new = json_encode($existing);
        $db->update('us_plugins', $check->id, ['updates' => $new, 'last_check' => date('Y-m-d H:i:s')]);
        if (!$db->error()) {
            logger($user->data()->id, 'Migrations', "$count migration(s) triggered for $plugin_name");
        } else {
            logger($user->data()->id, 'USPlugins', 'Failed to save updates, Error: ' . $db->errorString());
        }
    }
}
