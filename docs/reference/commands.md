# Commands

Add `--help` to any command for its full list of options.

| Command | Purpose |
|---|---|
| `epay:install --migrate` | Publish the config and migration, then migrate |
| `epay:check {driver?*} --all --ping` | Check keys, certificate files and modes. `--ping` also contacts the providers |
| `epay:drivers` | List providers with their mode, channel and capabilities |
| `epay:status {reference}` | Show a payment, its history and the provider's answer |
| `epay:recheck {reference?*} --sync --limit=100` | Ask providers again about unfinished payments |
| `epay:refund {reference} --amount= --reason= --void` | [Refund or void](../guides/refunds.md) a payment |
| `epay:webhook-replay {id?*} --failed` | Process [stored webhooks](../guides/webhooks.md) again |
| `epay:report --days=30 --mode= --merchant= --json` | [Success rates and failures](../guides/monitoring.md#report) by provider |
| `epay:reconcile {driver} {file} --from= --to= --record` | Compare with a [settlement file](../guides/reconciliation.md) |
| `epay:export --output= --from= --to= --bs` | [Export payments](../guides/reconciliation.md#export) as CSV |
| `epay:prune --days=` | Clear old payloads and customer details |
| `epay:make-driver {name}` | Create a [custom driver](../guides/custom-drivers.md) |

## Schedule

In `routes/console.php`:

```php
Schedule::command('epay:recheck')->everyFiveMinutes();
Schedule::command('epay:prune')->daily();
```
