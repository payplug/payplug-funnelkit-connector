<?php

final class GatewayIntegrationTest extends FkTestCase
{
    private function gateway()
    {
        return WFOCU_Gateway_Integration_Payplug::get_instance();
    }

    public function testChargeIsDeclinedWithoutAnyApiCallWhenAnotherChargeRunsForTheSameOffer()
    {
        $order = new WC_Order(50, '25.00');
        payplug_fk_try_lock('fkup_50_19');

        $result = $this->gateway()->process_charge($order);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->api()->created);
    }

    public function testChargeLockIsReleasedWhenTheChargeFails()
    {
        $order = new WC_Order(50, '25.00'); // no source order: the charge throws

        $result = $this->gateway()->process_charge($order);

        $this->assertFalse($result['success']);
        $this->assertSame([], FakeLock::$rows);
    }

    public function testRefundIsRefusedWithoutValidNonce()
    {
        $GLOBALS['fk_test']['nonce_ok'] = false;
        $_POST                          = ['txn_id' => 'pay_9', 'amt' => '10'];

        $this->assertFalse($this->gateway()->process_refund_offer(new WC_Order(50, '25.00')));
        $this->assertSame([], $this->api()->refunds);
    }

    public function testRefundIsRefusedWithoutPermission()
    {
        $GLOBALS['fk_test']['can'] = false;
        $_POST                     = ['txn_id' => 'pay_9', 'amt' => '10'];

        $this->assertFalse($this->gateway()->process_refund_offer(new WC_Order(50, '25.00')));
        $this->assertSame([], $this->api()->refunds);
    }

    public function testRefundWithNonceAndPermissionReadsTheCleanedValues()
    {
        $_POST = ['txn_id' => 'pay_9<b>', 'amt' => '10', 'offer_id' => '19'];

        $result = $this->gateway()->process_refund_offer(new WC_Order(50, '25.00'));

        $this->assertSame('re_123', $result);
        $this->assertSame('pay_9', $this->api()->refunds[0][0]);
        $this->assertSame(1000, $this->api()->refunds[0][1]['amount']);
    }

    public function testRefundUsesTheNonceAndCapabilityNamesOfFunnelKit()
    {
        $_POST = ['txn_id' => 'pay_9', 'amt' => '10'];

        $this->gateway()->process_refund_offer(new WC_Order(50, '25.00'));

        $this->assertSame([['wfocu_admin_refund_offer', 'nonce']], $GLOBALS['fk_test']['nonce_calls']);
        $this->assertSame(['manage_woocommerce'], $GLOBALS['fk_test']['cap_calls']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
    }
}
