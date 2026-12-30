<?php
require __DIR__ . '/lib.php';
echo "API\n";

[, $body] = api('status', null);
check('status is clean JSON', json_decode($body, true)['code'] === 0, $body);
[$code, $body] = api('secure', ['sid' => 'x', 'time' => time(), 'nonce' => '***', 'ciphertext' => '***']);
check('malformed request gets a JSON error', is_array(json_decode($body, true)), [$code, $body]);

echo "Outgoing payments\n";
$c = new Client(5_000_000);
$r = $c->pay(invoice(1_000_000), 1_000_000);
check('payment succeeds', $r['paid'] === true && balance($c->user) === 4_000_000, [$r, balance($c->user)]);

$c = new Client(5_000_000);
$inv = invoice(1_000_000_000);
$r = $c->pay($inv, 1000);
$sent = json_decode(http('https://' . getenv('LND_HOST') . '/sent')[1], true);
check('signed amount must match the invoice', $r['code'] === 4 && balance($c->user) === 5_000_000
        && !in_array($inv, array_column($sent, 'payment_request')), $r);

$r = $c->pay('ln/../../v1/getinfo', 1000);
check('invoice cannot change the LND path', $r['code'] === 4, $r);

foreach (['failed' => 'failed payment', 'reject' => 'payment refused by LND', 'exists' => 'invoice already paid elsewhere'] as $mode => $name) {
    $c = new Client(5_000_000);
    $r = $c->pay(invoice(1_000_000, $mode), 1_000_000);
    check("$name returns the money", $r['code'] === 9 && balance($c->user) === 5_000_000 && $c->lastStatus() === null, $r);
}

$c = new Client(5_000_000);
$r = $c->pay(invoice(1_000_000, 'drop'), 1_000_000);
check('unknown result keeps the money reserved', $r['paid'] === false && $c->lastStatus() === 1 && balance($c->user) === 3_999_000, $r);

$c = new Client(5_000_000);
$inv = invoice(1_000_000);
$c->pay($inv, 1_000_000);
check('invoice cannot be paid twice', $c->pay($inv, 1_000_000)['code'] === 7 && balance($c->user) === 4_000_000);

$codes = [];
$overspent = 0;
for ($round = 0; $round < 10; $round++) {
    $c = new Client(1_002_000);
    $m = curl_multi_init();
    $hs = [];
    for ($i = 0; $i < 8; $i++) {
        $h = curl_init(getenv('TEST_API') . '/secure');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($c->seal($c->payment(invoice(1_000_000), 1_000_000)))]);
        curl_multi_add_handle($m, $h);
        $hs[] = $h;
    }
    do {
        curl_multi_exec($m, $active);
        curl_multi_select($m);
    } while ($active);
    foreach ($hs as $h) {
        $code = $c->read(curl_multi_getcontent($h))['code'] ?? 'invalid';
        $codes[$code] = ($codes[$code] ?? 0) + 1;
    }
    $overspent += balance($c->user) < 0 ? 1 : 0;
}
check('parallel payments never overspend', $overspent === 0 && $codes == [0 => 10, 6 => 70], $codes);

echo "Node fee\n";
$sent = fn() => json_decode(http('https://' . getenv('LND_HOST') . '/sent')[1], true);
$c = new Client(5_000_000, 'F');                // 1000 ppm
$inv = invoice(1_000_000, 'fee');               // routing 1500 msat
$r = $c->pay($inv, 1_000_000, 5000);
$last = $c->last();
$limit = array_column($sent(), 'fee_limit_msat', 'payment_request')[$inv] ?? null;
check('node fee is added to the routing fee', $r['paid'] === true && $last['node_fee_msat'] === 1000 && $last['fee_msat'] === 2500
        && balance($c->user) === 5_000_000 - 1_000_000 - 2500, [$r, $last, balance($c->user)]);
check('LND gets the maximum fee minus the node fee', $limit === 4000, $limit);

$c = new Client(5_000_000, 'F1');               // 1 ppm, 1000 msat -> 0.001 msat
$c->pay(invoice(1000), 1000, 5000);
check('node fee is at least 1 msat', $c->last()['node_fee_msat'] === 1 && $c->last()['fee_msat'] === 1, $c->last());

$c = new Client(5_000_000);                     // 0 ppm
$c->pay(invoice(1_000_000, 'fee'), 1_000_000, 5000);
check('no node fee at 0 ppm', $c->last()['node_fee_msat'] === 0 && $c->last()['fee_msat'] === 1500, $c->last());

$c = new Client(5_000_000, 'F');
$inv = invoice(1_000_000);
$r = $c->pay($inv, 1_000_000, 1000);            // provize 1000 = celý limit, na routing nic
check('maximum fee must exceed the node fee', $r['code'] === 20 && $r['min_max_fee_msat'] === 1001
        && balance($c->user) === 5_000_000 && !in_array($inv, array_column($sent(), 'payment_request')), $r);

$c = new Client(5_000_000, 'F');
$c->pay(invoice(1_000_000, 'failed'), 1_000_000, 5000);
check('failed payment has no node fee', $c->last()['s'] === null && $c->last()['fee_msat'] === 0 && $c->last()['node_fee_msat'] === 0, $c->last());

$a = new Client(5_000_000, 'F');
$b = new Client(0);
$r = $b->call(['cmd' => 'addinvoice', 'amt_msat' => 2_000_000, 'memo' => 'internal']);
$a->pay($r['pay_req'], 2_000_000, 5000);
check('internal payment is charged too', $a->last()['node_fee_msat'] === 2000, $a->last());
$tx = $a->call(['cmd' => 'transactions', 'timeout' => 0, 'last_settle_idx' => 0, 'last_trn_idx' => 0])['txs'];
check('client sees the node fee', (int) end($tx)['node_fee_msat'] === 2000, end($tx));

echo "Invoices\n";
$c = new Client(9_000_000);     // limit je 10 000 sat
check('invoice within the limit', isset($c->call(['cmd' => 'addinvoice', 'amt_msat' => 1_000_000, 'memo' => 'x'])['pay_req']));
check('invoice over the limit', $c->call(['cmd' => 'addinvoice', 'amt_msat' => 1_001_000, 'memo' => 'x'])['code'] === 10);
$pdo->exec("UPDATE users SET terms_valid_until = now() - INTERVAL 1 DAY WHERE idx = $c->user");
check('expired terms block invoices', $c->call(['cmd' => 'addinvoice', 'amt_msat' => 1000, 'memo' => 'x'])['code'] === 10);

echo "Node address\n";
$c = new Client(1);
$r = $c->call(['cmd' => 'transactions', 'timeout' => 0, 'last_settle_idx' => 0, 'last_trn_idx' => 0]);
check('client gets the address with http://', ($r['addr'] ?? '') === 'http://testnode.onion', $r['addr'] ?? null);

echo "Sessions\n";
$c = new Client(1);
$req = $c->seal(['cmd' => 'getterms']);
check('first request', api('secure', $req)[0] === 200);
check('replay is rejected', api('secure', $req)[0] === 409);
$pdo->exec('UPDATE used_nonces SET created_at = created_at - INTERVAL 1 DAY');
$req['time'] = time() + 1;
$c->call(['cmd' => 'getterms']);
check('late replay with a new time is rejected', api('secure', $req)[0] === 409);
$before = row('SELECT count(*) c FROM used_nonces')['c'];
api('secure', ['sid' => $c->sid, 'time' => time(), 'nonce' => e(random_bytes(12)), 'ciphertext' => e(random_bytes(40))]);
check('unauthenticated request stores no nonce', row('SELECT count(*) c FROM used_nonces')['c'] === $before);

echo "Registration\n";
$pdo->exec("INSERT INTO invitations (level, id, description, cnt, used, created) VALUES (1, 'once', 't', 1, 0, now())");
$sign = function (Client $c): array {
    $terms = $c->call(['cmd' => 'getterms', 'invitation' => 'once'])['terms'] ?? '';
    $t = time();
    $sk = (fn() => $this->sk)->call($c);
    return $c->call(['cmd' => 'signterms', 'invitation' => 'once', 'time_sign' => $t, 'terms_sign' => '1' . e(sodium_crypto_sign_detached("$terms:$t", $sk))]);
};
check('invitation can be used', $sign(new Client())['code'] === 0);
check('used invitation is refused', $sign(new Client())['code'] === 12);

echo "Stored backups\n";
$pdo->exec("UPDATE config SET value = 'backup-secret' WHERE id = 'backup_pswd'");
$c = new Client();
$upload = fn(int $t, string $pw) => $c->call(['cmd' => 'uploadbackup', 'backup_pswd' => $pw, 'backup_dt' => $t, 'size' => 4,
    'checksum' => e(hash('sha256', 'data', true)), 'data' => e('data')]);
check('wrong password', $upload(1700000000, 'x')['code'] === 15);
foreach ([1, 2, 3, 4] as $i) {
    $upload(1700000000 + $i, 'backup-secret');
}
check('newest backup by default', $c->call(['cmd' => 'downloadbackup'])['backup_dt'] === 1700000004);
check('three backups are kept', count($c->call(['cmd' => 'listbackups'])['backups']) === 3);

echo "Admin UI\n";
$ui = getenv('TEST_UI') . '/';
check('password is required', http($ui)[0] === 401);
check('wrong password', http($ui, null, [CURLOPT_USERPWD => 'a:b'])[0] === 401);
[$code, $html] = http($ui, null, [CURLOPT_USERPWD => 'admin:ui-secret']);
check('page loads without PHP errors', $code === 200 && str_contains($html, 'Node Identity') && !preg_match('/(Warning|Deprecated|Fatal error)<?/', $html), [$code, substr($html, -300)]);
check('connection string contains http://', str_contains($html, '@http://testnode.onion?'));
check('seed is not in the page', !str_contains($html, 'abandon'));
foreach (['stats' => 'users', 'users_page=1' => 'users', 'txns_page=1' => 'txns', 'reconcile=1' => 'items'] as $q => $key) {
    $r = json_decode(http("$ui?$q", null, [CURLOPT_USERPWD => 'admin:ui-secret'])[1], true);
    check("$q", isset($r[$key]), $r);
}
$opt = [CURLOPT_USERPWD => 'admin:ui-secret'];
$stats = json_decode(http("$ui?stats", null, $opt)[1], true)['commission'];
check('commission statistics', $stats['all']['node_fee_msat'] === 1000 + 1 + 2000 && $stats['d7']['charged'] === 3, $stats['all']);
$paid = row("SELECT idx, payment_hash FROM transactions WHERE node_fee_msat = 1000");
$hex = bin2hex(d(substr($paid['payment_hash'], 1)));
$found = json_decode(http("$ui?txns_page=1&txns_search=$hex", null, $opt)[1], true);
check('search by hex payment hash', $found['total'] === 1 && $found['txns'][0]['idx'] === $paid['idx'], $found['total']);
$found = json_decode(http("$ui?txns_page=1&txns_search=" . urlencode($paid['payment_hash']), null, $opt)[1], true);
check('search by stored payment hash', $found['total'] === 1);
check('search by #ID', json_decode(http("$ui?txns_page=1&txns_search=%23{$paid['idx']}", null, $opt)[1], true)['total'] === 1);
$detail = json_decode(http("$ui?txn_detail={$paid['idx']}", null, $opt)[1], true);
check('detail splits the fee', $detail['node_fee_msat'] === 1000 && $detail['routing_fee_msat'] === 1500
        && $detail['payment_hash_hex'] === $hex && $detail['direction'] === 'out' && $detail['terms_fee_ppm'] === 1000, $detail);
check('payment missing in the ledger is reported', count($r['items']) === 1 && $r['items'][0]['amount_msat'] === -5000, $r);
finish();
