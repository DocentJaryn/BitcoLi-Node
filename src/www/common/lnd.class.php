<?php

function initlnd($lnd) {
    $cfg = require __DIR__ . '/config.php';
    $lnd->setHost($cfg['LND_HOST']);
    $lnd->loadMacaroon($cfg['LND_MACAROON']);
    if (($cfg['LND_TLS_CERT'] ?? '') !== '') {
        $lnd->loadTlsCert($cfg['LND_TLS_CERT']);
    }
}

/**
 * Klient pro LND REST API.
 */
class lnd {

    // Výsledky sendPayment() a trackPayment()
    public const SUCCEEDED = 'SUCCEEDED';
    public const FAILED    = 'FAILED';
    public const IN_FLIGHT = 'IN_FLIGHT';
    public const NOT_FOUND = 'NOT_FOUND';   // LND o platbě neví, nikdy nezačala
    public const REJECTED  = 'REJECTED';    // LND platbu odmítlo před zahájením
    public const UNKNOWN   = 'UNKNOWN';     // nelze rozhodnout, peníze zůstávají blokované

    private const GRPC_NOT_FOUND      = 5;
    private const GRPC_ALREADY_EXISTS = 6;

    private string $lndEndPoint = '';
    private string $tlsCertificatePath = '';
    protected string $macaroonHex = '';

    public function __construct($lndHost = '') {
        if (!empty($lndHost)) {
            $this->setHost($lndHost);
        }
    }

    public function setHost($lndHost) {
        if (!preg_match('~^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(:[0-9]{1,5})?$~i', $lndHost)) {
            throw new Exception("Invalid lnd host. Use host:port syntax.");
        }
        $this->lndEndPoint = 'https://' . $lndHost . '/';
    }

    public function loadMacaroon($macaroonPath) {
        if (!is_file($macaroonPath) || !is_readable($macaroonPath)) {
            throw new Exception('Macaroon not found or not readable.');
        }
        $this->macaroonHex = strtoupper(bin2hex(file_get_contents($macaroonPath)));
    }

    public function loadTlsCert($tlsCertificatePath) {
        if (!is_file($tlsCertificatePath) || !is_readable($tlsCertificatePath)) {
            throw new Exception('TLS certificate not found or not readable.');
        }
        $this->tlsCertificatePath = $tlsCertificatePath;
    }

    private function curl(string $path, ?array $post, int $timeout): CurlHandle {
        $ch = curl_init($this->lndEndPoint . $path);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                'Grpc-Metadata-macaroon: ' . $this->macaroonHex,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
        ]);
        if ($this->tlsCertificatePath !== '') {
            // LND používá self-signed certifikát: důvěřujeme jen tomuto jednomu.
            // Jméno se nekontroluje, protože v certifikátu často chybí adresa z Dockeru.
            curl_setopt($ch, CURLOPT_CAINFO, $this->tlsCertificatePath);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
        }
        return $ch;
    }

    /** Jednorázový dotaz. Vrací objekt; při chybě spojení objekt s error=true, code=7. */
    public function request(string $path, array $post = [], int $timeout = 20): object {
        $response = curl_exec($this->curl($path, $post ?: null, $timeout));
        $json = is_string($response) ? json_decode($response) : null;
        if (is_object($json)) {
            return $json;
        }
        return (object) [
            'error'   => true,
            'code'    => 7,
            'message' => 'LND failure. Please try again later.',
        ];
    }

    /**
     * Čte stream LND (jeden JSON na řádek) a každý objekt předá callbacku.
     * Vrátí-li callback false, spojení se ukončí.
     */
    public function stream(string $path, callable $onMessage, ?array $post = null, int $timeout = 30): void {
        $buffer = '';
        $stopped = false;
        $handle = static function (string $line) use ($onMessage, &$stopped): void {
            $json = json_decode(trim($line));
            if (!$stopped && is_object($json) && $onMessage($json) === false) {
                $stopped = true;
            }
        };

        $ch = $this->curl($path, $post, $timeout);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($c, string $data) use (&$buffer, &$stopped, $handle): int {
            $buffer .= $data;
            while (!$stopped && ($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                $handle($line);
            }
            return $stopped ? 0 : strlen($data);
        });
        curl_exec($ch);
        if (!$stopped && trim($buffer) !== '') {
            $handle($buffer);   // chybové odpovědi nekončí novým řádkem
        }
    }

    /** gRPC kód chyby (různé verze LND ho vracejí na různých místech), null = není to chyba. */
    private static function errorCode(object $msg): ?int {
        $e = $msg->error ?? null;
        if (is_object($e)) {
            return (int) ($e->grpc_code ?? $e->code ?? 2);
        }
        if (isset($msg->code) && !isset($msg->result)) {
            return (int) $msg->code;
        }
        return null;
    }

    private static function outcome(string $state, ?object $result = null, string $reason = ''): object {
        return (object) [
            'state'    => $state,
            'fee_msat' => isset($result->fee_msat) ? (int) $result->fee_msat : null,
            'preimage' => (string) ($result->payment_preimage ?? ''),
            'reason'   => $reason !== '' ? $reason : (string) ($result->failure_reason ?? ''),
        ];
    }

    /** Aktuální stav odchozí platby. Na dokončení nečeká. */
    public function trackPayment(string $hashB64url): object {
        $out = self::outcome(self::UNKNOWN);
        $this->stream('v2/router/track/' . rtrim($hashB64url, '=') . '=', function (object $msg) use (&$out) {
            $status = $msg->result->status ?? '';
            if (in_array($status, [self::SUCCEEDED, self::FAILED], true)) {
                $out = self::outcome($status, $msg->result);
            } elseif ($status !== '') {
                $out = self::outcome(self::IN_FLIGHT, $msg->result);
            } elseif (self::errorCode($msg) === self::GRPC_NOT_FOUND) {
                $out = self::outcome(self::NOT_FOUND);
            }
            return false;   // první zpráva obsahuje aktuální stav
        }, null, 15);
        return $out;
    }

    /** Odešle platbu a počká na výsledek. */
    public function sendPayment(array $data, string $hashB64url): object {
        $last = null;
        // Limit musí být delší než timeout_seconds platby, jinak by se ztratil výsledek
        $timeout = ($data['timeout_seconds'] ?? 60) + 15;
        $this->stream('v2/router/send', function (object $msg) use (&$last) {
            $last = $msg;
            return !in_array($msg->result->status ?? '', [self::SUCCEEDED, self::FAILED], true);
        }, $data, $timeout);

        $status = $last->result->status ?? '';
        if ($status === self::SUCCEEDED || $status === self::FAILED) {
            return self::outcome($status, $last->result);
        }

        $code = $last !== null ? self::errorCode($last) : null;
        $message = (string) ($last->error->message ?? $last->message ?? '');
        if ($code === self::GRPC_ALREADY_EXISTS) {
            // Faktura už je zaplacená nebo se platí mimo tento požadavek
            return self::outcome(self::REJECTED, null, $message ?: 'Payment already exists.');
        }

        $track = $this->trackPayment($hashB64url);
        if ($track->state === self::NOT_FOUND && $code !== null) {
            return self::outcome(self::REJECTED, null, $message);
        }
        // Bez výslovné chyby od LND mohl požadavek teprve dorazit: nerozhodujeme
        return $track->state === self::NOT_FOUND ? self::outcome(self::UNKNOWN) : $track;
    }
}
