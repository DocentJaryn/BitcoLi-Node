#!/bin/bash
# Připraví adresáře a .env a spustí uzel. Lze spustit opakovaně:
# existující .env ani data nepřepisuje.
set -euo pipefail
cd "$(dirname "$0")"

usage() {
    cat <<'TXT'
Usage: ./install.sh --lnd-host HOST:PORT --macaroon FILE [--umbrel] [--no-start]

  --lnd-host   LND REST API, e.g. 192.168.1.10:8080
  --macaroon   LND macaroon; it is copied to data/lnd/bitcoli.macaroon
  --umbrel     also join the Docker network umbrel_main_network
  --no-start   only prepare the files, do not start the containers
TXT
}

LND_HOST="" MACAROON="" UMBREL=0 START=1
while [ $# -gt 0 ]; do
    case "$1" in
        --lnd-host) LND_HOST="${2:?missing value}"; shift 2 ;;
        --macaroon) MACAROON="${2:?missing value}"; shift 2 ;;
        --umbrel)   UMBREL=1; shift ;;
        --no-start) START=0; shift ;;
        -h|--help)  usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

die() { echo "ERROR: $*" >&2; exit 1; }
command -v docker > /dev/null || die "Docker is not installed: https://docs.docker.com/engine/install/"
docker compose version > /dev/null 2>&1 || die "Docker Compose v2 is not installed."
command -v openssl > /dev/null || die "openssl is not installed."

PUID=$(id -u) PGID=$(id -g)
# root ani Git Bash na Windows nemají UID použitelné v kontejneru
case "$PUID:${OSTYPE:-}" in 0:*|*:msys*|*:cygwin*) PUID=1000 PGID=1000 ;; esac

if [ ! -f .env ]; then
    if [ -z "$LND_HOST" ] || [ -z "$MACAROON" ]; then usage >&2; exit 2; fi
    if [ -d mysql_data/mysql ]; then
        die "mysql_data already contains a database but .env is missing. Restore the original .env."
    fi
    umask 077
    UI_PASSWORD=$(openssl rand -hex 12)
    sed -e "s|^LND_HOST=.*|LND_HOST=$LND_HOST|" \
        -e "s|^BITCOLI_UI_PASSWORD=.*|BITCOLI_UI_PASSWORD=$UI_PASSWORD|" \
        -e "s|^MYSQL_ROOT_PASSWORD=.*|MYSQL_ROOT_PASSWORD=$(openssl rand -hex 24)|" \
        -e "s|^MYSQL_PASSWORD=.*|MYSQL_PASSWORD=$(openssl rand -hex 24)|" \
        -e "s|^PUID=.*|PUID=$PUID|" -e "s|^PGID=.*|PGID=$PGID|" \
        .env.example > .env
    echo "Created .env"
else
    echo "Keeping the existing .env"
    if ! grep -q '^BITCOLI_UI_PASSWORD=.' .env; then
        # .env z verze před 0.1.0
        printf '\nBITCOLI_UI_PASSWORD=%s\n' "$(openssl rand -hex 12)" >> .env
        echo "Added BITCOLI_UI_PASSWORD to .env"
    fi
    if grep -qE '^BITCOLI_MYSQL_(USER|PSWD)=' .env; then
        echo "NOTE: BITCOLI_MYSQL_USER and BITCOLI_MYSQL_PSWD in .env are no longer used," \
             "the application signs in with MYSQL_USER and MYSQL_PASSWORD."
    fi
    PUID=$(sed -n 's/^PUID=//p' .env) PGID=$(sed -n 's/^PGID=//p' .env)
    PUID=${PUID:-1000} PGID=${PGID:-1000}
fi

# Adresáře musí existovat předem, jinak je Docker vytvoří pro roota
mkdir -p data mysql_data
mkdir -p data/keys data/backups data/tor data/lnd 2> /dev/null \
    || docker run --rm --user 0 --entrypoint mkdir -v "$PWD/data:/fix" mariadb:10.11 -p /fix/keys /fix/backups /fix/tor /fix/lnd
if [ "$(id -u)" = 0 ]; then
    chown -R "$PUID:$PGID" data
elif [[ "${OSTYPE:-}" != msys* && "${OSTYPE:-}" != cygwin* ]] \
        && [ -n "$(find data -maxdepth 2 ! -user "$PUID" -print -quit 2> /dev/null)" ]; then
    # Adresáře vytvořil Docker pro roota; opravíme je kontejnerem, sudo není potřeba
    echo "Fixing the owner of data/"
    docker run --rm --user 0 --entrypoint chown -v "$PWD/data:/fix" mariadb:10.11 -R "$PUID:$PGID" /fix
fi

chmod 700 data data/keys data/backups data/tor data/lnd 2> /dev/null || true

if [ -n "$MACAROON" ]; then
    [ -f "$MACAROON" ] || die "Macaroon not found: $MACAROON"
    [ "$MACAROON" -ef data/lnd/bitcoli.macaroon ] || cp "$MACAROON" data/lnd/bitcoli.macaroon
    chmod 600 data/lnd/bitcoli.macaroon
fi
[ "$(id -u)" != 0 ] || chown -R "$PUID:$PGID" data/lnd

if [ "$UMBREL" = 1 ] && ! grep -q '^COMPOSE_FILE=' .env; then
    printf '\nCOMPOSE_FILE=docker-compose.yml:docker-compose.umbrel.yml\n' >> .env
fi

docker compose config --quiet
[ "$START" = 1 ] || { echo "Ready. Start the node with: docker compose up -d"; exit 0; }

docker compose up -d --build
cat <<TXT

The node is starting.
  Admin UI:  http://localhost:27608
  Password:  $(sed -n 's/^BITCOLI_UI_PASSWORD=//p' .env | tail -n 1)   (any user name)
  Status:    docker compose ps
TXT
