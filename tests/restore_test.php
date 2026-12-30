<?php
// Záloha na druhý uzel a obnova přes administraci.
require __DIR__ . '/lib.php';

const MNEMONIC = 'abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about';
$jar = tempnam(sys_get_temp_dir(), 'jar');

function ui(string $query = '', ?array $post = null): string {
    global $jar;
    static $csrf = '';
    $opt = [CURLOPT_USERPWD => 'admin:ui-secret', CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_FOLLOWLOCATION => true];
    if ($post !== null) {
        $opt[CURLOPT_POSTFIELDS] = http_build_query($post + ['csrf_token' => $csrf]);
    }
    $html = http(getenv('TEST_UI') . "/$query", null, $opt)[1];
    if (preg_match('/name="csrf_token" value="(\w+)"/', $html, $m)) {
        $csrf = $m[1];
    }
    return $html;
}

function config(string $id): string { return (string) (row('SELECT value FROM config WHERE id = ?', [$id])['value'] ?? ''); }

echo "Backup to another node\n";
ui();
ui('', ['restore_seed' => '', 'mnemonic' => MNEMONIC]);
ui('', ['restore_skip_db' => '']);
ui('', ['action' => 'toggle_maintenance']);
check('identity from the seed', config('maintenance') === '0' && json_decode(ui('', ['action' => 'show_seed']), true)['mnemonic'] === MNEMONIC);

$c = new Client(7_000_000);
$pdo->prepare("INSERT INTO backup_nodes (url, ed_pub, pswd) VALUES (?, '', 'node2')")->execute([getenv('TEST_API2')]);
$pdo->exec("UPDATE config SET value = '5' WHERE id = 'settle_index'");
shell_exec(PHP_BINARY . ' -d variables_order=EGPCS ' . __DIR__ . '/../src/www/common/runbackup.php');
$node = row('SELECT last_result, ed_pub FROM backup_nodes');
check('backup is sent', $node['last_result'] === '' && $node['ed_pub'] !== '', $node);

echo "Restore\n";
$users = row('SELECT count(*) c FROM users')['c'];
$pdo->exec('DELETE FROM transactions');
$pdo->exec('DELETE FROM users');
ui('', ['restore_seed' => '', 'mnemonic' => MNEMONIC]);
$html = ui('', ['restore_find' => '', 'backup_urls' => getenv('TEST_API2')]);
$found = preg_match('/name="backup_dt"\s+value="(\d+)"/', $html, $m);
check('backup is found', $found === 1, substr(strip_tags($html), -300));
$html = ui('', ['restore_execute' => '', 'backup_dt' => $m[1] ?? 0, 'backup_server_url' => getenv('TEST_API2')]);
check('data is restored', row('SELECT count(*) c FROM users')['c'] === $users && balance($c->user) === 7_000_000);
check('node stays in maintenance', config('maintenance') === '1' && config('restore_db') === '0');
check('operator is asked to compare with LND', str_contains($html, 'Compare with LND'), substr(strip_tags($html), -300));
ui('', ['action' => 'toggle_maintenance']);
check('node runs again', config('maintenance') === '0' && json_decode(api('status', null)[1], true)['code'] === 0);
finish();
