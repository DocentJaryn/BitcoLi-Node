#!/bin/bash
# Vývoj: sestaví obrazy ze zdrojáků a spustí uzel v popředí
set -e
cd "$(dirname "$0")"

[ -f .env ] || { echo "First run: ./install.sh --lnd-host HOST:PORT --macaroon FILE --no-start" >&2; exit 1; }
./install.sh --no-start     # doplní chybějící adresáře a opraví jejich vlastníka
exec docker compose up --build
