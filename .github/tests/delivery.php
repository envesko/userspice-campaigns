<?php
// CLI only. bootstrap.php supplies a disposable schema and the real UserSpice DB class.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/bootstrap.php';
require $source . '/users/classes/Input.php';

class Token {
    public static function check($token) { return $token === 'fixture'; }
}
class Redirect {
    public static function to($url) { exit(0); }
}

// Workers share the fixture schema but use independent database connections.
function runSender($id, $mode = 'manual')
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', (string) $id, $mode], [1 => ['pipe', 'w']], $pipes);
    if (!$process) {
        throw new RuntimeException('Could not start a sender');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
}

function expectCron($sent, $failed, $overlap = 0)
{
    [$exit, $output] = runSender($overlap, 'cron');
    $status = $failed ? 'fail' : 'ok';
    $http = $failed ? 503 : 200;
    check($exit === ($failed ? 1 : 0) && strpos($output, "HTTP $http") !== false, "Cron $status response: $output");
    check(strpos($output, 'guard campaigns-send') !== false && substr_count($output, 'beat ') === 1
        && strpos($output, "beat campaigns-send $status $sent sent, $failed failed,") !== false,
        "Cron guard and single aggregate heartbeat: $output");
}

function email($to, $subject, $body, $options = [])
{
    global $argv;
    sql('INSERT INTO fixture_mail (recipient, subject, body) VALUES (?, ?, ?)', [$to, $subject, $body]);
    if ($to === 'overlap@example.invalid' && ($argv[3] ?? '') === 'cron') {
        // Manual sending starts after cron claimed the first row but before it saved the result.
        if (runSender((int) $argv[2])[0] !== 0) {
            exit(24);
        }
    }
    if ($to === 'interrupt@example.invalid' && ($argv[1] ?? '') === 'worker') {
        exit(23); // Transport saw the request. The process never saved the outcome.
    }
    if ($to === 'first@example.invalid') {
        // Model an external suppression after batch selection, without queue cleanup.
        sql("INSERT INTO campaign_suppression (Email) VALUES ('late@example.invalid')");
    }
    if ($to === 'timeout@example.invalid') {
        throw new RuntimeException('Transport outcome unknown');
    }
    return $to !== 'reject@example.invalid';
}

sql('SET SESSION innodb_lock_wait_timeout = 3');
if (($argv[1] ?? '') === 'worker') {
    if ($argv[3] === 'cron') {
        // Keep the test traces silent until cron_send.php has set the response code.
        $GLOBALS['cronTrace'] = '';
        function cronGuard($options) { $GLOBALS['cronTrace'] .= "guard {$options['slug']}\n"; }
        function cronBeat($slug, $status, $summary) { $GLOBALS['cronTrace'] .= "beat $slug $status $summary\n"; }
        register_shutdown_function(static function () {
            echo $GLOBALS['cronTrace'];
            echo 'HTTP ' . (http_response_code() ?: 200);
        });
        require $abs_us_root . '/usersc/plugins/campaigns/files/cron_send.php';
        exit;
    }
    // Use the real admin POST path for the overlapping manual send and for deletion.
    $_POST = ['csrf' => 'fixture', 'do' => $argv[3] === 'delete' ? 'delete' : 'send', 'id' => $argv[2]];
    require $pluginDir . '/configure.php';
    exit(2); // Successful handling redirects.
}

// A stock UserSpice 6.2.1 user table can differ from the MySQL 8 plugin default.
sql('CREATE TABLE users (id INT PRIMARY KEY AUTO_INCREMENT,
     email VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, fname VARCHAR(30),
     lname VARCHAR(30), username VARCHAR(30), permissions INT DEFAULT 1, active INT DEFAULT 1)');
sql('CREATE TABLE fixture_mail (recipient VARCHAR(190), subject VARCHAR(255), body TEXT)');
sql('CREATE TABLE email (id INT PRIMARY KEY, verify_url VARCHAR(255))');
sql("INSERT INTO email VALUES (1, 'https://example.invalid/demo/')");
sql("UPDATE campaigns_config SET FromEmail = 'sender@example.invalid', FromName = 'Test sender', BatchSize = 2");

function queueRecipients(...$names)
{
    sql('DELETE FROM users');
    foreach ($names as $name) {
        sql("INSERT INTO users (email, fname, lname, username) VALUES (?, 'Test', 'Recipient', ?)",
            [$name . '@example.invalid', $name]);
    }
    $id = sql("INSERT INTO campaigns (Name, Subject, Body, SegmentJson)
               VALUES ('Test', 'Hello {{fname}}', 'Hi {{username}}', '{}')")->lastId();
    check(campaignQueue($id) === count($names), 'Queued the requested recipients');
    return $id;
}

function deliveries($name)
{
    return sql('SELECT * FROM fixture_mail WHERE recipient = ?', [$name . '@example.invalid'])->results();
}

function expectCampaign($id, $status)
{
    $row = sql('SELECT Status, SentAt FROM campaigns WHERE id = ?', [$id])->first();
    check($row->Status === $status, "Campaign $id expected $status, got {$row->Status}");
    check(($row->SentAt !== null) === ($status === 'sent'), "Campaign $id completion time matches outcome");
}

// Exercise the public page with the framework's real input encoding and a stub site template.
class Server {
    public static function getClientIp() { return '127.0.0.1'; }
    public static function get($key) { return ''; }
}
function safeReturn($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
$public = $abs_us_root . '/usersc/plugins/campaigns/files';
if (!is_dir($public)) {
    mkdir($public, 0700, true);
}
copy($pluginDir . '/files/unsubscribe.php', $public . '/unsubscribe.php');
mkdir($abs_us_root . '/users/includes/template', 0700, true);
touch($abs_us_root . '/users/includes/template/prep.php');
touch($abs_us_root . '/users/includes/html_footer.php');
function visitUnsubscribe($url)
{
    global $abs_us_root, $us_url_root, $public;
    parse_str(parse_url($url, PHP_URL_QUERY), $_GET);
    http_response_code(200);
    ob_start();
    require $public . '/unsubscribe.php';
    return ob_get_clean();
}

$id = queueRecipients('optout');
check(campaignSuppress('optout@example.invalid'), 'Opt-out persisted');
check(campaignSuppress('optout@example.invalid'), 'Repeated opt-out accepted');
$pending = campaignStats($id)['queued'];
campaignSendBatch($id);
check(!deliveries('optout') && campaignStats($id)['suppressed'] === 1, 'Queued opt-out never sent');
check($pending === 0, 'Opt-out cancels pending mail immediately');
expectCampaign($id, 'suppressed');
check(campaignQueue($id) === 0 && campaignRecipientCount([]) === 0, 'Suppressed address excluded from future queues');
sql('UPDATE users SET email = UPPER(email)');
check(campaignRecipientCount([]) === 0 && campaignQueue($id) === 0, 'Mixed-case opt-out stays excluded across collations');

sql("CREATE TRIGGER deny_optout BEFORE INSERT ON campaign_suppression FOR EACH ROW
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refused opt-out'");
$link = campaignUnsubUrl("o'neal+test@example.invalid");
check(strpos(visitUnsubscribe($link), 'could not confirm') !== false && http_response_code() === 503,
    'The unsubscribe page reports a failed opt-out');
sql('DROP TRIGGER deny_optout');
check(strpos(visitUnsubscribe($link), "You're unsubscribed") !== false &&
    sql('SELECT Email FROM campaign_suppression WHERE Email = ?', ["o'neal+test@example.invalid"])->count() === 1,
    'The same signed link can be retried and preserves punctuation');
check(strpos(visitUnsubscribe($link . 'x'), 'link invalid') !== false, 'Invalid link shows no confirmation');

$id = queueRecipients('first', 'late');
campaignSendBatch($id);
$sent = deliveries('first');
check(count($sent) === 1 && $sent[0]->subject === 'Hello Test' && strpos($sent[0]->body, 'Hi first') !== false
    && strpos($sent[0]->body, 'unsubscribe.php?') !== false, 'Personalization and unsubscribe footer preserved');
preg_match('/href="([^"]+)"/', $sent[0]->body, $matches);
$url = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
check(strpos($url, 'https://example.invalid/demo/usersc/plugins/campaigns/files/unsubscribe.php?') === 0 &&
    strpos(visitUnsubscribe($url), "You're unsubscribed") !== false, 'CLI mail contains a working absolute opt-out URL');
check(!deliveries('late') && campaignStats($id)['suppressed'] === 1, 'Suppression rechecked inside a batch');
expectCampaign($id, 'sent');

$badUrl = queueRecipients('nourl');
sql("UPDATE email SET verify_url = '/demo/'");
$result = campaignSendBatch($badUrl);
check($result['error'] && !deliveries('nourl') && campaignStats($badUrl)['queued'] === 1,
    'A missing public site URL blocks sending before the claim');
sql("UPDATE email SET verify_url = 'https://example.invalid/demo'");
check(campaignSendBatch($badUrl)['sent'] === 1, 'A corrected site URL allows a retry');

$id = queueRecipients('reject');
$result = campaignSendBatch($id);
check($result['failed'] === 1 && !$result['sent'], 'Definite refusal counted as failed');
expectCampaign($id, 'failed');
campaignSendBatch($id);
check(count(deliveries('reject')) === 1, 'Failed delivery never automatically repeated');

$id = queueRecipients('accept', 'reject');
$db->beginTransaction();
$blocked = campaignSendBatch($id);
$db->rollBack();
check(!empty($blocked['error']) && !$blocked['sent'], 'A caller rollback cannot erase an active send claim');
$first = campaignSendBatch($id, 1);
check($first['sent'] === 1 && $first['remaining'] === 1, 'Batch limit preserved');
campaignSendBatch($id, 1);
expectCampaign($id, 'partial');

copy($pluginDir . '/files/cron_send.php', $public . '/cron_send.php');
$overlap = queueRecipients('overlap', 'second');
expectCron(1, 0, $overlap);
check(count(deliveries('overlap')) === 1 && count(deliveries('second')) === 1,
    'Overlapping cron and manual senders dispatch each selected row once');
expectCampaign($overlap, 'sent');

$prior = count(deliveries('reject'));
$failed = queueRecipients('reject');
$success = queueRecipients('cron-ok');
expectCron(1, 1);
expectCampaign($failed, 'failed');
expectCampaign($success, 'sent');
expectCron(0, 0);
check(count(deliveries('reject')) === $prior + 1 && count(deliveries('cron-ok')) === 1,
    'The next cron run skips completed and failed attempts');

foreach (['timeout', 'interrupt', 'persist'] as $name) {
    $id = queueRecipients($name);
    if ($name === 'persist') {
        sql("CREATE TRIGGER deny_result BEFORE UPDATE ON campaign_sends FOR EACH ROW
             BEGIN IF NEW.Status = 'sent' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Save failed'; END IF; END");
    }
    if ($name === 'interrupt') {
        check(runSender($id)[0] === 23, 'Sender stopped after dispatch');
    } else {
        $result = campaignSendBatch($id);
        check(!$result['sent'] && $result['uncertain'] === 1, "Unknown outcome reported for $name");
    }
    if ($name === 'persist') {
        sql('DROP TRIGGER deny_result');
    }
    check(campaignQueue($id) === 0, "Queue preserves the prior attempt for $name");
    campaignSendBatch($id);
    check(count(deliveries($name)) === 1 && campaignStats($id)['uncertain'] === 1, "No duplicate after $name");
    expectCampaign($id, 'uncertain');
}

check(runSender($id, 'delete')[0] === 0 && campaignStats($id)['uncertain'] === 1,
    'Admin deletion preserves an unconfirmed attempt');
expectCampaign($id, 'uncertain');
check(runSender($success, 'delete')[0] === 0 && !sql('SELECT id FROM campaigns WHERE id = ?', [$success])->count()
    && campaignStats($success)['total'] === 0, 'Confirmed campaign and send log can still be deleted together');

// Simulate 1.0.0 data: queued opt-out and an all-failed campaign marked sent.
$stale = queueRecipients('legacy');
sql("INSERT INTO campaign_suppression (Email) VALUES ('legacy@example.invalid')");
$failed = queueRecipients('legacyfail');
sql("UPDATE campaign_sends SET Status = 'failed' WHERE fkCampaignID = ?", [$failed]);
sql("UPDATE campaigns SET Status = 'sent', SentAt = NOW() WHERE id = ?", [$failed]);
sql("UPDATE us_plugins SET updates = '[]' WHERE plugin = 'campaigns'");
// Refuse one summary update. Later campaigns must still be reconciled.
sql("CREATE TRIGGER deny_summary BEFORE UPDATE ON campaigns FOR EACH ROW
     BEGIN IF OLD.id = $stale THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refused summary'; END IF; END");
lifecycle('migrate');
check(sql("SELECT updates FROM us_plugins WHERE plugin = 'campaigns'")->first()->updates === '[]',
    'Partial migration remains retryable');
check(campaignStats($stale)['queued'] === 1, 'Failed summary rolls back the recipient update');
check(sql('SELECT Status FROM campaigns WHERE id = ?', [$failed])->first()->Status === 'failed',
    'Later campaigns are reconciled despite an earlier failure');
sql('DROP TRIGGER deny_summary');
lifecycle('migrate');
expectCampaign($stale, 'suppressed');
check(in_array('00001', json_decode(sql("SELECT updates FROM us_plugins WHERE plugin = 'campaigns'")->first()->updates, true), true),
    'Successful retry records the migration');
expectCampaign($failed, 'failed');
check(!deliveries('legacy') && !deliveries('legacyfail'), 'Upgrade never dispatches mail');
echo "Campaign delivery tests passed. All mail was simulated.\n";
