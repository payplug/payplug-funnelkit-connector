<?php
/**
 * Intégration PayPlug <-> moteur One-Click Upsell de FunnelKit (WFOCU).
 *
 * Contrat implémenté (funnel-builder-pro v3.14.0,
 * modules/one-click-upsells/includes/class-wfocu-gateway.php) :
 *   - public $key                      : id de la passerelle WooCommerce
 *   - has_token( $order ) : bool
 *   - get_token( $order ) : string|false
 *   - process_charge( $order )         : débite l'offre, pose
 *                                        WFOCU_Core()->data->set('_transaction_id', …)
 *                                        et retourne handle_result( bool, $msg )
 *   - process_refund_offer( $order )   : remboursement d'une charge d'upsell
 *   - get_transaction_link(), get_refund_button_html() : affichage admin
 *
 * La charge d'upsell est un paiement PayPlug hors-session initié marchand
 * (`initiator = MERCHANT`) sur la carte enregistrée : exactement le mécanisme
 * des renouvellements d'abonnement du module
 * (PayplugCreditCard::scheduled_subscription_payment()). Aucune clé ni logique
 * d'authentification n'est dupliquée : on réutilise le client API du module.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('WFOCU_Gateway_Integration_Payplug') || !class_exists('WFOCU_Gateway')) {
    return;
}

class WFOCU_Gateway_Integration_Payplug extends WFOCU_Gateway
{
    /** @var self|null */
    protected static $ins = null;

    /** @var string id de la passerelle WooCommerce pilotée. */
    public $key = PAYPLUG_FK_CARD_GATEWAY_ID;

    /** @var bool PayPlug gère nativement les remboursements. */
    public $refund_supported = true;

    /** @var \WC_Order|null commande créée par WFOCU pour l'offre (mode "nouvelle commande"). */
    public $new_order_collected = null;

    public function __construct()
    {
        parent::__construct();

        // Mode "nouvelle commande par offre" : WFOCU nous passe la commande créée.
        add_action('wfocu_offer_new_order_created_' . $this->get_key(), [$this, 'maybe_collect_new_order'], 10, 2);

        // Upsells d'abonnement.
        add_filter('wfocu_subscriptions_get_supported_gateways', [$this, 'enable_subscription_upsell_support'], 10, 1);
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
        if (null === self::$ins) {
            self::$ins = new self();
        }

        return self::$ins;
    }

    /**
     * @param array $gateways
     *
     * @return array
     */
    public function enable_subscription_upsell_support($gateways)
    {
        if (is_array($gateways)) {
            $gateways[] = $this->key;
        }

        return $gateways;
    }

    /**
     * @param \WC_Order $new_order
     * @param string    $transaction_id
     */
    public function maybe_collect_new_order($new_order, $transaction_id)
    {
        $this->new_order_collected = $new_order;
    }

    /* ---------------------------------------------------------------------
     *  Jeton : id de carte PayPlug réutilisable
     * ------------------------------------------------------------------- */

    /**
     * Retourne l'id de carte PayPlug utilisable pour une charge hors-session.
     *
     * Deux sources, dans cet ordre :
     *
     *   1. CLIENT CONNECTÉ -> le jeton WooCommerce de la commande parente.
     *      On garde volontairement le comportement standard du module : la
     *      carte est enregistrée (WC_Payment_Token_CC dont le token EST l'id
     *      de carte PayPlug, cf. PayplugResponse::maybe_save_card()) et reste
     *      visible dans "Mes moyens de paiement" du client, réutilisable pour
     *      ses achats suivants. Le connecteur ne fait que la relire.
     *
     *   2. CLIENT INVITÉ -> l'alias porté par la transaction parente, lu via
     *      l'API PayPlug. Le module ne crée aucun jeton dans ce cas
     *      (maybe_save_card() sort quand `metadata['customer_id']` vaut
     *      'guest'), mais la carte est bien aliasée dès lors que le paiement
     *      parent a été envoyé avec save_card=true. C'est ce qui rend le
     *      one-click upsell possible en checkout invité — le cas majoritaire
     *      sur ces tunnels.
     *
     * @param \WC_Order $order
     *
     * @return string|false
     */
    public function get_token($order)
    {
        $parent = $this->get_source_order($order);
        if (!$parent instanceof \WC_Order) {
            return false;
        }

        // 1) Client connecté : jeton WooCommerce de la commande parente.
        if (class_exists('WC_Payment_Tokens')) {
            foreach ((array) $parent->get_payment_tokens() as $token_id) {
                $token = \WC_Payment_Tokens::get($token_id);
                if ($token && $this->key === $token->get_gateway_id() && '' !== (string) $token->get_token()) {
                    return (string) $token->get_token();
                }
            }
        }

        // 2) Client invité : alias porté par la transaction parente.
        $transaction_id = $parent->get_transaction_id();
        if (empty($transaction_id)) {
            return false;
        }

        $gateway = payplug_fk_get_gateway();
        if (null === $gateway || empty($gateway->payplug_api)) {
            return false;
        }

        try {
            $payment = $gateway->payplug_api->payment_retrieve($transaction_id);
            if ($payment && isset($payment->card) && null !== $payment->card && !empty($payment->card->id)) {
                return (string) $payment->card->id;
            }
            payplug_fk_log(sprintf('get_token: no card alias on transaction %s (save_card not applied to the parent payment?).', $transaction_id));
        } catch (\Exception $e) {
            payplug_fk_log('get_token : ' . $e->getMessage());
        }

        return false;
    }

    /**
     * @param \WC_Order $order
     *
     * @return bool
     */
    public function has_token($order)
    {
        if (false === $this->is_enabled($order)) {
            payplug_fk_log('has_token: PayPlug integration not enabled in the OCU settings.');

            return false;
        }

        $token = $this->get_token($order);
        if (false === $token) {
            payplug_fk_log('has_token: no reusable PayPlug card on the parent order.');

            return false;
        }

        $this->token = $token;

        return true;
    }

    /* ---------------------------------------------------------------------
     *  Charge de l'offre acceptée
     * ------------------------------------------------------------------- */

    /**
     * Débite l'offre acceptée.
     *
     * Deux comportements, selon le réglage `order_behavior` du funnel :
     *
     *  - "nouvelle commande" : WFOCU crée une commande dédiée à l'offre, on la
     *    débite puis on la complète (WFOCU_Core()->orders->payment_complete) ;
     *  - "batching" : les items sont ajoutés à la commande parente, on débite
     *    le total du package calculé par WFOCU.
     *
     * @param \WC_Order $order commande de travail fournie par WFOCU
     *
     * @return mixed résultat produit par WFOCU_Gateway::handle_result()
     */
    public function process_charge($order)
    {
        $is_successful   = true;
        $is_batching_on  = payplug_fk_is_batching_on();
        $get_package     = WFOCU_Core()->data->get('_upsell_package');
        $get_funnel_id   = WFOCU_Core()->data->get_funnel_id();
        $get_offer_id    = WFOCU_Core()->data->get_current_offer();
        $transaction_id  = WFOCU_Core()->data->get('_transaction_id');
        $new_order       = null;
        $wfocu_public    = WFOCU_Public::get_instance();

        // Anti double charge lock: a double click or a replayed request (AJAX,
        // browser) on "Accept offer" must never trigger two PayPlug charges for
        // the same offer. The charge below is a merchant-initiated payment
        // creation, which is not idempotent. Same lock table as the PayPlug
        // module (see payplug_fk_try_lock()). A request that does not get the
        // lock is declined without any charge attempt.
        $lock_key = sprintf('fkup_%d_%s', $order->get_id(), $get_offer_id);
        $lock_id  = payplug_fk_try_lock($lock_key);

        if (false === $lock_id) {
            payplug_fk_log(sprintf('Offer %s for order #%s: a charge is already running for this offer, request declined without any charge attempt.', $get_offer_id, $order->get_id()));

            return $this->handle_result(false, __('An upsell charge is already in progress for this offer.', 'payplug-for-funnelkit-one-click-upsell'));
        }

        try {
            if (false === $is_batching_on) {
                WFOCU_Core()->public->handle_new_order_creation_on_success($transaction_id, $get_funnel_id, $get_offer_id, false);
                remove_action('wfocu_front_create_new_order_on_success', [WFOCU_Core()->public, 'handle_new_order_creation_on_success'], 10);

                $new_order = $this->new_order_collected;

                // Repli : l'action `wfocu_offer_new_order_created_{gateway}` est
                // construite depuis le moyen de paiement de la NOUVELLE commande
                // (class-wfocu-public.php:1238). Si celui-ci n'est pas 'payplug',
                // notre écouteur ne se déclenche pas — on relit alors la commande
                // directement sur le moteur, qui la stocke dans $public->new_order.
                if (!$new_order instanceof \WC_Order && isset(WFOCU_Core()->public->new_order)) {
                    $new_order = WFOCU_Core()->public->new_order;
                    payplug_fk_log('process_charge: offer order retrieved through WFOCU_Public::$new_order.');
                }

                if (!$new_order instanceof \WC_Order) {
                    payplug_fk_log('Could not create the PayPlug offer order.');

                    return $this->handle_result(false, __('Could not create the offer order.', 'payplug-for-funnelkit-one-click-upsell'));
                }

                $payment = $this->generate_payplug_charge($new_order, $order);
            } else {
                $payment = $this->generate_payplug_charge(null, $order);
            }

            $transaction_id = (!empty($payment->id)) ? $payment->id : $transaction_id;
            WFOCU_Core()->data->set('_transaction_id', $transaction_id);

            if (!$payment || !$payment->__get('is_paid')) {
                $is_successful = false;
                $note          = __('PayPlug upsell charge failed (payment declined or strong authentication required off-session). Offer declined, nothing charged.', 'payplug-for-funnelkit-one-click-upsell');
                payplug_fk_log(sprintf('Offer %s not paid for order #%s (transaction %s).', $get_offer_id, $order->get_id(), $transaction_id));
                $order->add_order_note($note . (empty($transaction_id) ? '' : ' (txn ' . $transaction_id . ')'));

                if (false === $is_batching_on) {
                    remove_action('wfocu_front_create_new_order_on_failure', [$wfocu_public, 'handle_new_order_creation_on_failure']);
                }

                return $this->handle_result(false, $note);
            }

            payplug_fk_log(sprintf('Offer %s paid for order #%s (transaction %s).', $get_offer_id, $order->get_id(), $transaction_id));

            // Le paiement est abouti : WFOCU ne doit pas re-déclencher le funnel
            // quand WC_Order::payment_complete() sera appelé ci-dessous.
            remove_action('woocommerce_pre_payment_complete', [$wfocu_public, 'maybe_setup_upsell'], 99);

            if (false === $is_batching_on) {
                WFOCU_Core()->orders->payment_complete($transaction_id, $new_order);

                $new_order->set_transaction_id($transaction_id);
                $new_order->save();

                $order->add_order_note(sprintf(
                    /* translators: 1: offer id, 2: transaction id */
                    __('Upsell offer accepted | Offer %1$s (PayPlug transaction: %2$s)', 'payplug-for-funnelkit-one-click-upsell'),
                    $get_offer_id,
                    $transaction_id
                ));
            }

            do_action('payplug_fk_after_upsell_payment', $is_batching_on, $new_order, $payment);
        } catch (\Exception $e) {
            $is_successful = false;
            $order_note    = sprintf(
                /* translators: 1: offer id, 2: error message */
                __('Payment failed for offer %1$s. Reason: %2$s', 'payplug-for-funnelkit-one-click-upsell'),
                $get_offer_id,
                $e->getMessage()
            );
            $this->handle_api_error($order_note, $order_note, $order);

            if (false === $is_batching_on) {
                remove_action('wfocu_front_create_new_order_on_failure', [$wfocu_public, 'handle_new_order_creation_on_failure']);
            }
        } finally {
            payplug_fk_release_lock($lock_id);
        }

        return $this->handle_result($is_successful);
    }

    /**
     * Crée le paiement PayPlug de l'offre : hors-session, initié marchand,
     * sur la carte enregistrée au paiement parent.
     *
     * @param \WC_Order|null $new_order commande dédiée à l'offre, ou null en mode batching
     * @param \WC_Order      $order     commande parente (porteuse de la carte)
     *
     * @throws \Exception
     *
     * @return \Payplug\Resource\Payment
     */
    protected function generate_payplug_charge($new_order, $order)
    {
        $source_order = $this->get_source_order($order);
        if (!$source_order instanceof \WC_Order) {
            throw new \Exception(esc_html__('Source order not found for the PayPlug charge.', 'payplug-for-funnelkit-one-click-upsell'));
        }

        $gateway = payplug_fk_get_gateway();
        if (null === $gateway || empty($gateway->payplug_api)) {
            throw new \Exception(esc_html__('PayPlug gateway unavailable or not configured.', 'payplug-for-funnelkit-one-click-upsell'));
        }

        $token = $this->get_token($source_order);
        if (false === $token) {
            throw new \Exception(esc_html__('No PayPlug card saved on the parent order.', 'payplug-for-funnelkit-one-click-upsell'));
        }

        // Montant + commande de référence pour l'API.
        if ($new_order instanceof \WC_Order) {
            $charged_order = $new_order;
            $amount        = $this->to_payplug_amount($new_order->get_total());
        } else {
            $charged_order = $source_order;
            $package       = WFOCU_Core()->data->get('_upsell_package');
            if (empty($package) || !isset($package['total'])) {
                throw new \Exception(esc_html__('Upsell offer amount not found.', 'payplug-for-funnelkit-one-click-upsell'));
            }
            $amount = $this->to_payplug_amount($package['total']);
        }

        if ($amount <= 0) {
            throw new \Exception(esc_html__('Invalid upsell amount.', 'payplug-for-funnelkit-one-click-upsell'));
        }

        $return_url = esc_url_raw($charged_order->get_checkout_order_received_url());
        if ('http' !== substr($return_url, 0, 4)) {
            $return_url = get_site_url() . $return_url;
        }

        $payment_data = [
            'amount'           => $amount,
            'currency'         => $charged_order->get_currency(),
            'payment_method'   => $token,
            'allow_save_card'  => false,
            'initiator'        => 'MERCHANT',
            'hosted_payment'   => [
                'return_url' => $return_url,
                'cancel_url' => esc_url_raw($charged_order->get_cancel_order_url_raw()),
            ],
            'notification_url' => esc_url_raw(WC()->api_request_url('PayplugGateway')),
            'metadata'         => [
                'order_id'    => $charged_order->get_id(),
                'customer_id' => ((int) $source_order->get_customer_id() > 0) ? $source_order->get_customer_id() : 'guest',
                'domain'      => substr(esc_url_raw(home_url()), 0, 500),
                'fk_upsell'   => 'yes',
                'fk_funnel'   => (string) WFOCU_Core()->data->get_funnel_id(),
                'fk_offer'    => (string) WFOCU_Core()->data->get_current_offer(),
            ],
        ];

        if (class_exists('\\Payplug\\PayplugWoocommerce\\Gateway\\PayplugAddressData')) {
            $address_data             = \Payplug\PayplugWoocommerce\Gateway\PayplugAddressData::from_order($charged_order);
            $payment_data['billing']  = $address_data->get_billing();
            $payment_data['shipping'] = $address_data->get_shipping();

            /** Ce filtre est documenté dans le module PayPlug (src/Gateway/PayplugGateway.php). */
            $payment_data = apply_filters('payplug_gateway_payment_data', $payment_data, $charged_order->get_id(), [], $address_data);
        }

        payplug_fk_log(sprintf('PayPlug upsell charge: order #%s, %d %s.', $charged_order->get_id(), $amount, $payment_data['currency']));

        $payment = $gateway->payplug_api->payment_create($payment_data);

        // Trace côté commande débitée, comme le fait le module pour ses propres paiements.
        if (!empty($payment->id) && class_exists('\\Payplug\\PayplugWoocommerce\\PayplugWoocommerceHelper')) {
            $metadata = \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::extract_transaction_metadata($payment);
            \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::save_transaction_metadata($charged_order, $metadata);
        }

        return $payment;
    }

    /* ---------------------------------------------------------------------
     *  Remboursement d'une charge d'upsell
     * ------------------------------------------------------------------- */

    /**
     * @param \WC_Order $order
     *
     * @return string|bool id de remboursement PayPlug, ou false
     */
    public function process_refund_offer($order)
    {
        if (!$order instanceof \WC_Order) {
            return false;
        }

        // This method runs inside FunnelKit's refund AJAX request
        // (wp_ajax_wfocu_admin_refund_offer), which already checks the nonce
        // 'wfocu_admin_refund_offer' (field 'nonce') and the capability
        // 'manage_woocommerce'. Both are checked again here, with the same
        // names, because the posted values are read below.
        if (!check_ajax_referer('wfocu_admin_refund_offer', 'nonce', false) || !current_user_can('manage_woocommerce')) {
            payplug_fk_log('process_refund_offer: invalid nonce or missing permission, refund refused.');

            return false;
        }

        $transaction_id = isset($_POST['txn_id']) ? sanitize_text_field(wp_unslash($_POST['txn_id'])) : (string) $order->get_transaction_id();
        $amount_raw     = isset($_POST['amt']) ? sanitize_text_field(wp_unslash($_POST['amt'])) : '';
        $offer_id       = isset($_POST['offer_id']) ? sanitize_text_field(wp_unslash($_POST['offer_id'])) : '';

        if (empty($transaction_id)) {
            return false;
        }

        $gateway = payplug_fk_get_gateway();
        if (null === $gateway || empty($gateway->payplug_api)) {
            return false;
        }

        try {
            $data = [];
            if ('' !== $amount_raw) {
                $data['amount'] = $this->to_payplug_amount($amount_raw);
            }
            $data['metadata'] = [
                'reason' => substr(sprintf('FunnelKit upsell refund — offer %s', $offer_id), 0, 250),
            ];

            $refund = $gateway->payplug_api->refund_create($transaction_id, $data);

            if ($refund && !empty($refund->id)) {
                payplug_fk_log(sprintf('Remboursement d\'upsell PayPlug OK (txn %s, refund %s).', $transaction_id, $refund->id));

                return (string) $refund->id;
            }
        } catch (\Exception $e) {
            payplug_fk_log('process_refund_offer : ' . $e->getMessage());
        }

        return false;
    }

    /* ---------------------------------------------------------------------
     *  Affichage admin
     * ------------------------------------------------------------------- */

    /**
     * @param string $transaction_id
     * @param int    $order_id
     *
     * @return string
     */
    public function get_transaction_link($transaction_id, $order_id)
    {
        if (empty($transaction_id)) {
            return $transaction_id;
        }

        return sprintf(
            '<a target="_blank" href="%s">%s</a>',
            esc_url('https://portal.payplug.com/transactions/' . $transaction_id),
            esc_html($transaction_id)
        );
    }

    /**
     * Grise le bouton de remboursement tant que la transaction n'est pas payée.
     *
     * @return string
     */
    public function get_refund_button_html($funnel_id, $offer_id, $total_charge, $transaction_id, $refunded, $event_id)
    {
        if (!$refunded && !$this->is_transaction_paid($transaction_id)) {
            return sprintf(
                '<a href="javascript:void(0);" data-funnel_id="%s" data-offer_id="%s" data-amount="%s" data-txn="%s" class="button disabled">%s</a>',
                esc_attr($funnel_id),
                esc_attr($offer_id),
                esc_attr($total_charge),
                esc_attr($transaction_id),
                esc_html__('Payment pending', 'payplug-for-funnelkit-one-click-upsell')
            );
        }

        return parent::get_refund_button_html($funnel_id, $offer_id, $total_charge, $transaction_id, $refunded, $event_id);
    }

    /**
     * @param string $transaction_id
     *
     * @return bool
     */
    protected function is_transaction_paid($transaction_id)
    {
        if (empty($transaction_id)) {
            return false;
        }

        $gateway = payplug_fk_get_gateway();
        if (null === $gateway || empty($gateway->payplug_api)) {
            return false;
        }

        try {
            $payment = $gateway->payplug_api->payment_retrieve($transaction_id);

            return (bool) ($payment && $payment->__get('is_paid'));
        } catch (\Exception $e) {
            payplug_fk_log('is_transaction_paid : ' . $e->getMessage());
        }

        return false;
    }

    /* ---------------------------------------------------------------------
     *  Utilitaires
     * ------------------------------------------------------------------- */

    /**
     * Commande "source" : celle qui porte la carte enregistrée (commande
     * parente du funnel), avec repli sur la commande passée par le moteur.
     *
     * @param \WC_Order $order
     *
     * @return \WC_Order|null
     */
    protected function get_source_order($order)
    {
        $parent = WFOCU_Core()->data->get_parent_order();
        if ($parent instanceof \WC_Order) {
            return $parent;
        }

        return ($order instanceof \WC_Order) ? $order : null;
    }

    /**
     * Montant décimal -> entier attendu par l'API PayPlug (plus petite unité).
     *
     * @param float|string $amount
     *
     * @return int
     */
    protected function to_payplug_amount($amount)
    {
        if (class_exists('\\Payplug\\PayplugWoocommerce\\PayplugWoocommerceHelper')
            && method_exists('\\Payplug\\PayplugWoocommerce\\PayplugWoocommerceHelper', 'get_payplug_amount')) {
            return (int) \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::get_payplug_amount($amount);
        }

        return (int) round((float) $amount * 100);
    }
}
