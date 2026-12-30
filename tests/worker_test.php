<?php
require __DIR__ . '/lib.php';

function worker(int $seconds): string {
    return (string) shell_exec("timeout $seconds " . PHP_BINARY . ' -d variables_order=EGPCS ' . __DIR__ . '/../src/www/common/ln-listener.php 2>&1');
}

echo "Migration\n";
check('schema is upgraded', (int) row("SELECT value FROM config WHERE id = 'db_version'")['value'] === 3
        && row("SHOW COLUMNS FROM transactions LIKE 'node_fee_msat'") !== false);

echo "Incoming payments\n";
$c = new Client(0);
$lines = '';
foreach ([[111_000, 50], [222_000, 51]] as [$msat, $index]) {
    $r = $c->call(['cmd' => 'addinvoice', 'amt_msat' => $msat, 'memo' => "in$index"]);
    $lines .= json_encode(['result' => ['state' => 'SETTLED', 'r_hash' => strtr($r['payment_hash'], '-_', '+/') . '=', 'amt_paid_msat' => (string) $msat,
        'payment_request' => $r['pay_req'], 'settle_date' => (string) time(), 'settle_index' => (string) $index, 'add_index' => (string) $index]]) . "\n";
}
file_put_contents(getenv('TEST_TMP') . '/settled.jsonl', $lines);

$pdo->exec("CREATE TRIGGER fail BEFORE UPDATE ON transactions FOR EACH ROW BEGIN IF NEW.requested_msat = 111000 THEN " .
        "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1030, MESSAGE_TEXT = 'test failure'; END IF; END");
worker(6);
check('failed credit is not skipped', balance($c->user) === 0 && (int) row("SELECT value FROM config WHERE id = 'settle_index'")['value'] === 1);
check('operator sees the error', str_contains(row("SELECT value FROM config WHERE id = 'listener_error'")['value'], 'test failure'));
$pdo->exec('DROP TRIGGER fail');
worker(6);
check('both invoices are credited later', balance($c->user) === 333_000, balance($c->user));
check('error is cleared', row("SELECT value FROM config WHERE id = 'listener_error'")['value'] === '');
$pdo->exec("UPDATE config SET value = '1' WHERE id = 'settle_index'");
worker(6);
check('replayed invoices are not credited twice', balance($c->user) === 333_000);

echo "Payments without a known result\n";
$insert = function (string $mode, int $age): Client {
    global $pdo;
    $c = new Client(5_000_000);
    $inv = invoice(1_000_000, $mode);
    http('https://' . getenv('LND_HOST') . "/v1/payreq/$inv");     // falešné LND se tak dozví o faktuře
    $pdo->prepare("INSERT INTO transactions (user_idx, created, payment_hash, payment_status, paid_msat, fee_msat, invoice) VALUES (?, now() - INTERVAL $age SECOND, ?, 1, -1000000, 1000, ?)")
            ->execute([$c->user, '-' . e(hex2bin(substr($inv, 3, 64))), $inv]);
    return $c;
};
$fee = new Client(5_000_000);
$inv = invoice(1_000_000, 'fee');
http('https://' . getenv('LND_HOST') . "/v1/payreq/$inv");
$pdo->prepare("INSERT INTO transactions (user_idx, created, payment_hash, payment_status, paid_msat, fee_msat, max_fee_msat, node_fee_msat, invoice) VALUES (?, now(), ?, 1, -1000000, 5000, 5000, 1000, ?)")
        ->execute([$fee->user, '-' . e(hex2bin(substr($inv, 3, 64))), $inv]);
$cases = [
    ['ok', 0, 2, 'successful payment is settled'],
    ['failed', 0, 1, 'fresh FAILED waits (may belong to an older attempt)'],
    ['failed', 300, null, 'old FAILED returns the money'],
    ['reject', 0, 1, 'fresh unknown payment waits'],
    ['reject', 700, null, 'payment that never started returns the money'],
    ['inflight', 700, 1, 'payment in flight stays reserved'],
];
$clients = array_map(fn($x) => $insert($x[0], $x[1]), $cases);
worker(8);
foreach ($cases as $i => [, , $expected, $name]) {
    check($name, $clients[$i]->lastStatus() === $expected, $clients[$i]->lastStatus());
}
check('resolved payment gets routing + node fee', $fee->last()['s'] === 2 && $fee->last()['fee_msat'] === 2500, $fee->last());

echo "Backup\n";
require __DIR__ . '/../src/www/common/backupdb.php';
require __DIR__ . '/../src/www/common/ledger.php';
$GLOBALS['DB'] = new Database();
$file = getenv('TEST_TMP') . '/backup.7z';
check('complete dump', createBackup($file) === '' && filesize($file) > 1000);
unlink($file);
$_ENV['BITCOLI_MYSQL_PSWD'] = 'wrong';
$err = createBackup($file);
check('failed dump is an error', $err !== '' && !file_exists($file), $err);

echo "Cleanup\n";
$GLOBALS['DB']->query('UPDATE sessions SET expiration = utc_timestamp() - INTERVAL 1 DAY');
cleanup_db();
check('expired sessions and nonces are removed', (int) row('SELECT (SELECT count(*) FROM sessions) + (SELECT count(*) FROM used_nonces) c')['c'] === 0);
finish();
