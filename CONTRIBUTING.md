# Contributing

## Development

```bash
composer install
composer test
composer lint
composer analyse
```

## Provider changes

Use `.github/ISSUE_TEMPLATE/new-provider.md`. A provider submission must include a merchant kit or official documentation, sandbox fixtures with secrets removed, callback and webhook samples, amount/currency semantics, refund behavior, and test evidence.

Do not add a live endpoint or mark a provider verified from assumptions alone.
