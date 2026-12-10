<?php

final class GuardCheckoutTest extends FkTestCase
{
    public function testOtherPaymentMethodTakesNoLock()
    {
        $GLOBALS['fk_test']['method'] = 'bacs';

        payplug_fk_guard_duplicate_checkout();

        $this->assertSame([], FakeLock::$rows);
        $this->assertSame([], $GLOBALS['fk_test']['notices']);
    }

    public function testFirstPayplugRequestTakesTheLock()
    {
        $GLOBALS['fk_test']['method'] = 'payplug';

        payplug_fk_guard_duplicate_checkout();

        $this->assertCount(1, FakeLock::$rows);
        $this->assertSame([], $GLOBALS['fk_test']['notices']);
    }

    public function testSecondRequestForTheSameCartIsRefusedWithANotice()
    {
        $GLOBALS['fk_test']['method'] = 'payplug';

        payplug_fk_guard_duplicate_checkout();
        payplug_fk_guard_duplicate_checkout();

        $this->assertCount(1, FakeLock::$rows);
        $this->assertCount(1, $GLOBALS['fk_test']['notices']);
        $this->assertSame('error', $GLOBALS['fk_test']['notices'][0][0]);
    }
}
