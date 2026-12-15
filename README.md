# Site Failure Alerts for Magento 2

The failures that cost the most make no noise. The store opens, uptime is green — and cron has not
run since the server was moved, so prices are not reindexed and no order confirmation has gone out
since Tuesday; or the payment gateway's callback stopped reaching the store and orders pile up in
"Pending Payment". Nobody notices until a customer complains.

Site Failure Alerts checks every 15 minutes and e-mails you when:

- **Cron stopped** (or never ran), or **many cron jobs end in error / are missed**.
- **The store stopped taking orders** — for the hours you choose (only for stores that actually sell:
  at least 3 orders in the last 30 days).
- **Paid orders are left in "Processing"** for more than the days you choose.
- **Orders are stuck in "Pending Payment"** — the gateway's answer is not arriving.
- **Order confirmation e-mails were not sent.**
- **Indexers need a reindex** — prices, stock or search results are going stale.
- **The home page is blank, in maintenance or not answering.**
- **A new admin user appears** — the classic sign of a break-in.

One e-mail when something goes wrong, one when it is back to normal. Open problems also show in the
admin's system messages — because if e-mail is what broke, an e-mail cannot tell you.

**And if cron itself stops?** Then nothing run by cron can notice. So at most once every 15 minutes
an ordinary storefront request looks at when cron last ran (after the response has been sent) and
runs the checks only when cron has gone quiet.

## Install

```bash
composer require agency-resource-keeper/module-site-failure-alerts
bin/magento module:enable AgencyResourceKeeper_SiteFailureAlerts
bin/magento setup:upgrade
bin/magento sitefailurealerts:check --test-mail
```

Settings: **Stores → Configuration → Advanced → Site Failure Alerts**.
`bin/magento sitefailurealerts:status` shows what each check reads right now.

## Privacy

The checks count rows and read dates only — never names, addresses, amounts or the content of any
order. The module calls no outside service: the only request it makes is to your own home page,
and the only thing that leaves the store is the alert e-mail.

## What it does not do

It watches one store with fixed thresholds you choose. It does not learn what is normal for each
store, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client stores?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after — Magento, WordPress, Laravel, Drupal or any PHP — against its own normal, and gives your team
one prioritised list: what needs a person now, what can wait, and what can be left alone.

## Requirements

Magento Open Source / Adobe Commerce 2.4.4+ or Mage-OS, PHP 8.1+.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [Magento 2 cron not running: the store looks fine, the work behind it stopped](https://www.ark-manager.com/magento-cron-not-running/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)
