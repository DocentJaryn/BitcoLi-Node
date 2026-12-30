<?php
/*
 * Konfigurace aplikace.
 *
 * V Dockeru se vše nastavuje proměnnými prostředí (viz .env.example).
 * Při ručním provozu bez Dockeru nastavte stejné proměnné např. v Apache
 * (SetEnv) nebo v systemd (Environment=).
 */

return (static function (): array {
    $env = static function (string $name, ?string $default = null): string {
        // getenv() funguje i při variables_order bez "E", kdy je $_ENV prázdné
        $value = $_ENV[$name] ?? getenv($name);
        if ($value === false || $value === null || $value === '') {
            if ($default === null) {
                throw new RuntimeException("Environment variable $name is not set.");
            }
            return $default;
        }
        return (string) $value;
    };

    $dirTor = $env('BITCOLI_TOR_DIR', '/data/tor');

    // Není-li onion adresa zadaná, přečte se ze souboru, který vytvořil Tor
    $torHost = $env('BITCOLI_TOR_HOST', '');
    if ($torHost === '' && is_readable($dirTor . '/hostname')) {
        $torHost = trim((string) file_get_contents($dirTor . '/hostname'));
    }
    // Klient potřebuje úplnou adresu; soubor hostname i .env mohou obsahovat jen jméno
    $torHost = rtrim($torHost, '/');
    if ($torHost !== '' && !preg_match('~^https?://~i', $torHost)) {
        $torHost = 'http://' . $torHost;
    }

    return [
        'MYSQL_HOST'     => $env('BITCOLI_MYSQL_HOST'),
        'MYSQL_DBNAME'   => $env('BITCOLI_MYSQL_DATABASE', 'bitcoliv2'),
        'MYSQL_USER'     => $env('BITCOLI_MYSQL_USER'),
        'MYSQL_PASSWORD' => $env('BITCOLI_MYSQL_PSWD'),
        'DIR_KEYS'       => $env('BITCOLI_KEYS_DIR', '/data/keys'),
        'DIR_TOR'        => $dirTor,
        'DIR_BACKUPS'    => $env('BITCOLI_BACKUPS_DIR', '/data/backups'),
        'TOR_HOST'       => $torHost,
        'TOR_PROXY'      => $env('BITCOLI_TOR_PROXY', '127.0.0.1:9050'),
        'LND_HOST'       => $env('LND_HOST'),
        'LND_MACAROON'   => $env('LND_MACAROON'),
        // Volitelné: cesta k tls.cert LND. Bez ní se certifikát neověřuje.
        'LND_TLS_CERT'   => $env('LND_TLS_CERT', ''),
        'API_PORT'       => $env('BITCOLI_API_PORT', '27609'),
        // Volitelné: heslo do administrace. Prázdné = bez přihlášení
        // (jen pokud je UI chráněné jinak, např. proxy Umbrelu).
        'UI_PASSWORD'    => $env('BITCOLI_UI_PASSWORD', ''),
        // 0 = neposílat onion adresu na proxy bitcoli.com
        'HEARTBEAT'      => $env('BITCOLI_HEARTBEAT', '1') !== '0',
    ];
})();
