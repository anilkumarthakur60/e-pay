# Troubleshooting

## Callback is rejected

Check the provider instance name in the callback URL, callback signing secret, amount/currency and provider reference. Unknown references and bad signatures must not change stored status.

## Payment stays pending

Ensure queue workers and Laravel scheduler are running, provider status credentials are configured and `epay:recheck` is scheduled.

## Live driver is refused

Set `allow_live=true` only after certifying an unverified provider. The package refuses fake, log and unverified drivers in live mode by default.

## Refund exceeds balance

Compare the refunded amount with the stored `amount` and `refunded_amount`. Retried timed-out refunds remain `unknown` until reconciled.
