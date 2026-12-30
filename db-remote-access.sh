#!/bin/bash
# Přístup k databázi z jiných počítačů v síti (vývoj, ladění).
#
#   ./db-remote-access.sh on [HESLO]   zapne účet remoteuser; heslo se vezme z argumentu,
#                                      proměnné DEVDB_PASSWORD nebo řádku v .env
#   ./db-remote-access.sh off          účet smaže a port zavře
#   ./db-remote-access.sh status
#
# Port a adresu lze změnit v .env: DEVDB_PORT=3306, DEVDB_BIND=0.0.0.0
#
# POZOR: kdo zná heslo, může v síti měnit zůstatky uživatelů.
# Na uzlu se skutečnými penězi nechávejte vypnuté.
set -euo pipefail
cd "$(dirname "$0")"

DB_USER=remoteuser
OVERLAY=docker-compose.devdb.yml

die() { echo "ERROR: $*" >&2; exit 1; }
[ -f .env ] || die "Missing .env, run ./install.sh first."

env_get() { sed -n "s/^$1=//p" .env | tail -n 1; }
env_set() {
    if grep -q "^$1=" .env; then sed -i.tmp "s|^$1=.*|$1=$2|" .env && rm -f .env.tmp
    else printf '%s=%s\n' "$1" "$2" >> .env; fi
}

compose_files() { local f; f=$(env_get COMPOSE_FILE); echo "${f:-docker-compose.yml}"; }

sql() {
    docker compose exec -T mariadb sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD"'
}

case "${1:-}" in
on)
    PASSWORD="${2:-${DEVDB_PASSWORD:-$(env_get DEVDB_PASSWORD)}}"
    [ -n "$PASSWORD" ] || die "Heslo chybí. Zadej ho jako argument, v DEVDB_PASSWORD nebo v .env."
    [[ "$PASSWORD" != *"'"* && "$PASSWORD" != *'\'* ]] || die "The password must not contain ' or \\."
    DB_NAME=$(env_get MYSQL_DATABASE); DB_NAME=${DB_NAME:-bitcoliv2}

    files=$(compose_files)
    [[ ":$files:" == *":$OVERLAY:"* ]] || env_set COMPOSE_FILE "$files:$OVERLAY"
    docker compose up -d --build --wait
    sql <<SQL
CREATE USER IF NOT EXISTS '$DB_USER'@'%';
ALTER USER '$DB_USER'@'%' IDENTIFIED BY '$PASSWORD';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'%';
FLUSH PRIVILEGES;
SQL
    cat <<TXT

Database is reachable from the network:
  host:     $(hostname -I 2> /dev/null | awk '{print $1}')  port $(env_get DEVDB_PORT | grep . || echo 3306)
  user:     $DB_USER
  database: $DB_NAME
Turn it off with: ./db-remote-access.sh off
TXT
    ;;
off)
    files=$(compose_files)
    files=$(echo ":$files:" | sed "s|:$OVERLAY:|:|g; s|^:||; s|:$||")
    if [ "$files" = docker-compose.yml ]; then sed -i.tmp '/^COMPOSE_FILE=/d' .env && rm -f .env.tmp
    else env_set COMPOSE_FILE "$files"; fi

    docker compose up -d --wait mariadb
    echo "DROP USER IF EXISTS '$DB_USER'@'%';" | sql
    docker compose up -d --remove-orphans
    echo "Remote database access is off."
    ;;
status)
    if [[ ":$(compose_files):" == *":$OVERLAY:"* ]]; then echo "port: open"; else echo "port: closed"; fi
    docker compose exec -T mariadb sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N' \
        <<< "SELECT CONCAT('account: ', IF(COUNT(*), 'exists', 'none')) FROM mysql.user WHERE user = '$DB_USER';"
    ;;
*)
    sed -n '2,12s/^# \{0,1\}//p' "$0"
    exit 2
    ;;
esac
