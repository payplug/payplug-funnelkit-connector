# Changelog — PayPlug × FunnelKit One-Click Upsell Connector

## 1.2.2

### Packaging for the WordPress.org release

- Plugin name is now "Payplug for FunnelKit One-Click Upsell" (FunnelKit is a third-party trademark, so the name follows the "X for Y" form). The WordPress.org slug, the folder of the store zip and the text domain are `payplug-for-funnelkit-one-click-upsell`; the main file keeps its name `payplug-funnelkit-connector.php`.
- If the older GitHub copy (folder `payplug-funnelkit-connector/`) is active, this copy stays inactive and shows a notice, instead of declaring the same functions twice.
- `Requires Plugins: woocommerce` header.
- `readme.txt` in WordPress.org format.
- `bin/build-wporg-zip.sh` builds a clean zip (no `.env`, no `mu-plugins/`, no dev files); `bin/` and `dist/` are left out of the CI zips.

### Unit tests

- PHPUnit tests in `tests/` (24 tests, no WordPress needed), run with `composer test`. They are left out of the release zips.

### Texts translated to English

- Plugin header description, every translatable string (admin notice, order notes, upsell error messages) and every `PayPlug FK connector:` log message.
- Code comments are left in French (not user-facing). The text domain is unchanged.

### Fix: double click on "Place order" no longer creates two payments

With the Payplug integrated payment form, a double click on the checkout button ran the checkout request twice: two orders, two Payplug payments, the second payment id overwriting the order's transaction id, and an upsell reading the wrong payment (reproduced on FunnelKit checkout: orders #102 paid and #103 unpaid).

Cause: the Payplug module intercepts the form submit before WooCommerce (`stopImmediatePropagation`), so WooCommerce's `.processing` guard never runs, and it relies only on the `blockUI` overlay to stop a second click. FunnelKit's checkout CSS hides that overlay (`body #wfacp_checkout_form .blockUI.blockOverlay { display: none; }`), so the button stays clickable.

Fix, two independent layers, no change to the Payplug module:

- Browser: a second form submit within 1.5 seconds is swallowed before the Payplug validation runs (a second validation while the first payment is being paid left the page stuck), and `IntegratedPayment.getPayment()` is wrapped; a second call within 10 seconds is ignored unless the first attempt ended in an error (payment error, failed request, WooCommerce checkout error, page shown again from the browser history). The patch is retried for 20 seconds if `IntegratedPayment` is defined after the script.
- Server: a short lock per customer session and cart on `woocommerce_checkout_process` refuses a second Payplug checkout request while the first one runs; released at the end of the request. Only the lowest lock id wins, a refused request deletes its own row, and a row older than 2 minutes is ignored (a killed worker never blocks a customer). The posted payment method is read with `wc_get_post_data_by_key()` (no direct `$_POST` access).
- The inline script and style are registered with `wp_register_script()` / `wp_add_inline_script()` and `wp_register_style()` / `wp_add_inline_style()` (WordPress.org review). Requires WordPress 5.7.

### Review fixes (PR review)

- Upsell charge: a lock per order and offer (same lock table as the Payplug module, key `fkup_<order>_<offer>`) is taken before the charge and released in `finally`, so a double click or a replayed request on "Accept offer" cannot charge the saved card twice. A request that does not get the lock is declined without any charge attempt. The Payplug module's own lock protects an existing payment id (IPN and return), not the creation of this charge.
- IPN hold: the hold now depends on the 30 minute transient only (`PAYPLUG_FK_HOLD_IPN_TTL`), no longer on the permanent `_wfocu_funnel_id` meta. The status change to "funnel running" happens only after the payment of the order is read again at Payplug and is paid; the unauthenticated notification body is used only to find the order.
- Live payment confirmation: the Payplug payment must match the order (order id, currency, amount) before the order is completed, and the completion takes the same lock as the module's IPN processing (key: the payment id). If the IPN is still running after 3 seconds, the order is completed here anyway, so the customer still reaches the offer.
- Upsell refund: `process_refund_offer()` checks the same nonce (`wfocu_admin_refund_offer`, field `nonce`) and capability (`manage_woocommerce`) as FunnelKit's refund AJAX handler, and reads each posted value with `sanitize_text_field( wp_unslash() )`. Tested with a real refund of an upsell charge on the Payplug QA platform.
- Inline style and script are registered with the WordPress enqueue API (`wp_add_inline_style`, `wp_add_inline_script`).
- The unit tests run in CI (`unit-tests` job in `.github/workflows/ci.yml`).

### Fix: restore the validated 1.2.1 code as the baseline of `develop`

`develop` (1.0.0) and the later 1.3.x line contain review changes that were never exercised end to end. In the QA test environment (FunnelKit Funnel Builder 3.17.1 with its native PayPlug compatibility, FunnelKit Pro 3.16.1-fix-fb-9555, PayPlug module 3.2.0 QA, round amounts, test card), the customer was **not** sent to the upsell offer with most of those versions, while the 1.2.1 code reached the offer every time.

| Code under test | Runs that reached the offer page |
|---|---|
| 1.2.1 (this PR), single click | 2 / 2 |
| `develop` 1.0.0, single click | 0 / 2 |
| 1.3.x line, English package, single click | 1 / 1 |
| merge of `develop` with the 1.3.x line (several variants, single and double click) | 0 / 7 |

Failures end on the FunnelKit thank-you page ("payment not completed, funnel not started" in the connector log, or the funnel initiated by FunnelKit's own PayPlug compatibility before the connector's return handler) or stay on the checkout page. The sample is small, but it is consistent, and 1.2.1 is the code that was validated end to end on 14 and 16 September.

This PR puts the validated 1.2.1 code back (main file and `includes/` class). No other file is touched.

Première version fonctionnelle : One-Click Upsell FunnelKit opérationnel de
bout en bout avec la passerelle carte PayPlug, validé en environnement QA
(client connecté le 14/09/2026, checkout invité le 16/09/2026 — voir
SPEC-TECHNIQUE.md §13). Implémentée en un seul jet, en cinq mécanismes :

1. **Tokenisation forcée au paiement parent** — `save_card` et `force_3ds`
   forcés sur le paiement initial (même combinaison que le module pour les
   abonnements), pour que la charge d'upsell suivante soit un MIT
   (`initiator=MERCHANT`) exempté de SCA. Clé de session WFOCU (`wfocu-si`)
   ajoutée au `return_url` pour retrouver le funnel au retour de paiement.
2. **Initiation du funnel au retour de la page de paiement** — rattrapage
   manuel de la sélection d'offre (`WFOCU_Public::maybe_redirect_to_upsell()`)
   sur la page order-received, avec confirmation en direct auprès de PayPlug
   si l'IPN n'est pas encore arrivée.
3. **Gel puis rejeu de l'IPN** pendant le déroulé du funnel en mode
   "batching", pour éviter qu'une notification asynchrone ne vienne
   perturber la commande parente en cours de funnel.
4. **Classe de charge PayPlug pour le moteur WFOCU**
   (`WFOCU_Gateway_Integration_Payplug`) : jeton de carte (client connecté ou
   alias invité), débit de l'offre (nouvelle commande ou batching) avec
   verrou anti-double-débit, remboursement, affichage admin.
5. **Correctifs CSS** des deux conflits entre le checkout FunnelKit et le
   widget de paiement intégré PayPlug (icônes de schéma de carte masquées à
   tort, boutons radio internes affichés à tort).

Dépendance restante bloquante côté FunnelKit : `payplug` doit être ajouté à
la liste blanche codée en dur de `WFOCU_Gateways::get_supported_gateways()`
(funnel-builder-pro v3.14.0) — non fonctionnel tant que ce n'est pas fait
côté éditeur.
