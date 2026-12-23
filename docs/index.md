---
layout: home
hero:
  name: e-pay
  text: Nepal payment gateways for Laravel
  tagline: One API for wallets, bank accounts, QR and cards. Every payment is checked with the provider before it counts as paid.
  actions:
    - theme: brand
      text: Get started
      link: /getting-started
    - theme: alt
      text: Which providers work?
      link: /provider-support
features:
  - title: One flow for every provider
    details: Start a payment, send the customer to the provider, and listen for one event when it is paid.
  - title: The callback is never trusted alone
    details: The amount and status are confirmed with the provider, and an old callback cannot change a finished payment.
  - title: Unclear payments are followed up
    details: Pending payments are checked again automatically, and the ones that stay unclear are listed for you.
  - title: Test without a provider
    details: A fake driver with approve, decline and cancel, plus assertions for payments, refunds and webhooks.
---
