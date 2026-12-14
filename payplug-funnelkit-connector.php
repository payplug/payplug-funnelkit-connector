<?php
/**
 * Plugin Name:       Payplug for FunnelKit One-Click Upsell
 * Plugin URI:        https://www.payplug.com/
 * Description:       Standalone connector that lets FunnelKit One-Click Upsells (WFOCU engine) charge the saved card of a PayPlug payment. It does not modify the PayPlug module: it hooks into the extension points of FunnelKit and of the PayPlug module.
 * Version:           1.2.2
 * Author:            PayPlug
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP:      7.2
 * Requires at least: 5.7
 * Requires Plugins:  woocommerce
 * Text Domain:       payplug-for-funnelkit-one-click-upsell
 *
 * ---------------------------------------------------------------------------
 *  JOURNAL — validé de bout en bout en environnement QA le 14/09/2026
 *  (paiement parent -> tokenisation -> redirection offre -> acceptation ->
 *  débit MIT), 2 parcours complets consécutifs réussis, client connecté.
 *  Voir SPEC-TECHNIQUE.md §13 pour le détail des bugs trouvés et corrigés
 *  pendant cette campagne.
 *  Le 16/09/2026 : checkout invité validé de bout en bout, et deux conflits
 *  CSS avec le checkout FunnelKit corrigés (mécanisme 5 ci-dessous). Voir
 *  SPEC-TECHNIQUE.md §13.4.
 * ---------------------------------------------------------------------------
 *
 * ---------------------------------------------------------------------------
 *  ARCHITECTURE
 * ---------------------------------------------------------------------------
 *  Un upsell one-click a besoin de QUATRE mécanismes, pas seulement d'une
 *  classe de charge :
 *
 *   1. TOKENISATION FORCÉE AU PAIEMENT PARENT
 *      Le moteur d'upsell rejoue un paiement sur la carte du paiement
 *      initial : cette carte doit donc être enregistrée dès le checkout,
 *      sans dépendre d'une case cochée par le client ni d'un compte.
 *      Filtre `payplug_gateway_payment_data` -> save_card=true +
 *      force_3ds=true (exactement ce que fait le module pour les
 *      abonnements, cf. PayplugGateway::process_payment()).
 *      force_3ds sur le paiement parent = l'authentification est portée par
 *      la 1re transaction, la charge d'upsell suivante est un MIT
 *      (initiator=MERCHANT) exempté de SCA.
 *
 *   2. INITIATION DU FUNNEL AU RETOUR DE LA PAGE DE PAIEMENT
 *      Le flux PayPlug par défaut est une redirection : l'IPN (sans session)
 *      peut compléter la commande avant le retour navigateur, et le funnel
 *      ne démarrerait jamais. On ajoute donc `wfocu-si` (clé de session
 *      WFOCU) au `hosted_payment.return_url`, et on initie le funnel sur la
 *      page order-received.
 *
 *   3. GEL DE L'IPN PENDANT LE FUNNEL (mode "batching")
 *      Meta `_wfocu_payplug_hold_ipn` + transient 5 min, hook sur
 *      `woocommerce_api_paypluggateway` en priorité -1, puis rejeu différé
 *      via `wfocu_after_normalize_order_status` en repassant la ressource à
 *      PayplugResponse::process_payment().
 *
 *   4. LA CHARGE DE L'OFFRE (classe WFOCU_Gateway) -> includes/
 *
 *   5. CONFLITS CSS ENTRE LE CHECKOUT FUNNELKIT ET LE WIDGET PAYPLUG
 *      Deux règles CSS génériques de FunnelKit checkout (wfacp-form.min.css /
 *      wfacp_combined.min.css) entrent en conflit avec le widget de paiement
 *      intégré PayPlug, constaté en test et confirmé par inspection du CSS
 *      calculé en direct :
 *        a) `span:empty { display: none; }` masque par effet de bord les
 *           icônes de schéma de carte (CB/Visa/Mastercard), des `<span></span>`
 *           vides stylés uniquement par `background-image` ;
 *        b) une règle plus spécifique que celle de PayPlug restyle TOUS les
 *           `input[type="radio"]` de la page en cercles visibles, y compris
 *           ceux que PayPlug masque volontairement pour la sélection de
 *           schéma de carte (la sélection se fait en cliquant les icônes).
 *      Correctif attendu côté FunnelKit : une classe de compatibilité comme
 *      celles fournies pour Stripe/WooCommerce Payments — mais
 *      `WFACP_Plugin_Compatibilities::register()` est une coquille vide en
 *      3.16.x (vérifié : leur système de compat checkout est en réalité un
 *      tableau fermé de fichiers, pas un point d'extension ouvert). On ne
 *      peut donc pas s'y accrocher proprement : on force nous-mêmes le CSS
 *      avec `!important`, sur `wp_head`. Injecté sur tout le front (pas de
 *      détection de page checkout : trop fragile face aux différents
 *      templates FunnelKit) mais totalement inoffensif ailleurs — les
 *      sélecteurs ne visent que le balisage propre au widget PayPlug
 *      (`.IntegratedPayment_scheme`), absent de toute page qui ne l'affiche
 *      pas.
 *
 * ---------------------------------------------------------------------------
 *  DÉPENDANCE RESTANTE CÔTÉ FUNNELKIT (bloquant, vérifié dans leur code)
 * ---------------------------------------------------------------------------
 *  funnel-builder-pro v3.14.0,
 *  modules/one-click-upsells/includes/class-wfocu-gateways.php
 *  ::get_supported_gateways() : le filtre public
 *  `wfocu_wc_get_supported_gateways` n'alimente que la map id->classe, puis
 *  le résultat est `array_intersect()` avec une liste blanche codée en dur
 *  et non filtrable (qui liste nommément les passerelles déjà intégrées).
 *  `payplug` n'y est pas -> notre entrée est supprimée.
 *  => FunnelKit doit ajouter 'payplug' à ce tableau (1 ligne chez eux).
 *  Tant que ce n'est pas fait, tester en patchant localement ce tableau.
 * ---------------------------------------------------------------------------
 */

if (!defined('ABSPATH')) {
    exit;
}

// This plugin used to be installed from GitHub in the folder
// `payplug-funnelkit-connector/`. WordPress.org ships it in the folder
// `payplug-for-funnelkit-one-click-upsell/`. If the older folder is active,
// this copy stays inactive (it loads first) instead of declaring the same
// functions twice, which would be a fatal error on the old copy. The whole
// code below is inside the `if`: PHP declares the functions written at the top
// level of a file when it compiles it, even after a `return`.
$payplug_fk_other_copy = 'payplug-funnelkit-connector/payplug-funnelkit-connector.php';
$payplug_fk_skip       = plugin_basename(__FILE__) !== $payplug_fk_other_copy
    && (in_array($payplug_fk_other_copy, (array) get_option('active_plugins', []), true)
        || array_key_exists($payplug_fk_other_copy, (array) get_site_option('active_sitewide_plugins', [])));
unset($payplug_fk_other_copy);

if ($payplug_fk_skip) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-warning"><p><strong>Payplug for FunnelKit One-Click Upsell</strong>: ';
        echo esc_html__('Another copy of this plugin is already active (folder payplug-funnelkit-connector). Deactivate and delete that copy, then activate this one.', 'payplug-for-funnelkit-one-click-upsell');
        echo '</p></div>';
    });
}

if (!$payplug_fk_skip) {

if (!defined('PAYPLUG_FK_VERSION')) {
    define('PAYPLUG_FK_VERSION', '1.2.2');
}

/**
 * Id de la passerelle carte PayPlug : la seule qui tokenise (supports 'tokenization'),
 * donc la seule éligible aux One-Click Upsells.
 */
if (!defined('PAYPLUG_FK_CARD_GATEWAY_ID')) {
    define('PAYPLUG_FK_CARD_GATEWAY_ID', 'payplug');
}

/** Meta / transient de gel de l'IPN pendant le déroulé du funnel. */
if (!defined('PAYPLUG_FK_HOLD_IPN_META')) {
    define('PAYPLUG_FK_HOLD_IPN_META', '_wfocu_payplug_hold_ipn');
}

// How long an IPN can be held while the funnel runs (seconds). After that the
// module processes it normally, so a notification is never held indefinitely.
if (!defined('PAYPLUG_FK_HOLD_IPN_TTL')) {
    define('PAYPLUG_FK_HOLD_IPN_TTL', 30 * MINUTE_IN_SECONDS);
}

/**
 * Vérifie que les deux dépendances sont actives.
 *
 * FunnelKit One-Click Upsells est livré soit par funnel-builder-pro (offre
 * actuelle), soit par l'ancien addon woofunnels-upstroke-one-click-upsell.
 *
 * @return bool
 */
function payplug_fk_dependencies_met()
{
    if (!class_exists('WFOCU_Gateway') || !function_exists('WFOCU_Core')) {
        return false;
    }

    return class_exists('\\Payplug\\PayplugWoocommerce\\Gateway\\PayplugGateway');
}

/**
 * Enregistre PayPlug auprès du moteur d'upsell FunnelKit (map id -> classe).
 *
 * @param array $gateways
 *
 * @return array
 */
function payplug_fk_register_supported_gateway($gateways)
{
    if (!is_array($gateways)) {
        $gateways = [];
    }
    $gateways[PAYPLUG_FK_CARD_GATEWAY_ID] = 'WFOCU_Gateway_Integration_Payplug';

    return $gateways;
}

/**
 * Journalisation : logs FunnelKit si dispo, sinon logs PayPlug.
 *
 * @param string $message
 */
function payplug_fk_log($message)
{
    $message = 'PayPlug FK connector: ' . $message;

    if (function_exists('WFOCU_Core') && isset(WFOCU_Core()->log) && is_object(WFOCU_Core()->log)) {
        WFOCU_Core()->log->log($message);

        return;
    }
    if (class_exists('\\Payplug\\PayplugWoocommerce\\Gateway\\PayplugGateway')) {
        \Payplug\PayplugWoocommerce\Gateway\PayplugGateway::log($message);
    }
}

/**
 * Récupère l'instance vivante de la passerelle carte PayPlug, client API prêt.
 *
 * @return \Payplug\PayplugWoocommerce\Gateway\PayplugGateway|null
 */
function payplug_fk_get_gateway()
{
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return null;
    }

    $all = WC()->payment_gateways()->payment_gateways();
    if (!isset($all[PAYPLUG_FK_CARD_GATEWAY_ID])
        || !$all[PAYPLUG_FK_CARD_GATEWAY_ID] instanceof \Payplug\PayplugWoocommerce\Gateway\PayplugGateway) {
        return null;
    }

    $gateway = $all[PAYPLUG_FK_CARD_GATEWAY_ID];

    // init_payplug() est publique et idempotente : (re)configure le SDK.
    if (empty($gateway->payplug_api)) {
        $gateway->init_payplug();
    }

    return $gateway;
}

/**
 * Le funnel tourne-t-il en mode "batching" (items ajoutés à la commande
 * parente) plutôt qu'en création d'une nouvelle commande par offre ?
 *
 * @return bool
 */
function payplug_fk_is_batching_on()
{
    if (!function_exists('WFOCU_Core')) {
        return false;
    }

    return 'batching' === WFOCU_Core()->funnels->get_funnel_option('order_behavior');
}

/* =========================================================================
 *  1. TOKENISATION FORCÉE + wfocu-si SUR LE PAIEMENT PARENT
 * ========================================================================= */

/**
 * Sur le paiement parent d'une commande à laquelle un funnel est attaché :
 *
 *  - force l'enregistrement de la carte (`save_card`) même si le client n'a
 *    rien coché et même s'il est invité (le module ne pose `allow_save_card`
 *    que pour un client connecté ayant opté ; insuffisant pour un funnel) ;
 *  - force le 3-D Secure sur cette première transaction, pour que la charge
 *    d'upsell suivante soit un MIT exempté de SCA ;
 *  - ajoute `wfocu-si` au return_url pour que la session WFOCU soit
 *    retrouvée au retour de la page de paiement (cf. mécanisme 2).
 *
 * Ne touche ni les paiements par token (upsell, renouvellement d'abonnement),
 * ni les commandes sans funnel, ni les autres moyens de paiement.
 *
 * @param array              $payment_data
 * @param int                $order_id
 * @param array              $customer_details
 * @param mixed              $address_data
 *
 * @return array
 */
function payplug_fk_prepare_parent_payment($payment_data, $order_id, $customer_details = [], $address_data = null)
{
    if (!payplug_fk_dependencies_met() || !is_array($payment_data)) {
        return $payment_data;
    }

    // Paiement rejouant une carte enregistrée (upsell, renouvellement) : rien à faire.
    if (isset($payment_data['payment_method'])) {
        return $payment_data;
    }

    $order = wc_get_order($order_id);
    if (!$order instanceof \WC_Order || PAYPLUG_FK_CARD_GATEWAY_ID !== $order->get_payment_method()) {
        return $payment_data;
    }

    // Un funnel est-il attaché à cette session de checkout ?
    if (!WFOCU_Core()->data->is_funnel_exists()) {
        return $payment_data;
    }

    // L'intégration PayPlug doit être cochée dans les réglages OCU.
    $integration = WFOCU_Core()->gateways->get_integration(PAYPLUG_FK_CARD_GATEWAY_ID);
    if (!$integration instanceof WFOCU_Gateway || !$integration->is_enabled($order)) {
        return $payment_data;
    }

    // Tokenisation forcée : même combinaison que le module pour les abonnements.
    $payment_data['allow_save_card'] = false;
    $payment_data['save_card']       = true;
    $payment_data['force_3ds']       = true;

    // Session WFOCU transportée dans le return_url.
    //
    // PIÈGE CORRIGÉ (constaté en test : deux fichiers de session WFOCU
    // différents créés pour UNE SEULE visite de checkout, à la même minute —
    // l'un contenant `funnel_id`, l'autre non). La page checkout FunnelKit
    // déclenche plusieurs appels AJAX quasi simultanés
    // (`update_order_review`, `payplug_create_order`, `bwfan_insert_abandoned_cart`…).
    // `WFOCU_Core()->data->get_transient_key()` régénère une clé fraîche si
    // CETTE requête AJAX précise (celle qui crée le paiement) n'a pas trouvé
    // le `wfocu_si` existant via WC()->session — même si le cookie navigateur
    // est correct. On lit donc le cookie DIRECTEMENT, qui est la seule source
    // fiable partagée par toutes les requêtes du même navigateur.
    $session_key = isset($_COOKIE['wfocu_si']) ? sanitize_text_field(wp_unslash($_COOKIE['wfocu_si'])) : '';
    if (empty($session_key)) {
        $session_key = WFOCU_Core()->data->get_transient_key();
    }

    if (isset($payment_data['hosted_payment']['return_url']) && !empty($session_key)) {
        $payment_data['hosted_payment']['return_url'] = add_query_arg(
            ['wfocu-si' => $session_key],
            $payment_data['hosted_payment']['return_url']
        );
    }

    $payment_data['metadata']['fk_funnel'] = (string) WFOCU_Core()->data->get_funnel_id();

    payplug_fk_log(sprintf('Order #%s: card saving and 3-D Secure forced for funnel %s.', $order_id, $payment_data['metadata']['fk_funnel']));

    // Mode batching : on gèle l'IPN le temps du funnel (cf. mécanisme 3).
    if (payplug_fk_is_batching_on()) {
        payplug_fk_lock_ipn($order);
    }

    return $payment_data;
}

/* =========================================================================
 *  2. INITIATION DU FUNNEL AU RETOUR DE LA PAGE DE PAIEMENT
 * ========================================================================= */

/**
 * Sur la page order-received atteinte avec `wfocu-si` : initie le funnel
 * ET redirige physiquement le navigateur vers la page d'offre.
 *
 * Indispensable en flux redirigé : l'IPN PayPlug peut avoir complété la
 * commande côté serveur (sans session), donc le
 * `woocommerce_pre_payment_complete` sur lequel WFOCU s'appuie normalement
 * s'est produit hors navigateur : on rattrape donc l'initiation ici, au
 * retour du client, à partir de la clé de session portée par l'URL.
 *
 * PIÈGE CORRIGÉ (constaté en test, commande réelle : funnel bien attaché en
 * base — `_wfocu_funnel_id` posé, paiement confirmé — mais AUCUNE offre
 * jamais montrée au client) :
 *
 * `WFOCU_Public::maybe_setup_upsell()` (class-wfocu-public.php:375) ne fait
 * QUE deux choses côté "offre" : ajouter un filtre sur
 * `woocommerce_get_checkout_order_received_url` (le callback est
 * `maybe_redirect_to_upsell()`, ligne 218) et déclencher
 * `wfocu_front_init_funnel_hooks`. C'est `maybe_redirect_to_upsell()`
 * lui-même — le CALLBACK du filtre, pas `maybe_setup_upsell()` — qui
 * sélectionne réellement l'offre, pose `current_offer` en session (ligne 252)
 * et calcule l'URL cible.
 *
 * Or ce filtre n'est consulté que si quelque chose RAPPELLE
 * `get_checkout_order_received_url()` PENDANT la requête en cours — ce qui
 * arrive dans le flux synchrone d'une passerelle sur site (WooCommerce
 * l'appelle lui-même pendant `process_checkout()`), mais jamais dans notre
 * cas : le navigateur atterrit directement sur l'URL de retour, une chaîne
 * déjà figée au moment de la création du paiement (mécanisme 1). Personne ne
 * rappelle la fonction filtrée sur cette page : ni le filtre, ni la sélection
 * d'offre qu'il porte, ne s'exécutent jamais. `current_offer` reste vide.
 *
 * Correctif : appeler `maybe_setup_upsell()` (checks d'éligibilité, signal
 * `wfocu_front_init_funnel_hooks`), PUIS appeler nous-mêmes
 * `maybe_redirect_to_upsell( $url_de_repli, $order )` — la méthode publique
 * qui fait le travail réel. Elle retourne soit l'URL de repli inchangée
 * (aucune offre éligible), soit l'URL de l'offre après avoir posé
 * `current_offer`. On compare les deux pour savoir laquelle c'est.
 */

/**
 * Vérifie EN DIRECT auprès de PayPlug si le paiement parent est réellement
 * abouti, et complète la commande nous-mêmes si c'est le cas.
 *
 * Nécessaire quand le navigateur revient sur cette page avant que l'IPN
 * PayPlug n'ait eu le temps d'arriver : l'état local de la commande
 * (`$order->is_paid()`) n'est alors pas encore à jour, alors que le paiement
 * a réellement abouti chez PayPlug quelques secondes plus tôt.
 *
 * @param \WC_Order $order
 *
 * @return bool true si le paiement est confirmé (et la commande complétée)
 */
function payplug_fk_confirm_payment_live($order)
{
    $transaction_id = $order->get_transaction_id();
    if (empty($transaction_id)) {
        return false;
    }

    $gateway = payplug_fk_get_gateway();
    if (null === $gateway || empty($gateway->payplug_api)) {
        return false;
    }

    try {
        $payment = $gateway->payplug_api->payment_retrieve($transaction_id);
    } catch (\Exception $e) {
        payplug_fk_log('confirm_payment_live : ' . $e->getMessage());

        return false;
    }

    if (!$payment || !$payment->__get('is_paid')) {
        return false;
    }

    // The payment must be the one of this order: same order id, currency and
    // amount (in cents) as the order. Otherwise the order is not completed.
    $payment_order_id = isset($payment->metadata['order_id']) ? absint($payment->metadata['order_id']) : 0;
    if ($payment_order_id !== (int) $order->get_id()
        || 0 !== strcasecmp((string) $payment->currency, (string) $order->get_currency())
        || (int) $payment->amount !== (int) round(((float) $order->get_total()) * 100)
    ) {
        payplug_fk_log(sprintf('confirm_payment_live: payment %s does not match order #%s (order id, currency or amount), order not completed.', $transaction_id, $order->get_id()));

        return false;
    }

    // Same lock key as the module's IPN processing (the payment id), so that
    // this completion and a concurrent IPN do not run together. When the IPN
    // holds the lock it is completing the order: wait a few seconds for it.
    // If it is still running after that, the payment is verified as paid and
    // matching the order (above), so the order is completed here anyway:
    // giving up would send the customer to the thank-you page without the
    // offer. payment_complete() below only runs when the order is not paid.
    $lock_id = payplug_fk_try_lock((string) $transaction_id);
    if (false === $lock_id) {
        for ($i = 0; $i < 6; $i++) {
            usleep(500000);
            $fresh = wc_get_order($order->get_id());
            if ($fresh instanceof \WC_Order && $fresh->is_paid()) {
                return true;
            }
        }
        payplug_fk_log(sprintf('confirm_payment_live: IPN of payment %s still running after 3 s, completing order #%s here.', $transaction_id, $order->get_id()));
    }

    try {
        // Reload: the IPN may have completed the order before we got the lock.
        $fresh = wc_get_order($order->get_id());
        if ($fresh instanceof \WC_Order && $fresh->is_paid()) {
            return true;
        }

        // Complète la commande nous-mêmes : mêmes actions que le traitement IPN
        // standard du module (transaction id, metadata, payment_complete()).
        if (class_exists('\\Payplug\\PayplugWoocommerce\\PayplugWoocommerceHelper')) {
            $metadata = \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::extract_transaction_metadata($payment);
            \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::save_transaction_metadata($order, $metadata);
        }

        if (!$order->is_paid()) {
            $order->payment_complete($transaction_id);
        }
    } finally {
        if (false !== $lock_id) {
            payplug_fk_release_lock($lock_id, (string) $transaction_id);
        }
    }

    return true;
}

function payplug_fk_maybe_setup_funnel_on_return()
{
    if (!payplug_fk_dependencies_met() || is_admin()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (empty($_GET['wfocu-si']) || empty($_GET['key'])) {
        return;
    }

    $order_id = 0;
    if (function_exists('is_order_received_page') && is_order_received_page()) {
        $order_id = absint(get_query_var('order-received'));
    }
    if (empty($order_id)) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
    }
    if (empty($order_id)) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order instanceof \WC_Order || PAYPLUG_FK_CARD_GATEWAY_ID !== $order->get_payment_method()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (!$order->key_is_valid(sanitize_text_field(wp_unslash($_GET['key'])))) {
        return;
    }

    // Une offre est déjà en cours : le funnel tourne, ne rien refaire.
    if (!empty(WFOCU_Core()->data->get_current_offer())) {
        return;
    }

    // IMPORTANT : capturer l'URL de repli ET le compteur d'action AVANT tout
    // appel susceptible de déclencher payment_complete() (donc le filtre
    // `woocommerce_get_checkout_order_received_url` et
    // `wfocu_front_init_funnel_hooks`) — que ce soit notre propre
    // confirmation en direct (payplug_fk_confirm_payment_live, ci-dessous)
    // ou maybe_setup_upsell() elle-même.
    //
    // PIÈGE CORRIGÉ (constaté en test, deux fois) :
    //  1) WC_Order::get_checkout_order_received_url() applique
    //     INCONDITIONNELLEMENT le filtre à chaque appel. Si on capture
    //     $fallback_url APRÈS que ce filtre a été ajouté (par
    //     maybe_setup_upsell() OU par le payment_complete() interne à
    //     confirm_payment_live), $fallback_url vaut déjà l'URL de l'offre —
    //     la comparaison avec $destination conclut alors à tort "aucune
    //     offre".
    //  2) payment_complete() (appelé par confirm_payment_live quand l'IPN
    //     n'est pas encore arrivé) déclenche lui-même
    //     `woocommerce_pre_payment_complete` -> WFOCU_Public::maybe_setup_upsell()
    //     -> fire `wfocu_front_init_funnel_hooks`, EN AMONT de notre propre
    //     appel. Si $hooks_before est capturé APRÈS cet effet de bord, le
    //     compteur inclut déjà ce déclenchement : $funnel_initiated calculé
    //     ensuite vaut à tort false, et le code sort avant même de tenter la
    //     redirection.
    $fallback_url = $order->get_checkout_order_received_url();
    $wfocu_public  = WFOCU_Public::get_instance();
    $hooks_before  = did_action('wfocu_front_init_funnel_hooks');

    // Le paiement parent doit être abouti.
    //
    // Le navigateur revient sur cette page quelques secondes seulement après
    // "Place Order" — souvent AVANT que l'IPN PayPlug n'ait eu le temps
    // d'arriver et de faire passer la commande à `is_paid()`. Se fier
    // uniquement à l'état local de la commande fait donc abandonner un
    // paiement qui, en réalité, vient d'aboutir chez PayPlug (vérifié :
    // l'API confirme is_paid=true et un alias de carte quelques secondes
    // après ce rejet). On vérifie donc l'état réel EN DIRECT auprès de
    // PayPlug avant d'abandonner, et on complète nous-mêmes la commande si
    // elle est en fait payée.
    if (!$order->is_paid() && 'wfocu-pri-order' !== $order->get_status()) {
        if (payplug_fk_confirm_payment_live($order)) {
            payplug_fk_log(sprintf('Order #%s: payment confirmed live with PayPlug (IPN not received yet).', $order_id));
        } else {
            payplug_fk_log(sprintf('Customer return on order #%s: payment not completed, funnel not started.', $order_id));

            return;
        }
    }

    payplug_fk_log(sprintf('Customer return on order #%s: starting the funnel.', $order_id));

    $wfocu_public->maybe_setup_upsell($order_id);

    $funnel_initiated = did_action('wfocu_front_init_funnel_hooks') > $hooks_before;

    if ($funnel_initiated && payplug_fk_is_batching_on()) {
        WFOCU_Core()->orders->maybe_set_funnel_running_status($order);
    }

    if (!$funnel_initiated) {
        // Funnel finalement non démarré (déjà en cours, abonnement, filtre
        // wfocu_front_skip_funnel, aucun funnel éligible…) : on relâche le
        // gel de l'IPN et on laisse la page thank-you standard s'afficher.
        payplug_fk_unlock_ipn($order);

        return;
    }

    // maybe_redirect_to_upsell() est le callback normalement posé sur le
    // filtre `woocommerce_get_checkout_order_received_url` — jamais rappelé
    // sur cette page (cf. commentaire en tête de fonction). On l'invoque
    // nous-mêmes : c'est LUI qui sélectionne l'offre, pose `current_offer`,
    // et renvoie soit l'URL de repli inchangée (aucune offre), soit l'URL de
    // l'offre.
    $destination = $wfocu_public->maybe_redirect_to_upsell($fallback_url, $order);

    if (!is_string($destination) || $destination === $fallback_url) {
        payplug_fk_log(sprintf('Order #%s: funnel started but no eligible offer, normal thank-you page.', $order_id));

        return;
    }

    payplug_fk_log(sprintf('Order #%s: redirecting to the offer (%s).', $order_id, $destination));

    wp_safe_redirect($destination);
    exit;
}

/* =========================================================================
 *  3. GEL / REJEU DE L'IPN PENDANT LE FUNNEL
 * ========================================================================= */

/**
 * @param \WC_Order $order
 */
function payplug_fk_lock_ipn($order)
{
    if (!$order instanceof \WC_Order) {
        return;
    }
    set_transient('wfocu_hold_ipn_payplug_' . $order->get_id(), 'yes', PAYPLUG_FK_HOLD_IPN_TTL);
    $order->update_meta_data(PAYPLUG_FK_HOLD_IPN_META, 'yes');
    $order->save_meta_data();
}

/**
 * @param \WC_Order $order
 */
function payplug_fk_unlock_ipn($order)
{
    if (!$order instanceof \WC_Order) {
        return;
    }
    delete_transient('wfocu_hold_ipn_payplug_' . $order->get_id());
    $order->delete_meta_data(PAYPLUG_FK_HOLD_IPN_META);
    $order->save_meta_data();
}

/**
 * Hooké en priorité -1 sur l'endpoint IPN du module PayPlug.
 *
 * Si la commande porte le drapeau de gel ET que le transient de gel (30 minutes,
 * PAYPLUG_FK_HOLD_IPN_TTL) est présent ET que la notification concerne bien la
 * transaction de cette commande : on ne laisse pas l'IPN compléter la commande
 * pendant que le funnel tourne — on bascule la commande au statut
 * "funnel running" et on sort. Le rejeu a lieu dans
 * payplug_fk_replay_held_ipn(), une fois le funnel terminé.
 *
 * Les trois conditions cumulées garantissent qu'on ne bloque jamais un IPN
 * plus longtemps que le transient. Le corps de la notification n'est pas
 * authentifié : il ne sert qu'à retrouver la commande, et le changement de
 * statut n'a lieu qu'après relecture du paiement chez PayPlug (is_paid).
 */
function payplug_fk_maybe_hold_ipn()
{
    if (!payplug_fk_dependencies_met()) {
        return;
    }

    $input    = file_get_contents('php://input');
    $resource = json_decode($input, true);
    if (!is_array($resource) || empty($resource['id']) || empty($resource['metadata']['order_id'])) {
        return;
    }
    if (isset($resource['object']) && 'payment' !== $resource['object']) {
        return;
    }

    $order = wc_get_order(absint($resource['metadata']['order_id']));
    if (!$order instanceof \WC_Order || PAYPLUG_FK_CARD_GATEWAY_ID !== $order->get_payment_method()) {
        return;
    }

    if ('yes' !== $order->get_meta(PAYPLUG_FK_HOLD_IPN_META, true)) {
        return;
    }

    $has_window = get_transient('wfocu_hold_ipn_payplug_' . $order->get_id());
    if (!$has_window) {
        payplug_fk_unlock_ipn($order);

        return;
    }

    // La notification doit porter sur la transaction de cette commande.
    if ((string) $resource['id'] !== (string) $order->get_transaction_id()) {
        return;
    }

    if ('wfocu-pri-order' !== $order->get_status() && !in_array($order->get_status(), wc_get_is_paid_statuses(), true)) {
        // The body is not authenticated: read the payment of the order again at
        // PayPlug and change the status only if it is really paid. Otherwise
        // the notification is not held and the module processes it normally.
        $gateway = payplug_fk_get_gateway();
        try {
            $payment = (null !== $gateway && !empty($gateway->payplug_api))
                ? $gateway->payplug_api->payment_retrieve($order->get_transaction_id())
                : null;
        } catch (\Exception $e) {
            payplug_fk_log('maybe_hold_ipn: ' . $e->getMessage());
            $payment = null;
        }
        if (!$payment || !$payment->__get('is_paid')) {
            payplug_fk_log(sprintf('IPN for order #%s not held: payment not confirmed as paid at PayPlug.', $order->get_id()));

            return;
        }

        WFOCU_Core()->orders->maybe_set_funnel_running_status($order);
    }

    payplug_fk_log(sprintf('IPN held for order #%s (funnel running, transaction %s).', $order->get_id(), $resource['id']));

    status_header(200);
    exit;
}

/**
 * Rejeu de l'IPN gelé, une fois le funnel terminé.
 *
 * Hooké sur `wfocu_after_normalize_order_status` : on récupère la transaction
 * chez PayPlug et on la repasse au traitement standard du module, puis on
 * relâche le gel.
 *
 * @param \WC_Order $order
 * @param string    $status
 */
function payplug_fk_replay_held_ipn($order, $status = '')
{
    if (!payplug_fk_dependencies_met() || !$order instanceof \WC_Order) {
        return;
    }
    if (PAYPLUG_FK_CARD_GATEWAY_ID !== $order->get_payment_method()) {
        return;
    }
    if ('yes' !== $order->get_meta(PAYPLUG_FK_HOLD_IPN_META, true)) {
        return;
    }

    $transaction_id = $order->get_transaction_id();
    $gateway        = payplug_fk_get_gateway();

    if (empty($transaction_id) || null === $gateway || empty($gateway->payplug_api)) {
        payplug_fk_unlock_ipn($order);

        return;
    }

    try {
        $payment = $gateway->payplug_api->payment_retrieve($transaction_id);
        if ($payment) {
            payplug_fk_log(sprintf('Replaying the held IPN for order #%s (transaction %s).', $order->get_id(), $transaction_id));
            $gateway->response->process_payment($payment, false, 'ipn');
        }
    } catch (\Exception $e) {
        payplug_fk_log('IPN replay failed: ' . $e->getMessage());
    }

    payplug_fk_unlock_ipn($order);
}

/* =========================================================================
 *  5. CONFLITS CSS ENTRE LE CHECKOUT FUNNELKIT ET LE WIDGET PAYPLUG
 * ========================================================================= */

/**
 * Corrige deux conflits CSS entre FunnelKit Checkout et le widget de
 * paiement intégré PayPlug, découverts en testant le parcours de bout en
 * bout (icônes de carte, puis boutons radio internes visibles à tort).
 *
 * Conflit A — icônes de schéma de carte masquées.
 * `wfacp-form.min.css` contient :
 *
 *     .woocommerce-checkout-payment span:empty { display: none; }
 *
 * PayPlug affiche les icônes CB/Visa/Mastercard via des `<span></span>`
 * volontairement vides, stylés uniquement par `background-image`
 * (payplug-integrated-payments.css). La règle FunnelKit ci-dessus les
 * masque en effet de bord — confirmé en inspectant le style calculé en
 * direct (`display: none` malgré une `background-image` valide et
 * joignable).
 *
 * Conflit B — boutons radio internes affichés à tort.
 * `wfacp-form.min.css` / `wfacp_combined.min.css` restylent TOUS les
 * `input[type="radio"]` de la page en cercles visibles, via un sélecteur
 * plus spécifique que celui de PayPlug :
 *
 *     body #wfacp-e-form .wfacp_main_form.woocommerce input[type="radio"] { display: inline-block; ... }
 *
 * Ceci l'emporte sur `.IntegratedPayment_scheme input { display: none; }`
 * (payplug-integrated-payments.css), qui masque volontairement les inputs
 * radio de sélection de schéma de carte — cette sélection se fait en
 * cliquant les icônes, pas ces inputs, qui ne sont pas conçus pour être
 * visibles. Confirmé en direct : `getComputedStyle(input).display` valait
 * `inline-block` au lieu de `none`, faisant apparaître 3 cercles vides
 * au-dessus des icônes de carte.
 *
 * On ne peut pas s'accrocher au système de compatibilité checkout de
 * FunnelKit pour livrer un correctif à leur place :
 * `WFACP_Plugin_Compatibilities::register()` est une méthode VIDE en 3.16.x
 * — leur chargement de compatibilités est en réalité un tableau fermé de
 * fichiers `gateways/class-*.php`, pas un point d'extension ouvert (même
 * schéma fermé que la liste blanche OCU, §3). On force donc le CSS
 * nous-mêmes, avec `!important` pour battre les règles FunnelKit quel que
 * soit l'ordre de chargement des feuilles de style.
 *
 * Sélecteurs scopés à `.IntegratedPayment_scheme` (propre au widget
 * PayPlug) : aucun risque d'affecter autre chose sur la page, y compris
 * les autres boutons radio du checkout (méthode de paiement, livraison…).
 */
function payplug_fk_fix_scheme_icons_css()
{
    if (!class_exists('\\Payplug\\PayplugWoocommerce\\Gateway\\PayplugGateway')) {
        return;
    }

    wp_register_style('payplug-fk-scheme-icons-fix', false, [], PAYPLUG_FK_VERSION);
    wp_enqueue_style('payplug-fk-scheme-icons-fix');
    wp_add_inline_style(
        'payplug-fk-scheme-icons-fix',
        '.IntegratedPayment_scheme span:empty{display:block!important;}'
        . '.IntegratedPayment_scheme input{display:none!important;}'
    );
}
add_action('wp_enqueue_scripts', 'payplug_fk_fix_scheme_icons_css', 100);

/* =========================================================================
 *  6. DOUBLE-SUBMIT GUARD (double click on "Place order")
 * ========================================================================= */

/**
 * Short lock helpers, on the lock table of the Payplug module
 * (`Payplug\PayplugWoocommerce\Model\Lock`, also used by its IPN processing).
 *
 * The row is inserted first, then the older rows of the same key are looked
 * at. Only the lowest id wins, so two simultaneous requests never both lose.
 * A refused request deletes its own row. A row older than 2 minutes (killed
 * worker) is ignored, so a crash never blocks a customer.
 *
 * @param string $key at most 50 characters
 *
 * @return int|false|true lock id to pass to payplug_fk_release_lock(), false when
 *                        already taken, true when the module lock class is not
 *                        available (no lock possible, the caller carries on)
 */
if (!function_exists('payplug_fk_try_lock')) {
    function payplug_fk_try_lock($key)
    {
        global $wpdb;

        if (!class_exists('\\Payplug\\PayplugWoocommerce\\Model\\Lock')) {
            return true;
        }

        $key     = substr($key, 0, 50);
        $lock_id = (int) \Payplug\PayplugWoocommerce\Model\Lock::insert_lock($key);
        if ($lock_id <= 0) {
            return true;
        }

        $table = $wpdb->base_prefix . 'woocommerce_payplug_lock';
        // The table name is the module's lock table (a fixed name built from $wpdb->base_prefix); a short-lived lock must not be cached.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $older = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE payment_id = %s AND id < %d AND created > (NOW() - INTERVAL 120 SECOND) LIMIT 1", $key, $lock_id));
        if (!empty($older)) {
            \Payplug\PayplugWoocommerce\Model\Lock::delete_lock($lock_id);

            return false;
        }

        return $lock_id;
    }
}

/**
 * Releases a lock taken with payplug_fk_try_lock(). With $key, every row of
 * that key is removed too (the module's own protocol for a payment id, where
 * a concurrent IPN leaves a "waiting" row).
 */
if (!function_exists('payplug_fk_release_lock')) {
    function payplug_fk_release_lock($lock_id, $key = '')
    {
        if (!class_exists('\\Payplug\\PayplugWoocommerce\\Model\\Lock')) {
            return;
        }
        if (is_numeric($lock_id) && $lock_id > 0) {
            \Payplug\PayplugWoocommerce\Model\Lock::delete_lock($lock_id);
        }
        if ('' !== $key) {
            \Payplug\PayplugWoocommerce\Model\Lock::delete_lock_by_payment_id(substr($key, 0, 50));
        }
    }
}

/**
 * Problem: with the Payplug integrated payment form, a double click on the
 * "Place order" button runs the checkout request twice. Each request creates
 * an order and a Payplug payment, and the second payment id overwrites the
 * transaction id of the order. Result: two payments for one purchase, and an
 * upsell that reads the wrong payment.
 *
 * Fix, in two layers that do not depend on each other:
 *  - browser: ignore a second payment creation while the first is running;
 *  - server: refuse a second Payplug checkout request for the same customer
 *    and cart while the first one is still being processed.
 *
 * Neither layer touches the Payplug for WooCommerce plugin files.
 */

/**
 * Browser side. Wraps IntegratedPayment.getPayment() (global object of the
 * Payplug plugin): a second call within 10 seconds is ignored, unless the
 * first attempt ended with an error, which frees the guard so the customer can
 * try again right away (payment error, failed request, WooCommerce checkout
 * error, page shown again from the browser history). A second form submit
 * within 1.5 seconds is swallowed before the Payplug validation runs.
 */
function payplug_fk_print_double_submit_guard_js()
{
    if (is_admin()) {
        return;
    }

    $js = <<<'JS'
(function () {
  var HOLD_MS = 10000;        // whole payment attempt (getPayment)
  var SUBMIT_HOLD_MS = 1500;  // a second submit this soon is a double click
  var submitBusyUntil = 0;
  var busyUntil = 0;
  function release() {
    submitBusyUntil = 0;
    busyUntil = 0;
  }
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.matches || !form.matches('form.woocommerce-checkout, form#order_review')) {
      return;
    }
    var radio = document.getElementById('payment_method_payplug');
    if (!radio || !radio.checked) {
      return;
    }
    var now = Date.now();
    if (now < submitBusyUntil) {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    submitBusyUntil = now + SUBMIT_HOLD_MS;
  }, true);
  function patch() {
    var ip = window.IntegratedPayment;
    if (!ip || ip.__payplugFkGuard || typeof ip.getPayment !== 'function') {
      return !!(ip && ip.__payplugFkGuard);
    }
    ip.__payplugFkGuard = true;
    var getPayment = ip.getPayment;
    ip.getPayment = function () {
      var now = Date.now();
      if (now < busyUntil) {
        return;
      }
      busyUntil = now + HOLD_MS;
      return getPayment.apply(this, arguments);
    };
    if (typeof ip.submit_error === 'function') {
      var submitError = ip.submit_error;
      ip.submit_error = function () {
        release();
        return submitError.apply(this, arguments);
      };
    }
    return true;
  }
  // The guard is freed on every way out of a failed attempt, so the button
  // never stays dead: payment error, failed request, WooCommerce checkout
  // error, or the page shown again from the browser history (back button).
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) {
      release();
    }
  });
  if (window.jQuery) {
    window.jQuery(document.body).on('checkout_error', release);
    window.jQuery(document).on('ajaxError', function (ev, xhr, settings) {
      var params = window.payplug_integrated_payment_params || {};
      var url = settings && settings.url;
      if (url && (url === params.ajax_url || url === params.order_review_url)) {
        release();
      }
    });
  }
  // IntegratedPayment can be defined after this script: try again for 20 s.
  if (!patch()) {
    var tries = 0;
    var timer = setInterval(function () {
      if (patch() || ++tries > 80) {
        clearInterval(timer);
      }
    }, 250);
  }
})();
JS;

    wp_register_script('payplug-fk-double-submit-guard', false, ['jquery'], PAYPLUG_FK_VERSION, true);
    wp_enqueue_script('payplug-fk-double-submit-guard');
    wp_add_inline_script('payplug-fk-double-submit-guard', $js);
}

/**
 * Server side. Runs before WooCommerce creates the order. Takes a short lock
 * per customer session and cart; it is released at the end of the request,
 * so a later retry (after a declined card for example) is never blocked.
 */
function payplug_fk_guard_duplicate_checkout()
{
    // WooCommerce helper: reads, unslashes and cleans the posted value (the checkout nonce is verified by WooCommerce before this action).
    $method = (string) wc_get_post_data_by_key('payment_method');
    if (PAYPLUG_FK_CARD_GATEWAY_ID !== $method || !function_exists('WC') || !WC()->session || !WC()->cart) {
        return;
    }

    $key     = 'fkco_' . md5(WC()->session->get_customer_id() . '|' . WC()->cart->get_cart_hash());
    $lock_id = payplug_fk_try_lock($key);

    if (false === $lock_id) {
        payplug_fk_log('Duplicate checkout request refused (same customer and cart already being processed).');
        wc_add_notice(__('Your order is already being processed. Please wait.', 'payplug-for-funnelkit-one-click-upsell'), 'error');

        return;
    }

    register_shutdown_function('payplug_fk_release_lock', $lock_id);
}

/* =========================================================================
 *  BOOTSTRAP
 * ========================================================================= */

/**
 * Charge la classe d'intégration et branche tous les hooks, uniquement si
 * FunnelKit OCU et le module PayPlug sont tous deux présents.
 */
function payplug_fk_bootstrap()
{
    static $done = false;
    if ($done || !payplug_fk_dependencies_met()) {
        return;
    }
    $done = true;

    require_once __DIR__ . '/includes/class-wfocu-gateway-integration-payplug.php';

    // Déclaration auprès du moteur d'upsell (standard + abonnement).
    add_filter('wfocu_wc_get_supported_gateways', 'payplug_fk_register_supported_gateway');
    add_filter('wfocu_subscriptions_get_supported_gateways', 'payplug_fk_register_supported_gateway');

    // 1. Paiement parent : tokenisation forcée + session WFOCU dans le return_url.
    add_filter('payplug_gateway_payment_data', 'payplug_fk_prepare_parent_payment', 20, 4);

    // 2. Initiation du funnel au retour de la page de paiement.
    add_action('template_redirect', 'payplug_fk_maybe_setup_funnel_on_return', 5);

    // 3. Gel puis rejeu de l'IPN pendant le funnel.
    add_action('woocommerce_api_paypluggateway', 'payplug_fk_maybe_hold_ipn', -1);
    add_action('wfocu_after_normalize_order_status', 'payplug_fk_replay_held_ipn', 10, 2);

    // 6. Double-click guard (browser + server).
    add_action('wp_enqueue_scripts', 'payplug_fk_print_double_submit_guard_js', 100);
    add_action('woocommerce_checkout_process', 'payplug_fk_guard_duplicate_checkout', 1);

    // Instancie l'intégration (enregistre ses propres hooks WFOCU).
    WFOCU_Gateway_Integration_Payplug::get_instance();
}

add_action('plugins_loaded', 'payplug_fk_bootstrap', 100);
add_action('init', 'payplug_fk_bootstrap', 1);

/** HPOS (custom order tables). */
add_action('before_woocommerce_init', function () {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/** Avertissement admin si une dépendance manque. */
add_action('admin_notices', function () {
    if (payplug_fk_dependencies_met()) {
        return;
    }
    echo '<div class="notice notice-warning"><p><strong>Payplug for FunnelKit One-Click Upsell</strong> : ';
    echo esc_html__('FunnelKit One-Click Upsells and/or the PayPlug WooCommerce plugin are not active. The connector stays inactive.', 'payplug-for-funnelkit-one-click-upsell');
    echo '</p></div>';
});

} // end of: if (!$payplug_fk_skip)
