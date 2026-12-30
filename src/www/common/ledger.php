<?php
/*
 * Účetní operace a údržba databáze.
 * Vše, co mění zůstatky mimo založení platby, je na tomto místě.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/myfc.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/lnd.class.php';

// `created` posílá klient a smí se lišit o 120 s, lhůty proto mají rezervu.
const PAYMENT_FAILED_MIN_AGE    = 240;  // FAILED může patřit předchozímu pokusu o stejnou fakturu
const PAYMENT_NOT_FOUND_MIN_AGE = 600;  // platba se k LND zaručeně už nedostane

const SECRET_PLACEHOLDER = '#generate#';
const APPLOG_KEEP_DAYS   = 14;

/**
 * Provize provozovatele z odchozí platby podle podepsaných podmínek.
 * Zaokrouhluje se dolů, ale při fee_ppm > 0 je vždy aspoň 1 msat,
 * aby se síť nedala zahltit drobnými platbami zdarma.
 */
function node_fee_msat(int $amount_msat, int $fee_ppm): int {
    if ($fee_ppm <= 0 || $amount_msat <= 0) {
        return 0;
    }
    return max(1, intdiv($amount_msat * $fee_ppm, 1_000_000));
}

/** fee_ppm z podmínek, které uživatel podepsal (ne z aktuálního nastavení skupiny) */
function signed_fee_ppm(?string $terms_hash): int {
    if ($terms_hash === null) {
        return 0;
    }
    $rows = $GLOBALS['DB']->query('SELECT fee_ppm FROM terms_history WHERE hash = ?', [$terms_hash]);
    return (int) ($rows[0]['fee_ppm'] ?? 0);
}

/**
 * Uzavře rozpracovanou odchozí platbu (payment_status = 1).
 * $routing_msat je routovací poplatek od LND; provize se k němu přičte.
 * Vrací false, pokud ji mezitím uzavřel někdo jiný.
 */
function finalize_payment(int $idx, bool $ok, ?int $routing_msat, ?string $preimage): bool {
    return db_transaction(function ($db) use ($idx, $ok, $routing_msat, $preimage) {
        $rows = $db->query('SELECT t.user_idx, t.paid_msat, t.fee_msat, t.max_fee_msat, t.node_fee_msat, t.invoice, ' .
                'UNIX_TIMESTAMP(t.created) AS created, u.pub_key ' .
                'FROM transactions t JOIN users u ON u.idx = t.user_idx ' .
                'WHERE t.idx = ? AND t.payment_status = 1 FOR UPDATE', [$idx]);
        if (!$rows) {
            return false;
        }
        $row = $rows[0];
        $settled = time();
        // fee_msat = routing + provize; neznáme-li routing, zůstane účtované blokované maximum.
        // Neúspěšná platba je bez poplatku i bez provize.
        $max_fee = (int) $row['max_fee_msat'];
        $node_fee = $ok ? (int) $row['node_fee_msat'] : 0;
        $fee = $ok ? ($routing_msat === null ? $max_fee : min($max_fee, $routing_msat + $node_fee)) : 0;
        $sign = $ok ? signInvoice($row['pub_key'], $row['created'], $settled,
                        (int) $row['paid_msat'], $fee, $row['invoice']) : null;

        $db->query('UPDATE transactions SET settled = ?, payment_status = ?, payment_preimage = ?, ' .
                'fee_msat = ?, node_fee_msat = ?, settle_idx = ?, sign_node = ? WHERE idx = ?',
                [unixToSQLdatetime($settled), $ok ? 2 : null, $ok ? $preimage : null,
                    $fee, $node_fee, inc_settle_idx($row['user_idx']), $sign, $idx]);
        return true;
    });
}

/**
 * Připíše zaplacenou fakturu a posune settle_index - obojí v jedné transakci.
 * Když selže, index zůstane a LND fakturu při dalším připojení pošle znovu.
 */
function credit_invoice(object $result): void {
    db_transaction(function ($db) use ($result) {
        $r_hash = '+' . base64_to_base64url($result->r_hash);
        $rows = $db->query('SELECT t.idx, t.user_idx, UNIX_TIMESTAMP(t.created) AS created, u.pub_key ' .
                'FROM transactions t JOIN users u ON u.idx = t.user_idx ' .
                'WHERE t.payment_hash = ? AND t.invoice = ? AND t.payment_status = 0 FOR UPDATE',
                [$r_hash, $result->payment_request]);

        if ($rows && isCorrectPubKey($rows[0]['pub_key'])) {
            $row = $rows[0];
            $amount = (int) $result->amt_paid_msat;
            $settled = time();
            $sign = signInvoice($row['pub_key'], $row['created'], $settled, $amount, 0, $result->payment_request);
            $db->query('UPDATE transactions SET settled = ?, settled_lnd = ?, paid_msat = ?, ' .
                    'payment_status = 2, settle_idx = ?, sign_node = ? WHERE idx = ?',
                    [unixToSQLdatetime($settled), unixToSQLdatetime((int) $result->settle_date), $amount,
                        inc_settle_idx($row['user_idx']), $sign, $row['idx']]);
        }

        // Posouvá se i u faktur, které nepatří BitcoLi
        writeconfig('settle_index', (string) $result->settle_index);
        writeconfig('add_index', (string) $result->add_index);
    });
}

/** Dořeší platby, u kterých API nestihlo zjistit výsledek. */
function check_payment_in_flight(?callable $onProgress = null): void {
    $table = $GLOBALS['DB']->query('SELECT idx, payment_hash, UNIX_TIMESTAMP(created) AS created ' .
            'FROM transactions WHERE payment_status = 1 ORDER BY idx', []);
    if (!$table) {
        return;
    }
    $lnd = new lnd();
    initlnd($lnd);

    foreach ($table as $row) {
        if ($onProgress) {
            $onProgress();
        }
        if ($row['payment_hash'][0] !== '-') {
            continue;
        }
        $age = time() - (int) $row['created'];
        $res = $lnd->trackPayment(substr($row['payment_hash'], 1));

        if ($res->state === lnd::SUCCEEDED) {
            $done = finalize_payment($row['idx'], true, $res->fee_msat, $res->preimage);
        } elseif (($res->state === lnd::FAILED && $age > PAYMENT_FAILED_MIN_AGE)
                || ($res->state === lnd::NOT_FOUND && $age > PAYMENT_NOT_FOUND_MIN_AGE)) {
            $done = finalize_payment($row['idx'], false, 0, null);
        } else {
            continue;
        }
        if ($done) {
            addtolog('payment resolved', 'idx=' . $row['idx'] . ' ' . $res->state);
        }
    }
}

/**
 * Úspěšné platby a zaplacené faktury v LND, které v účetnictví chybí.
 * Používá se po obnově ze starší zálohy; jen čte, nic nemění.
 */
function find_unrecorded(int $since): array {
    $lnd = new lnd();
    initlnd($lnd);
    $out = [];

    $known = static fn(string $hash): bool => (bool) $GLOBALS['DB']->query(
            'SELECT idx FROM transactions WHERE payment_hash = ? LIMIT 1', [$hash]);

    foreach (['out' => 'v1/payments?max_payments=1000&creation_date_start=',
              'in'  => 'v1/invoices?num_max_invoices=1000&creation_date_start='] as $dir => $path) {
        $res = $lnd->request($path . $since, [], 60);
        if (isset($res->code)) {
            throw new RuntimeException('LND: ' . ($res->message ?? 'unknown error'));
        }
        foreach ($res->payments ?? $res->invoices ?? [] as $p) {
            if ($dir === 'out') {
                if (($p->status ?? '') !== 'SUCCEEDED') {
                    continue;
                }
                $hash = base64url_encode(hex2bin($p->payment_hash));
                $item = ['amount_msat' => -(int) $p->value_msat, 'fee_msat' => (int) $p->fee_msat, 'memo' => ''];
            } else {
                if (($p->state ?? '') !== 'SETTLED') {
                    continue;
                }
                $hash = base64_to_base64url($p->r_hash);
                $item = ['amount_msat' => (int) $p->amt_paid_msat, 'fee_msat' => 0, 'memo' => (string) ($p->memo ?? '')];
            }
            if (!$known(($dir === 'out' ? '-' : '+') . $hash)) {
                $out[] = $item + ['date_utc' => gmdate('Y-m-d H:i:s', (int) $p->creation_date), 'payment_hash' => $hash];
            }
        }
    }
    usort($out, fn($a, $b) => strcmp($a['date_utc'], $b['date_utc']));
    return $out;
}

/** Smaže prošlé relace, jejich nonce a starý log. */
function cleanup_db(): void {
    $db = $GLOBALS['DB'];
    $db->query('DELETE FROM sessions WHERE expiration < utc_timestamp()');
    // Nonce se drží po celou dobu relace, jinak by šel starý požadavek zopakovat
    $db->query('DELETE n FROM used_nonces n LEFT JOIN sessions s ON s.sid = n.sid WHERE s.sid IS NULL');
    $db->query('DELETE FROM applog WHERE dt IS NULL OR dt < now() - INTERVAL ' . APPLOG_KEEP_DAYS . ' DAY');
}

/** Nahradí zástupné hodnoty z init.sql skutečně náhodnými. */
function init_secrets(): void {
    $GLOBALS['DB']->query("UPDATE config SET value = ? WHERE id = 'backup_pswd' AND value = ?",
            [generateRandomString(20), SECRET_PLACEHOLDER]);
    $GLOBALS['DB']->query('UPDATE invitations SET id = ? WHERE id = ?',
            [generateRandomString(15), SECRET_PLACEHOLDER]);
}

/** Aktualizace schématu. Každý krok jde bezpečně spustit opakovaně. */
function migrate_db(): void {
    $db = $GLOBALS['DB'];
    $version = (int) (loadconfig()['db_version'] ?? 0);
    if ($version >= DB_VERSION) {
        return;
    }
    writeconfig('db_upgrading', '1');

    // verze 2: indexy pro zůstatky a rozpracované platby, potvrzené relace
    if ($version < 2) {
        $db->query('ALTER TABLE transactions ' .
                'ADD INDEX IF NOT EXISTS idx_user_status (user_idx, payment_status), ' .
                'ADD INDEX IF NOT EXISTS idx_status (payment_status)');
        $db->query('ALTER TABLE applog ADD INDEX IF NOT EXISTS idx_dt (dt)');
        $db->query('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS confirmed tinyint NOT NULL DEFAULT 0');
    }

    // verze 3: provize provozovatele z odchozích plateb
    if ($version < 3) {
        $db->query("ALTER TABLE transactions ADD COLUMN IF NOT EXISTS node_fee_msat int NOT NULL DEFAULT 0 " .
                "COMMENT 'provize provozovatele, je součástí fee_msat' AFTER max_fee_msat");
    }

    writeconfig('db_version', (string) DB_VERSION);
    writeconfig('db_upgrading', '0');
}

