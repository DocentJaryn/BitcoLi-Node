<?php
/*
 * Worker: připisuje zaplacené faktury, dořešuje rozpracované platby,
 * spouští zálohy, heartbeat a údržbu databáze.
 *
 * V Dockeru běží jako služba bitcoli-worker. Bez Dockeru např. přes systemd:
 *
 *   [Service]
 *   User=www-data
 *   ExecStart=/usr/bin/php /var/www/common/ln-listener.php
 *   Restart=always
 *   RestartSec=3
 */

require_once __DIR__ . '/ledger.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Značka pro healthcheck kontejneru */
function alive(): void {
    touch(sys_get_temp_dir() . '/bitcoli-worker.alive');
}

function log_error(string $where, Throwable $e): void {
    fwrite(STDERR, gmdate('c') . " $where: " . $e->getMessage() . "\n");
    addtolog("EXCEPTION: $where", $e->getMessage());
}

function subscribe(): void {
    $lnd = new lnd();
    initlnd($lnd);
    $settle_index = (int) (loadconfig()['settle_index'] ?? 1);
    $failure = null;

    $lnd->stream('v1/invoices/subscribe?settle_index=' . $settle_index, function (object $msg) use (&$failure) {
        if (($msg->result->state ?? '') !== 'SETTLED') {
            return true;
        }
        try {
            credit_invoice($msg->result);
            return true;
        } catch (Throwable $e) {
            // Dál se nesmí pokračovat: další faktura by posunula settle_index
            // a tahle by se už nikdy nepřipsala.
            $failure = $e;
            return false;
        }
    });

    if ($failure !== null) {
        writeconfig('listener_error', gmdate('Y-m-d H:i:s') . ' UTC: ' . $failure->getMessage());
        throw $failure;
    }
    if ((loadconfig()['listener_error'] ?? '') !== '') {
        writeconfig('listener_error', '');
    }
}

function update_terms_hash(): void {
    foreach ($GLOBALS['DB']->query('SELECT level, max_balance_sat, fee_ppm, terms_hash FROM user_group', []) as $row) {
        $hash = get_terms_hash($row['max_balance_sat'], $row['fee_ppm']);
        if ($row['terms_hash'] !== $hash) {
            $GLOBALS['DB']->query('UPDATE user_group SET terms_hash = ? WHERE level = ?', [$hash, $row['level']]);
        }
    }
}

function can_run(): bool {
    $c = loadconfig();
    return ($c['maintenance'] ?? '0') === '0' && (int) ($c['db_version'] ?? 0) === DB_VERSION;
}

function run_background(string $script): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $script) . ' > /dev/null 2>&1 &');
}

function backup_if_needed(int &$last_backup, int &$next_daily): void {
    $c = loadconfig();
    $state = $c['backup_idxs'] ?? '';
    $max = $GLOBALS['DB']->query('SELECT max(idx) AS idx FROM transactions', [])[0]['idx'];
    $changed = $state !== $c['settle_index'] . ',' . $max;

    if ($state === 'backupnow' || ($changed && $last_backup + 300 < time()) || $next_daily < time()) {
        if ($state === 'backupnow') {
            writeconfig('backup_idxs', 'backuprunning');
        }
        $last_backup = time();
        $next_daily = time() + random_int(20 * 3600, 28 * 3600);
        run_background('runbackup.php');
    }
}

for ($i = 1; ; $i++) {
    try {
        $GLOBALS['DB'] = new Database();
        break;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        if ($i >= 12) {
            exit(1);
        }
        sleep(5);
    }
}

alive();
writeconfig('app_started_at', time());
$cfg_file = require __DIR__ . '/config.php';

foreach (glob(sys_get_temp_dir() . '/bitcoli-backup/*') ?: [] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}

$last_backup = time() - 300;
$next_daily = time() + random_int(20 * 3600, 28 * 3600);
$last_heartbeat = 0;
$last_cleanup = 0;

// Spadne-li spojení s databází, loadconfig() vyhodí výjimku, proces skončí
// a Docker (nebo systemd) ho spustí znovu.
while (true) {
    alive();
    $cfg_db = loadconfig();

    // Během obnovy zálohy (restore_db = 1) se schéma měnit nesmí
    if ((int) ($cfg_db['db_version'] ?? 0) < DB_VERSION && ($cfg_db['restore_db'] ?? '0') !== '1') {
        try {
            migrate_db();
        } catch (Throwable $e) {
            log_error('migrate_db', $e);
        }
    }

    // Heartbeat běží i v režimu údržby, aby proxy znala aktuální adresu
    if ($cfg_file['HEARTBEAT'] && $last_heartbeat + PROXY_HEARTBEAT_INTERVAL < time()) {
        $last_heartbeat = time();
        run_background('runheartbeat.php');
    }

    if (!can_run()) {
        sleep(5);
        continue;
    }

    $steps = [
        'init_secrets'            => fn() => init_secrets(),
        'update_terms_hash'       => fn() => update_terms_hash(),
        'check_payment_in_flight' => fn() => check_payment_in_flight('alive'),
        'subscribe'               => fn() => subscribe(),
        'backup'                  => function () use (&$last_backup, &$next_daily) {
            backup_if_needed($last_backup, $next_daily);
        },
        'cleanup'                 => function () use (&$last_cleanup) {
            if ($last_cleanup + 3600 < time()) {
                $last_cleanup = time();
                cleanup_db();
            }
        },
    ];
    foreach ($steps as $name => $step) {
        if (!can_run()) {
            break;      // režim údržby mohl začít uprostřed cyklu
        }
        try {
            $step();
        } catch (Throwable $e) {
            log_error($name, $e);
            sleep(2);
        }
    }
    // Když je LND nedostupné, stream skončí hned - nezatěžovat procesor
    sleep(1);
}
