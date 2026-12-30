#!/bin/bash
# Integrační testy: skutečná MariaDB, falešné LND.
# Potřebuje php (sodium, pdo_mysql, curl, gd), python3, openssl, 7za a klienta MariaDB.
#
#   docker run -d --name bitcoli-test-db -e MARIADB_ROOT_PASSWORD=root -p 127.0.0.1:3306:3306 mariadb:10.11
#   tests/run.sh
#
# Databáze bitcoli_test se před testy smaže. Test starého schématu: OLD_SCHEMA=1.
set -euo pipefail
cd "$(dirname "$0")"

export BITCOLI_MYSQL_HOST="${TEST_DB_HOST:-127.0.0.1}"
export MYSQL_PWD="${TEST_DB_ROOT_PASSWORD:-root}"
sql() { mariadb --skip-ssl -h"$BITCOLI_MYSQL_HOST" -uroot "$@"; }

TEST_TMP="$PWD/tmp"
rm -rf "$TEST_TMP" && mkdir -p "$TEST_TMP"/{keys,backups,tor,keys2,backups2}
export TEST_TMP TEST_API=http://127.0.0.1:18091 TEST_UI=http://127.0.0.1:18092 TEST_API2=http://127.0.0.1:18093
export BITCOLI_MYSQL_DATABASE=bitcoli_test BITCOLI_MYSQL_USER=bitcoli_test BITCOLI_MYSQL_PSWD=test
export BITCOLI_KEYS_DIR="$TEST_TMP/keys" BITCOLI_BACKUPS_DIR="$TEST_TMP/backups" BITCOLI_TOR_DIR="$TEST_TMP/tor"
export BITCOLI_TOR_PROXY=127.0.0.1:18095 BITCOLI_HEARTBEAT=0 BITCOLI_UI_PASSWORD=ui-secret
export LND_HOST=127.0.0.1:18443 LND_MACAROON="$TEST_TMP/test.macaroon" LND_TLS_CERT="$TEST_TMP/cert.pem"

sql -e "DROP DATABASE IF EXISTS bitcoli_test; CREATE DATABASE bitcoli_test;
        CREATE USER IF NOT EXISTS bitcoli_test@'%' IDENTIFIED BY 'test'; GRANT ALL ON bitcoli_test.* TO bitcoli_test@'%';
        GRANT ALL ON \`bitcoli\\_restore\\_tmp\\_%\`.* TO bitcoli_test@'%'; GRANT ALL ON \`bitcoli\\_test\\_old\\_%\`.* TO bitcoli_test@'%';
        DROP DATABASE IF EXISTS bitcoli_test2; CREATE DATABASE bitcoli_test2; GRANT ALL ON bitcoli_test2.* TO bitcoli_test@'%';"
sql bitcoli_test < ../src/docker/init.sql
sql bitcoli_test -e "INSERT INTO terms_history (hash, max_balance_sat, fee_ppm) VALUES ('T', 10000, 0), ('F', 10000, 1000), ('F1', 10000, 1); DELETE FROM backup_nodes;"
# Druhý uzel, na který se zálohuje
sql bitcoli_test2 < ../src/docker/init.sql
sql bitcoli_test2 -e "UPDATE config SET value = 'node2' WHERE id = 'backup_pswd';"
if [ "${OLD_SCHEMA:-0}" = 1 ]; then
    sql bitcoli_test -e "ALTER TABLE transactions DROP INDEX idx_user_status, DROP INDEX idx_status; ALTER TABLE applog DROP INDEX idx_dt;
        ALTER TABLE sessions DROP COLUMN confirmed; ALTER TABLE transactions DROP COLUMN node_fee_msat; UPDATE config SET value = '1' WHERE id = 'db_version';"
fi

openssl req -x509 -newkey rsa:2048 -nodes -keyout "$TEST_TMP/key.pem" -out "$TEST_TMP/cert.pem" -days 2 -subj /CN=lnd 2> /dev/null
echo -n test > "$TEST_TMP/test.macaroon"
: > "$TEST_TMP/settled.jsonl"
echo testnode.onion > "$TEST_TMP/tor/hostname"     # Tor zapisuje adresu bez http://
php -r '$d = getenv("BITCOLI_KEYS_DIR"); $k = sodium_crypto_sign_keypair();
    file_put_contents("$d/privatekey.bin", sodium_crypto_sign_secretkey($k)); file_put_contents("$d/publickey.bin", sodium_crypto_sign_publickey($k));
    file_put_contents("$d/seed.bin", random_bytes(64)); file_put_contents("$d/mnemonic.txt", str_repeat("abandon ", 11) . "about");'

php -r '$d = getenv("TEST_TMP") . "/keys2"; $k = sodium_crypto_sign_keypair();
    file_put_contents("$d/privatekey.bin", sodium_crypto_sign_secretkey($k)); file_put_contents("$d/publickey.bin", sodium_crypto_sign_publickey($k));'

trap 'kill $(jobs -p) 2> /dev/null || true' EXIT
# display_errors je zapnuté schválně: každé varování rozbije JSON a test selže
PHP_ARGS=(-d display_errors=1 -d error_reporting=-1 -d variables_order=EGPCS)
python3 mock_lnd.py 18443 "$TEST_TMP" &
PHP_CLI_SERVER_WORKERS=10 php "${PHP_ARGS[@]}" -S 127.0.0.1:18091 ../src/www/api/index.php 2> "$TEST_TMP/api.log" &
PHP_CLI_SERVER_WORKERS=4 php "${PHP_ARGS[@]}" -S 127.0.0.1:18092 -t ../src/www/ui 2> "$TEST_TMP/ui.log" &
BITCOLI_MYSQL_DATABASE=bitcoli_test2 BITCOLI_KEYS_DIR="$TEST_TMP/keys2" BITCOLI_BACKUPS_DIR="$TEST_TMP/backups2" \
    php "${PHP_ARGS[@]}" -S 127.0.0.1:18093 ../src/www/api/index.php 2> "$TEST_TMP/api2.log" &
python3 socks5.py 18095 2> /dev/null &
sleep 1

# Worker provede migraci a vygeneruje náhodné hodnoty
timeout 5 php "${PHP_ARGS[@]}" ../src/www/common/ln-listener.php || true
php "${PHP_ARGS[@]}" api_test.php
php "${PHP_ARGS[@]}" worker_test.php
php "${PHP_ARGS[@]}" restore_test.php
[ -z "${KEEP:-}" ] || sleep "$KEEP"
