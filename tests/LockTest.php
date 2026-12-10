<?php

final class LockTest extends FkTestCase
{
    public function testFirstRequestGetsTheLock()
    {
        $id = payplug_fk_try_lock('fkco_a');

        $this->assertIsInt($id);
        $this->assertCount(1, FakeLock::$rows);
    }

    public function testSecondRequestIsRefusedAndRemovesItsOwnRow()
    {
        $first  = payplug_fk_try_lock('fkco_a');
        $second = payplug_fk_try_lock('fkco_a');

        $this->assertIsInt($first);
        $this->assertFalse($second);
        $this->assertSame([$first], array_keys(FakeLock::$rows));
    }

    public function testDifferentKeysDoNotBlockEachOther()
    {
        $this->assertIsInt(payplug_fk_try_lock('fkco_a'));
        $this->assertIsInt(payplug_fk_try_lock('fkco_b'));
    }

    public function testRowOlderThanTwoMinutesIsIgnored()
    {
        payplug_fk_try_lock('fkco_a');
        $GLOBALS['fk_test']['now'] += 121;

        $this->assertIsInt(payplug_fk_try_lock('fkco_a'));
    }

    public function testKeyIsCutAtFiftyCharacters()
    {
        $long = str_repeat('x', 80);
        payplug_fk_try_lock($long);

        $this->assertSame(str_repeat('x', 50), FakeLock::$rows[1]['payment_id']);
    }

    public function testReleaseByIdAllowsANewLock()
    {
        $id = payplug_fk_try_lock('fkco_a');
        payplug_fk_release_lock($id);

        $this->assertSame([], FakeLock::$rows);
        $this->assertIsInt(payplug_fk_try_lock('fkco_a'));
    }

    public function testReleaseByKeyRemovesTheRowsOfThatKey()
    {
        payplug_fk_try_lock('pay_1');
        payplug_fk_try_lock('pay_2');
        payplug_fk_release_lock(0, 'pay_1');

        $this->assertCount(1, FakeLock::$rows);
        $this->assertSame('pay_2', FakeLock::$rows[2]['payment_id']);
    }
}
