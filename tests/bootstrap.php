<?php
/**
 * Unit test bootstrap: small doubles of WordPress, WooCommerce, FunnelKit and
 * the Payplug module, so the plugin runs without a WordPress install.
 * These tests check the logic of the connector; they do not replace a real
 * checkout test (see README.md).
 */

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);

/* ----------------------------- WordPress ----------------------------- */

$GLOBALS['fk_test'] = ['options' => [], 'site_options' => []];

function fk_test_reset()
{
    $GLOBALS['fk_test'] = [
        'notices'    => [],
        'logs'       => [],
        'orders'     => [],
        'post'       => [],
        'nonce_ok'   => true,
        'can'        => true,
        'method'     => '',
        'now'        => 1000000,
        'gateway'    => null,
        'notes'      => [],
        'nonce_calls' => [],
        'cap_calls'  => [],
        'options'    => [],
        'site_options' => [],
    ];
    FakeLock::$rows = [];
    FakeLock::$next = 1;
    $GLOBALS['wpdb'] = new FakeWpdb();
}

function add_action() {}
function add_filter() {}
function remove_action() {}
function do_action() {}
function apply_filters($tag, $value) { return $value; }
function __($text) { return $text; }
function esc_html__($text) { return $text; }
function absint($v) { return abs((int) $v); }
function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : stripslashes((string) $v); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
// The doubles only accept the exact names FunnelKit uses (class-wfocu-ajax-controller.php):
// nonce action 'wfocu_admin_refund_offer', field 'nonce', capability 'manage_woocommerce'.
function check_ajax_referer($action = -1, $field = false)
{
    $GLOBALS['fk_test']['nonce_calls'][] = [$action, $field];

    return $GLOBALS['fk_test']['nonce_ok'] && 'wfocu_admin_refund_offer' === $action && 'nonce' === $field;
}
function current_user_can($cap)
{
    $GLOBALS['fk_test']['cap_calls'][] = $cap;

    return $GLOBALS['fk_test']['can'] && 'manage_woocommerce' === $cap;
}
function wc_get_post_data_by_key($key) { return 'payment_method' === $key ? $GLOBALS['fk_test']['method'] : ''; }
function wc_add_notice($message, $type = 'success') { $GLOBALS['fk_test']['notices'][] = [$type, $message]; }
function wc_get_order($id) { return $GLOBALS['fk_test']['orders'][$id] ?? false; }
function usleep_fast() {}
function plugin_basename($file) { return basename(dirname($file)) . '/' . basename($file); }
function get_option($name, $default = false) { return $GLOBALS['fk_test']['options'][$name] ?? $default; }
function get_site_option($name, $default = false) { return $GLOBALS['fk_test']['site_options'][$name] ?? $default; }

class FakeWpdb
{
    public $base_prefix = 'wp_';

    public function prepare($sql, ...$args)
    {
        return ['key' => $args[0], 'id' => $args[1]];
    }

    // Mirrors the query of payplug_fk_try_lock(): same key, lower id, younger than 120 s.
    public function get_var($query)
    {
        foreach (FakeLock::$rows as $id => $row) {
            if ($row['payment_id'] === $query['key'] && $id < $query['id'] && $row['created'] > $GLOBALS['fk_test']['now'] - 120) {
                return $id;
            }
        }

        return null;
    }
}

/* ------------------------- Payplug module doubles ------------------------- */

class_alias('FakeLock', 'Payplug\\PayplugWoocommerce\\Model\\Lock', false);

class FakeLock
{
    public static $rows = [];
    public static $next = 1;

    public static function insert_lock($payment_id)
    {
        $id              = self::$next++;
        self::$rows[$id] = ['payment_id' => $payment_id, 'created' => $GLOBALS['fk_test']['now']];

        return $id;
    }

    public static function delete_lock($id)
    {
        unset(self::$rows[$id]);
    }

    public static function delete_lock_by_payment_id($payment_id)
    {
        foreach (self::$rows as $id => $row) {
            if ($row['payment_id'] === $payment_id) {
                unset(self::$rows[$id]);
            }
        }
    }
}

class FakeApi
{
    public $payment;
    public $created = [];
    public $refunds = [];

    public function payment_retrieve($id) { return $this->payment; }
    public function payment_create($data) { $this->created[] = $data; return $this->payment; }
    public function refund_create($txn, $data) { $this->refunds[] = [$txn, $data]; return (object) ['id' => 're_123']; }
}

class FakePayment
{
    public $id = 'pay_1';
    public $amount;
    public $currency = 'EUR';
    public $metadata = [];
    public $paid;

    public function __construct($order_id, $amount, $paid = true)
    {
        $this->metadata = ['order_id' => $order_id];
        $this->amount   = $amount;
        $this->paid     = $paid;
    }

    public function __get($name) { return 'is_paid' === $name ? $this->paid : null; }
}

class_alias('FakeGateway', 'Payplug\\PayplugWoocommerce\\Gateway\\PayplugGateway', false);

class FakeGateway
{
    public $payplug_api;

    public function __construct() { $this->payplug_api = new FakeApi(); }
    public function init_payplug() {}
    public static function log($message) { $GLOBALS['fk_test']['logs'][] = $message; }
}

/* ------------------------- WooCommerce / FunnelKit ------------------------- */

class WC_Order
{
    public $id;
    public $total;
    public $currency = 'EUR';
    public $paid     = false;
    public $txn      = '';
    public $completed_with;

    public function __construct($id, $total, $txn = 'pay_1')
    {
        $this->id    = $id;
        $this->total = $total;
        $this->txn   = $txn;
    }

    public function get_id() { return $this->id; }
    public function get_total() { return $this->total; }
    public function get_currency() { return $this->currency; }
    public function get_transaction_id() { return $this->txn; }
    public function is_paid() { return $this->paid; }
    public function payment_complete($txn = '') { $this->paid = true; $this->completed_with = $txn; }
    public function add_order_note($note) { $GLOBALS['fk_test']['notes'][] = $note; }
}

class FakeWC
{
    public $session;
    public $cart;

    public function payment_gateways() { return new FakeGateways(); }
}

class FakeGateways
{
    public function payment_gateways() { return ['payplug' => $GLOBALS['fk_test']['gateway']]; }
}

function WC()
{
    static $wc = null;
    if (null === $wc) {
        $wc          = new FakeWC();
        $wc->session = new class {
            public function get_customer_id() { return 'cust1'; }
        };
        $wc->cart = new class {
            public function get_cart_hash() { return 'hash1'; }
        };
    }

    return $wc;
}

class WFOCU_Gateway
{
    public $key = 'payplug';

    public function __construct() {}
    public function get_key() { return $this->key; }
    public function handle_result($ok, $message = '') { return ['success' => $ok, 'message' => $message]; }
    public function handle_api_error($a, $b, $order) { $GLOBALS['fk_test']['notes'][] = $a; }
}

class WFOCU_Public
{
    public static function get_instance() { return new self(); }
}

function WFOCU_Core()
{
    static $core = null;
    if (null === $core) {
        $core = new class {
            public $funnels;
            public $data;
            public $log;
            public function __construct()
            {
                $this->funnels = new class {
                    public function get_funnel_option($k) { return 'batching'; }
                };
                $this->data = new class {
                    public function get($k) { return null; }
                    public function set($k, $v) {}
                    public function get_parent_order() { return null; }
                    public function get_funnel_id() { return 1; }
                    public function get_current_offer() { return 19; }
                };
                $this->log = new class {
                    public function log($m) { $GLOBALS['fk_test']['logs'][] = $m; }
                };
            }
        };
    }

    return $core;
}

require dirname(__DIR__) . '/payplug-funnelkit-connector.php';
require dirname(__DIR__) . '/includes/class-wfocu-gateway-integration-payplug.php';

abstract class FkTestCase extends \PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        fk_test_reset();
        $GLOBALS['fk_test']['gateway'] = new FakeGateway();
    }

    protected function api(): FakeApi
    {
        return $GLOBALS['fk_test']['gateway']->payplug_api;
    }
}
