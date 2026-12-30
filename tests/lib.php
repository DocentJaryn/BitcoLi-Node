<?php
// Společné pro testy: klient API a drobné kontroly.

const URLSAFE = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;
$pdo = new PDO('mysql:host=' . getenv('BITCOLI_MYSQL_HOST') . ';dbname=' . getenv('BITCOLI_MYSQL_DATABASE'),
        getenv('BITCOLI_MYSQL_USER'), getenv('BITCOLI_MYSQL_PSWD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$failed = 0;

function check(string $name, bool $ok, mixed $detail = null): void {
    global $failed;
    echo $ok ? "  ok    $name\n" : "  FAIL  $name " . json_encode($detail) . "\n";
    $failed += $ok ? 0 : 1;
}

function finish(): never {
    global $failed;
    echo $failed ? "$failed check(s) failed\n" : "all checks passed\n";
    exit($failed ? 1 : 0);
}

function e(string $b): string { return sodium_bin2base64($b, URLSAFE); }
function d(string $s): string { return sodium_base642bin($s, URLSAFE); }

function http(string $url, mixed $json = null, array $opt = []): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0] + $opt + ($json === null ? [] : [CURLOPT_POSTFIELDS => json_encode($json, JSON_UNESCAPED_SLASHES)]));
    $body = curl_exec($c);
    return [curl_getinfo($c, CURLINFO_HTTP_CODE), (string) $body];
}

function api(string $path, mixed $json): array { return http(getenv('TEST_API') . "/$path", $json); }

function row(string $sql, array $p = []): array|false {
    global $pdo;
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetch();
}

function balance(int $user): int {
    return (int) row('SELECT COALESCE(SUM(paid_msat - fee_msat), 0) b FROM transactions WHERE user_idx = ? AND payment_status >= 0', [$user])['b'];
}

function invoice(int $msat, string $mode = 'ok'): string {
    return 'lnx' . bin2hex(random_bytes(32)) . "x{$msat}x$mode";
}

class Client {
    public string $pk, $sid;
    public int $user = 0;
    private string $sk, $ek, $dk;

    public function __construct(?int $msat = null, string $terms = 'T') {
        global $pdo;
        $k = sodium_crypto_sign_keypair();
        $this->sk = sodium_crypto_sign_secretkey($k);
        $this->pk = sodium_crypto_sign_publickey($k);
        $x = sodium_crypto_box_keypair();
        $h = ['nonce' => e(random_bytes(16)), 'time' => time(), 'ed_pub' => e($this->pk), 'x_pub' => e(sodium_crypto_box_publickey($x))];
        $h['sign'] = e(sodium_crypto_sign_detached(json_encode($h, JSON_UNESCAPED_SLASHES), $this->sk));
        $r = json_decode(api('hello', $h)[1], true);
        $s = sodium_crypto_scalarmult(sodium_crypto_box_secretkey($x), d($r['x_pub']));
        $this->ek = hash_hkdf('sha256', $s, 32, 'x25519-session-key:client->server');
        $this->dk = hash_hkdf('sha256', $s, 32, 'x25519-session-key:server->client');
        $this->sid = $this->open($r)['sid'];
        if ($msat !== null) {
            $pdo->prepare("INSERT INTO users (pub_key, created, level, terms_hash) VALUES (?, now(), 1, ?)")->execute([e($this->pk), $terms]);
            $this->user = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO transactions (user_idx, payment_status, paid_msat, payment_hash) VALUES (?, 2, ?, ?)')
                    ->execute([$this->user, $msat, "+seed$this->user"]);
        }
    }

    private function open(array $r): array {
        return json_decode(sodium_crypto_aead_chacha20poly1305_ietf_decrypt(d($r['ciphertext']), '', d($r['nonce']), $this->dk), true);
    }

    public function seal(array $msg): array {
        $n = random_bytes(12);
        return ['sid' => $this->sid, 'time' => time(), 'nonce' => e($n),
            'ciphertext' => e(sodium_crypto_aead_chacha20poly1305_ietf_encrypt(json_encode($msg), '', $n, $this->ek))];
    }

    public function read(string $body): array {
        $r = json_decode($body, true);
        if (!is_array($r)) {
            return ['invalid_response' => substr($body, 0, 200)];
        }
        return isset($r['ciphertext']) ? $this->open($r) : $r;
    }

    public function call(array $msg): array { return $this->read(api('secure', $this->seal($msg))[1]); }

    public function payment(string $invoice, int $msat, int $fee = 1000): array {
        $t = time();
        $node = e(file_get_contents(getenv('BITCOLI_KEYS_DIR') . '/publickey.bin'));
        return ['cmd' => 'payinvoice', 'invoice' => $invoice, 'amt_msat' => $msat, 'max_fee_msat' => $fee, 'created' => $t,
            'sign' => '1' . e(sodium_crypto_sign_detached("$node:$t::-$msat:$fee:$invoice", $this->sk))];
    }

    public function pay(string $invoice, int $msat, int $fee = 1000): array { return $this->call($this->payment($invoice, $msat, $fee)); }

    public function last(): array|false {
        return row('SELECT payment_status s, fee_msat, node_fee_msat FROM transactions WHERE user_idx = ? ORDER BY idx DESC LIMIT 1', [$this->user]);
    }

    public function lastStatus(): mixed {
        return row('SELECT payment_status s FROM transactions WHERE user_idx = ? ORDER BY idx DESC LIMIT 1', [$this->user])['s'];
    }
}
