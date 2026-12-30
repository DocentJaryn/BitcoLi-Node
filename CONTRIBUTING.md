# Contributing

Issues and pull requests are welcome, in English or Czech.

## Development

```bash
./install.sh --lnd-host HOST:PORT --macaroon FILE --no-start
./run-local.sh        # build from source and run in the foreground
```

## Tests

The tests use a real MariaDB and a fake LND (`tests/mock_lnd.py`). No bitcoin node is needed.

```bash
docker run -d --name bitcoli-test-db -e MARIADB_ROOT_PASSWORD=root -p 127.0.0.1:3306:3306 mariadb:10.11
tests/run.sh
OLD_SCHEMA=1 tests/run.sh     # upgrade from the previous schema
```

The host needs PHP 8.2+ (curl, gd, pdo_mysql, sodium), Python 3, OpenSSL, `7za` and the MariaDB client.
Everything that changes a balance needs a test.

## Code

- Balance changes after a payment is created belong to `src/www/common/ledger.php` and run in `db_transaction()`.
- Never release reserved funds unless LND confirmed that the payment failed or never started.
- Never log preimages, keys or LND responses.
- Schema change: raise `DB_VERSION`, add an idempotent step to `migrate_db()` and update `init.sql`.

## Release

1. Update `VERSION` and `CHANGELOG.md` and commit.
2. `git tag vX.Y.Z && git push origin vX.Y.Z`. GitHub Actions builds the image and creates the release.
