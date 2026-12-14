# Payplug for FunnelKit One-Click Upsell

**Turn every order into an extra sale** — with zero friction for your
customer, and zero risk for you.

This connector links the **PayPlug** module for WooCommerce with
**FunnelKit's One-Click Upsells**: once installed, your customers can accept
a complementary offer right after checkout in **a single click**, without
re-entering their card details — the same experience you'd expect from
Amazon.

## Why it matters for you

- **A higher average order value, with no extra sales effort.** The offer
  appears right after payment, exactly when the customer is most engaged —
  and accepting it takes one click.
- **Zero friction for the customer.** No new card form, no new payment page
  to load: the additional purchase is instant.
- **Works just as well for logged-in customers as for guests.** The
  connector handles both cases seamlessly — guest checkout being the most
  common case on this kind of sales funnel.
- **Secure from end to end.** The initial payment carries the strong
  authentication (3-D Secure); the one-click purchase that follows is a
  secure, merchant-initiated charge, fully tracked — never a silent double
  charge. If that charge fails, the offer is simply declined, cleanly.
- **No extra card data for you to manage.** The connector never stores any
  card, key, or secret of its own: it only reuses the PayPlug payment system
  already installed and configured on your store.

## How it works, in a nutshell

1. The customer pays for their order as usual, with their card.
2. A complementary offer is shown to them right after.
3. They click **"Accept offer"** — that's it. No card to re-enter, no
   redirect to a new payment page.
4. The second purchase is charged automatically to the same card, securely.

## Requirements

To work, this connector needs two things that are either already in place on
your store or easy to activate:

| # | Requirement | Note |
|---|---|---|
| 1 | **FunnelKit Funnel Builder**, with the **One-Click Upsells** module (paid add-on) | Provides the post-purchase offer engine |
| 2 | **PayPlug module for WooCommerce**, with card payments enabled, and the **"One Click Payment"** permission active on your PayPlug account | Contact your PayPlug representative if this permission isn't active on your account yet |

Technical compatibility: WordPress 5.7 or later, WooCommerce 5.5 or later, PHP 7.2 or later.

## Installation

1. Upload the plugin folder to `wp-content/plugins/` (from WordPress.org: `payplug-for-funnelkit-one-click-upsell/`; from GitHub: `payplug-funnelkit-connector/`). Only one of the two can be active; if the GitHub copy is active, the WordPress.org copy stays inactive and shows a notice
   on your WordPress install.
2. Activate **"Payplug for FunnelKit One-Click Upsell"** from the
   **Plugins** menu.
3. That's it: PayPlug automatically appears as an available payment method
   for your One-Click Upsells offers, no extra setting to check.

No API key to enter, no account to create: the connector directly reuses the
configuration already set up on your PayPlug module.

## What the customer sees (and doesn't see)

- **What they see:** a complementary offer after their purchase, acceptable
  in one click.
- **What they never see:** a new card form, a redirect to a payment page, or
  any sign that their card is being reused behind the scenes — the whole
  experience stays seamless, without interrupting their journey.

## Security and payments — questions we get asked

**Does the customer need to opt in to save their card?**
No — the connector handles this automatically on the first payment, with no
checkbox and no account required, so the next offer can be charged without a
new card entry.

**What happens if the bank declines the second charge?**
The offer is simply declined — cleanly, with no double charge and no visible
error for the customer. They continue their journey as normal.

**Does the connector modify the PayPlug module or FunnelKit?**
No, never. It hooks on top of both, without touching a single file of either
extension — so your PayPlug and FunnelKit updates stay safe from any
conflict with this connector.

## Current status

The full journey (payment → offer → one-click acceptance → charge) has been
**validated end-to-end multiple times in a test environment**, for both
logged-in and guest customers.

**Before going live**, one item remains on FunnelKit's side: they need to add
PayPlug to their list of supported gateways — a minor change on their end,
already identified. Until then, the connector stays installed but inactive,
with no impact whatsoever on your store's normal operation.

## Monitoring and troubleshooting

If you ever need to check what happened, every action the connector takes is
logged under **WooCommerce > Status > Logs**, prefixed with
`PayPlug FK connector:`, right next to the FunnelKit logs — making it easy to
trace an order's journey if a question comes up.

## QA / Production switch (for technical teams)

For development and QA purposes, `mu-plugins/payplug-env-switch.php` lets you
switch the PayPlug SDK between test and production environments without
touching any code.

## Uninstallation

Simply deactivate and delete the plugin: it stores no persistent option and
leaves no trace in your PayPlug or FunnelKit configuration.

## Contribution and release

- **Pull requests target `develop`**, never `main`. Do not push directly to `develop` or `main`. Branch from `develop` (for example `feature/PRE-xxxx_description`).
- The CI (`.github/workflows/ci.yml`) builds the installable zip: QA from `develop` and `release/**`, production from `main`. It reads the version from `define('PAYPLUG_FK_VERSION', ...)`; the plugin header `Version:` must match it.
- **WordPress.org release:** the CI zip contains a baked `.env` and `mu-plugins/`, which WordPress.org does not accept. Build the clean zip with `bin/build-wporg-zip.sh` (output: `dist/payplug-funnelkit-connector-<version>.zip`), check the `Contributors:` and `Tested up to:` lines of `readme.txt`, and submit that zip.
- Release checklist: bump the version in the plugin header **and** in `PAYPLUG_FK_VERSION`, update `CHANGELOG.md`, merge to `main` through a reviewed pull request, take the production zip from the CI.
- Test with the PayPlug module QA build, round amounts, and one click on "Place order" per test.

## Unit tests

`tests/` holds PHPUnit tests that run without WordPress, on small doubles of WordPress, WooCommerce, FunnelKit and the Payplug module (`tests/bootstrap.php`). They cover the lock, the server-side double-submit guard, the live payment confirmation, the upsell charge lock and the refund checks.

```bash
composer install
composer test
```

They check the connector logic only. They do not replace a real checkout and upsell test on a QA site. The IPN hold (`payplug_fk_maybe_hold_ipn`) reads `php://input` and is not covered.
