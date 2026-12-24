import { defineConfig } from 'vitepress'

const repository = 'https://github.com/anilkumarthakur60/e-pay'

export default defineConfig({
  title: 'e-pay',
  description: 'Nepal payment gateways for Laravel',
  // Set DOCS_BASE=/e-pay/ when the site is served from a folder, as on GitHub Pages.
  base: process.env.DOCS_BASE ?? '/',
  markdown: { languageAlias: { env: 'ini' } },
  themeConfig: {
    search: { provider: 'local' },
    socialLinks: [{ icon: 'github', link: repository }],
    outline: [2, 3],
    nav: [
      { text: 'Guide', link: '/getting-started', activeMatch: '^/(getting-started|configuration|guides/)' },
      { text: 'Providers', link: '/provider-support', activeMatch: '^/(provider-support|verification-status|providers/)' },
      { text: 'Reference', link: '/reference/commands', activeMatch: '^/reference/' },
      { text: 'नेपाली', link: '/quickstart-ne' },
    ],
    sidebar: [
      {
        text: 'Start',
        items: [
          { text: 'Getting started', link: '/getting-started' },
          { text: 'छिटो सुरु (नेपाली)', link: '/quickstart-ne' },
          { text: 'Configuration', link: '/configuration' },
          { text: 'Testing', link: '/guides/testing' },
          { text: 'Production checklist', link: '/production' },
        ],
      },
      {
        text: 'Payments',
        items: [
          { text: 'Rechecks and retries', link: '/guides/retries' },
          { text: 'Refunds and voids', link: '/guides/refunds' },
          { text: 'Webhooks', link: '/guides/webhooks' },
          { text: 'QR payments', link: '/guides/qr' },
          { text: 'Payment links', link: '/guides/payment-links' },
          { text: 'Several merchants', link: '/guides/merchants' },
          { text: 'Custom drivers', link: '/guides/custom-drivers' },
        ],
      },
      {
        text: 'Operations',
        items: [
          { text: 'Monitoring', link: '/guides/monitoring' },
          { text: 'Reconciliation and export', link: '/guides/reconciliation' },
          { text: 'Troubleshooting', link: '/troubleshooting' },
        ],
      },
      {
        text: 'Providers',
        items: [
          { text: 'Support by provider', link: '/provider-support' },
          { text: 'Verification status', link: '/verification-status' },
          { text: 'eSewa', link: '/providers/esewa' },
          { text: 'Khalti', link: '/providers/khalti' },
          { text: 'IME Pay', link: '/providers/imepay' },
          { text: 'connectIPS', link: '/providers/connectips' },
          { text: 'Fonepay', link: '/providers/fonepay' },
          { text: 'NepalPay QR', link: '/providers/nepalpayqr' },
          { text: 'Bank cards (Cybersource)', link: '/providers/cybersource-banks' },
          { text: 'Himalayan Bank', link: '/providers/himalayan-bank' },
          { text: 'Nabil Bank', link: '/providers/nabil-bank' },
          { text: 'MyPay', link: '/providers/mypay' },
          { text: 'Nepal Payment Solution', link: '/providers/nps' },
          { text: 'Hamro Pay', link: '/providers/hamropay' },
          { text: 'SmartChoice (SCT)', link: '/providers/sct' },
          { text: 'Other wallets', link: '/providers/other-wallets' },
          { text: 'NCHL NPI (not supported)', link: '/providers/npi' },
        ],
      },
      {
        text: 'Reference',
        items: [
          { text: 'Commands', link: '/reference/commands' },
          { text: 'Events', link: '/reference/events' },
          { text: 'Statuses', link: '/reference/statuses' },
          { text: 'Upgrade guide', link: '/upgrade' },
          { text: 'Versioning', link: '/versioning' },
        ],
      },
    ],
  },
})
