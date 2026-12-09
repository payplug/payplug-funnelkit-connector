=== Payplug for FunnelKit One-Click Upsell ===
Contributors: PayPlug
Tags: payplug, funnelkit, upsell, woocommerce, payment
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.2
Requires Plugins: woocommerce
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets FunnelKit One-Click Upsells charge the saved card of a Payplug payment, without asking the customer to enter their card again.

== Description ==

FunnelKit One-Click Upsells (the WFOCU engine of FunnelKit Funnel Builder Pro) only works with the payment gateways it knows about. This plugin connects the Payplug card gateway to that engine, so that a customer who accepts an upsell offer after checkout is charged on the card they just used, in one click.

It is standalone: it does not modify FunnelKit or the Payplug for WooCommerce plugin. It hooks into their extension points.

**How it works**

1. **Card saved on the first payment.** The parent payment is created with card saving and 3-D Secure forced, so that the following upsell charge can be a merchant-initiated payment.
2. **Funnel started when the customer comes back from the payment page.**
3. **Payment notification held while the funnel runs** (FunnelKit "batching" order mode), then replayed once the funnel is over.
4. **Upsell charge** on the saved card through the Payplug API client of the Payplug for WooCommerce plugin, and refund of an upsell charge from the order screen.
5. **Display fixes** for two generic CSS rules of the FunnelKit checkout that hide the card scheme icons and show stray radio buttons in the Payplug widget.
6. **Double-click guard.** A double click on "Place order" no longer creates two payments for one order.

**Requirements**

* WooCommerce.
* The Payplug for WooCommerce plugin, with card payments and one-click payments enabled, using the integrated payment form.
* FunnelKit Funnel Builder Pro with One-Click Upsells. FunnelKit keeps a fixed list of supported gateways. The `payplug` gateway must be on that list, otherwise this plugin stays inactive. Check with FunnelKit that your version includes Payplug.

FunnelKit Funnel Builder Pro is a commercial product sold by its publisher and is not included.

**Known limitations**

* The "Hosted Fields" presentation of the Payplug plugin is not supported.
* Upsell charges are merchant-initiated. A card that requires strong authentication for such a payment is declined and the offer is declined without any charge.

**Third-party services**

This plugin does not contact any external service itself. Payments are made through the Payplug API by the Payplug for WooCommerce plugin, under Payplug's terms and privacy policy: https://www.payplug.com/

Payplug and FunnelKit are trademarks of their respective owners. This plugin is not endorsed by FunnelKit.

== Installation ==

1. Install and activate WooCommerce, Payplug for WooCommerce and FunnelKit Funnel Builder Pro with One-Click Upsells.
2. In the Payplug settings, use the integrated payment form and enable one-click payments.
3. Upload and activate this plugin.
4. In FunnelKit, create a One-Click Upsell funnel and test it in test mode with a Payplug test card.

== Frequently Asked Questions ==

= Nothing happens. =

FunnelKit One-Click Upsells or Payplug for WooCommerce is not active, or your FunnelKit version does not list the `payplug` gateway as supported.

= Where are the logs? =

In WooCommerce > Status > Logs, in the FunnelKit One-Click Upsell logs, lines starting with "PayPlug FK connector:".

== Changelog ==

= 1.2.2 =
* Fix: a double click on "Place order" could create two payments for one order and make the upsell fail.
* User-facing texts and log messages in English.
* Plugin renamed "Payplug for FunnelKit One-Click Upsell".
