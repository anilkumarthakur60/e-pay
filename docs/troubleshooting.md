# Troubleshooting

## Callback is rejected

Check the provider instance name in the callback URL, callback signing secret, amount/currency and provider reference. Unknown references and bad signatures must not change stored status.

## Payment stays pending

Ensure queue workers and Laravel scheduler are running, provider status credentials are configured and `epay:recheck` is scheduled.

## Live driver is refused

Set `allow_live=true` only after certifying an unverified provider. The package refuses unverified drivers in live mode in every environment, including local, and refuses `fake` and `log` whenever `APP_ENV=production`, even with `EPAY_MODE=sandbox`.

## Refund exceeds balance

Compare the refunded amount with the stored `amount` and `refunded_amount`. A refund with an unclear outcome stays `unknown` and blocks further refunds until you call `EPay::resolveRefund()`.
