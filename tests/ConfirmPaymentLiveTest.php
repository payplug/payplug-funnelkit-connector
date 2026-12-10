<?php

final class ConfirmPaymentLiveTest extends FkTestCase
{
    private function order($id = 50, $total = '25.00')
    {
        $order                          = new WC_Order($id, $total, 'pay_1');
        $GLOBALS['fk_test']['orders'][$id] = $order;

        return $order;
    }

    public function testMatchingPaidPaymentCompletesTheOrderAndReleasesTheLock()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(50, 2500);

        $this->assertTrue(payplug_fk_confirm_payment_live($order));
        $this->assertTrue($order->paid);
        $this->assertSame('pay_1', $order->completed_with);
        $this->assertSame([], FakeLock::$rows);
    }

    public function testUnpaidPaymentDoesNotCompleteTheOrder()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(50, 2500, false);

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
        $this->assertFalse($order->paid);
    }

    public function testPaymentOfAnotherOrderIsRefused()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(51, 2500);

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
        $this->assertFalse($order->paid);
    }

    public function testWrongAmountIsRefused()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(50, 100);

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
        $this->assertFalse($order->paid);
    }

    public function testWrongCurrencyIsRefused()
    {
        $order                = $this->order();
        $payment              = new FakePayment(50, 2500);
        $payment->currency    = 'USD';
        $this->api()->payment = $payment;

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
        $this->assertFalse($order->paid);
    }

    public function testNoTransactionIdMeansNothingToConfirm()
    {
        $order      = $this->order();
        $order->txn = '';

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
    }

    public function testApiErrorReturnsFalse()
    {
        $order = $this->order();
        $this->api()->payment = null;

        $this->assertFalse(payplug_fk_confirm_payment_live($order));
    }

    public function testWhenTheIpnCompletesTheOrderMeanwhileItIsNotCompletedTwice()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(50, 2500);
        payplug_fk_try_lock('pay_1'); // the module IPN holds the lock
        $fresh              = new WC_Order(50, '25.00', 'pay_1');
        $fresh->paid        = true;
        $GLOBALS['fk_test']['orders'][50] = $fresh;

        $this->assertTrue(payplug_fk_confirm_payment_live($order));
        $this->assertNull($fresh->completed_with);
    }

    /**
     * @group slow
     */
    public function testWhenTheIpnIsStillRunningAfterThreeSecondsTheOrderIsCompletedAnyway()
    {
        $order              = $this->order();
        $this->api()->payment = new FakePayment(50, 2500);
        payplug_fk_try_lock('pay_1'); // the IPN holds the lock and never finishes

        $this->assertTrue(payplug_fk_confirm_payment_live($order));
        $this->assertTrue($order->paid);
        $this->assertCount(1, FakeLock::$rows, 'the lock of the IPN is not ours to release');
    }
}
