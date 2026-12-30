# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.1]

### Added

- Admin: the node version is shown in the page header.

## [0.2.0]

### Added

- Operator commission from outgoing payments (`fee_ppm` of the user group), including payments between users of the node.
  - It is taken from the terms the user signed, rounded down, and at least 1 msat when `fee_ppm` is above 0.
  - It must fit into the maximum fee signed by the client; LND gets the rest as the routing limit.
  - `fee_msat` is the total (routing + commission), the new `node_fee_msat` is the commission. The node signature covers the total only.
  - Failed payments are free.
- Admin: commission statistics (total, 30 and 7 days, monthly, per group).
- Admin: transaction detail with the fee split, times, invoice, preimage and signatures, each with a copy button.
- Admin: search by payment hash in hex (as LND shows it) or base64, by `#ID` and by user key.
- `db-remote-access.sh` opens the database to the local network for the `remoteuser` account and closes it again. The password comes from an argument, `DEVDB_PASSWORD` or `.env`; there is no default.

### Client API

- `transactions` returns `node_fee_msat` for each transaction.
- `payinvoice` returns error 20 with `min_max_fee_msat` when the maximum fee does not exceed the commission.

### Fixed

- A memo containing a quote broke the transaction list in the admin UI.

### Upgrading

The database schema is upgraded to version 3 automatically. Write down the seed and back up `mysql_data/` first.

## [0.1.3]

### Fixed

- The onion address read from Tor contains `http://` again, in the QR code, the connection string and in the address sent to clients. Clients could not connect without it.

## [0.1.2]

### Fixed

- The application always uses `MYSQL_USER` and `MYSQL_PASSWORD`. The old `BITCOLI_MYSQL_USER` and `BITCOLI_MYSQL_PSWD` in `.env` are ignored; when they differed, the application could not sign in.
- The database health check fails when the password in `.env` does not match the database.

## [0.1.1]

### Fixed

- The database no longer fails to start with "Permission denied" when Docker created `mysql_data` for root.
- `run-local.sh` and `install.sh` create missing directories and repair their owner.

## [0.1.0]

### Upgrading a Docker Compose installation

Back up `data/`, `mysql_data/` and `.env` first: MariaDB is upgraded from 10.5 to 10.11 and cannot go back.

```bash
docker compose down
git pull
./install.sh --macaroon /path/to/bitcoli.macaroon
docker compose exec mariadb bash /docker-entrypoint-initdb.d/20-grants.sh
```

In the existing `.env` set `LND_MACAROON_HOST_PATH=./data/lnd/bitcoli.macaroon`. If LND is reached over the Umbrel network,
add `--umbrel` to `./install.sh`. The admin UI now needs a password and listens on localhost only.

### Security

- Paying an invoice whose amount differs from the amount signed by the client is refused. Previously the node paid the whole invoice and charged only the signed amount.
- The development database account `remoteuser` is no longer part of the schema; `20-grants.sh` drops it on existing nodes. The code no longer contains its password.
- The admin UI can require a password (`BITCOLI_UI_PASSWORD`); the seed is sent to the browser only on request.
- Captured requests cannot be replayed later: nonces are remembered for the whole session.
- Unauthenticated requests no longer fill the database. Expired sessions and logs older than 14 days are deleted.
- Preimages and LND responses are no longer logged. PHP errors are not sent to clients.
- Invitation codes come from a secure random generator.
- The database is in its own network without internet access.

### Fixed

- An incoming payment is no longer lost when crediting it fails; the node retries it and shows a warning.
- Funds are returned when LND refuses a payment before it starts.
- One slow outgoing payment no longer delays incoming payments of all users.
- A failed or incomplete database dump is no longer uploaded as a successful backup.
- Invoices respect expired terms and the balance limit including the invoice amount.
- `downloadbackup` without a date returns the newest backup instead of the oldest.
- "Friend's backups" shows the stored backups.
- Terms deadline accepts 1–365 days.
- Tor SOCKS proxy is reachable from the application, so backups and heartbeat work in Docker Compose.
- The onion address is read from Tor when `BITCOLI_TOR_HOST` is empty.
- Restoring a backup works with the unprivileged database account.

### Added

- `install.sh`, health checks, `docker-compose.umbrel.yml`, tests and CI.
- After a restore, payments missing in the ledger can be compared with LND.
- `BITCOLI_HEARTBEAT=0` turns off sending the onion address to bitcoli.com.

### Changed

- PHP 8.4, MariaDB 10.11, Tor built from Alpine packages.
- `env.example` renamed to `.env.example`.
- `clean.sh` removes only this project, not all unused Docker images.
