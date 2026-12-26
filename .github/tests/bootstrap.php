<?php
// CLI only. Use a disposable loopback MySQL server and a UserSpice source tree.
// The runtime ZIP excludes .github. Never load the site's init.php here.
if (PHP_SAPI !== 'cli') {
    exit;
}

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function sql($query, $params = [])
{
    global $db;
    $db->query($query, $params);
    check(!$db->error(), $db->errorString());
    return $db;
}

function logger(...$args) {}
function registerHooks(...$args) {}
function deRegisterHooks(...$args) {}
function err(...$args) {}
function usSuccess(...$args) {}
function usError(...$args) { $GLOBALS['notices'][] = $args[0]; }
function pluginActive($plugin, $force = false)
{
    return sql('SELECT id FROM us_plugins WHERE plugin = ? AND status = ?', [$plugin, 'active'])->count() === 1;
}

function lifecycle($step)
{
    global $abs_us_root, $us_url_root, $user, $master_account, $db, $pluginDir;
    require $pluginDir.'/'.$step.'.php';
}

function installPlugin()
{
    lifecycle('install');
    lifecycle('activate');
    lifecycle('migrate');
}

$port = (int) getenv('US_TEST_PORT');
$source = getenv('US_TEST_SOURCE');
check($port > 1024 && $port <= 65535 && $port !== 3306 && $source, 'Set US_TEST_SOURCE and US_TEST_PORT for a disposable local instance.');
require $source.'/users/classes/Config.php';
require $source.'/users/classes/DB.php';
$worker = ($argv[1] ?? '') === 'worker';
$schema = $worker ? getenv('US_TEST_SCHEMA') : 'us_plugin_test_'.bin2hex(random_bytes(8));
check(preg_match('/^us_plugin_test_[0-9a-f]{16}$/D', $schema), 'Missing isolated schema');
$host = '127.0.0.1;port='.$port;
// Plugin lifecycle scripts use the default connection. Keep the fixture schema on that handle.
$GLOBALS['config']['mysql'] = [
    'host' => $host,
    'db' => 'information_schema',
    'username' => getenv('US_TEST_USER'),
    'password' => (string) getenv('US_TEST_PASSWORD'),
];
$db = DB::getInstance();
$abs_us_root = sys_get_temp_dir().'/'.$schema;
$us_url_root = '/';
$pluginDir = dirname(__DIR__, 2);
$user = new class {
    public $id = 1;
    public function isLoggedIn() { return $this->id > 0; }
    public function data() { return (object) ['id' => $this->id]; }
};
$master_account = [1];
if (!$worker) {
    sql("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    putenv('US_TEST_SCHEMA='.$schema);
    check(mkdir($abs_us_root.'/users', 0700, true), 'Create fixture site');
    register_shutdown_function(static function () use ($schema, $abs_us_root) {
        sql("DROP DATABASE $schema");
        chdir(__DIR__);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($abs_us_root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($abs_us_root);
    });
    touch($abs_us_root.'/users/init.php');
    $dest = $abs_us_root.'/usersc/plugins/campaigns/assets/widget';
    mkdir($dest, 0700, true);
    foreach (array_diff(scandir($pluginDir.'/assets/widget'), ['.', '..']) as $file) {
        copy($pluginDir.'/assets/widget/'.$file, $dest.'/'.$file);
    }
}
sql("USE $schema");
set_include_path($abs_us_root.'/users'.PATH_SEPARATOR.$pluginDir);
require $pluginDir.'/functions.php';
if (!$worker) {
    sql('CREATE TABLE us_plugins (id INT AUTO_INCREMENT PRIMARY KEY, plugin VARCHAR(100), status VARCHAR(40), updates TEXT, last_check DATE)');
    installPlugin();
}
