#!/bin/bash
# Odstraní kontejnery a lokálně sestavené obrazy tohoto projektu.
# Data uzlu (data/, mysql_data/) ani jiné projekty v Dockeru se nemění.
set -e
cd "$(dirname "$0")"

docker compose down --rmi local --remove-orphans
