# Contributing

## Development

```bash
composer install
composer test
composer lint
composer analyse
```

The suites under `tests/Database` need a real server, because they run several processes at once. They drop every table, so use an empty database:

```bash
docker compose -f docker-compose.database.yml up -d mysql
EPAY_TEST_DB=mysql EPAY_TEST_DB_PASSWORD=epay vendor/bin/pest tests/Database
```

`EPAY_TEST_DB` can be `mysql`, `mariadb` (port 3307) or `pgsql`; set `EPAY_TEST_DB_PORT` if needed. `vendor/bin/pest tests/Sandbox` calls the real provider sandboxes.

## Provider changes

Use `.github/ISSUE_TEMPLATE/new-provider.md`. A provider submission must include a merchant kit or official documentation, sandbox fixtures with secrets removed, callback and webhook samples, amount/currency semantics, refund behavior, and test evidence.

Do not add a live endpoint or mark a provider verified from assumptions alone.
