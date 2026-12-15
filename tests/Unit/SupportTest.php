<?php

namespace Jd1378\Accounting\Tests\Unit;

use Jd1378\Accounting\Periods\PeriodCertificate;
use Jd1378\Accounting\Support\Ints;
use PHPUnit\Framework\TestCase;

class SupportTest extends TestCase
{
    public function test_a_certificate_checksum_cannot_collide_through_party_ids(): void
    {
        $row = fn (string $party, int $net) => (object) ['account_id' => 'acc', 'currency' => 'USD', 'party_key' => $party,
            'net_amount' => $net, 'base_debit' => 0, 'base_credit' => 0];
        $a = PeriodCertificate::of([$row('T:x", 1, 0, 0]'."\n".'["acc", "USD", "T:y', 5)], 2);
        $b = PeriodCertificate::of([$row('T:x', 1), $row('T:y', 5)], 2);

        $this->assertNotSame($a->checksum, $b->checksum);
    }

    public function test_integer_helpers_refuse_instead_of_overflowing(): void
    {
        $this->assertSame(PHP_INT_MAX, Ints::fromDb('9223372036854775807'));
        $this->assertSame(PHP_INT_MIN, Ints::fromDb('-9223372036854775808'));
        $this->assertSame(12, Ints::fromDb('12.000'));
        $this->assertSame(0, Ints::fromDb(null));
        foreach ([fn () => Ints::fromDb('9223372036854775808'), fn () => Ints::fromDb('-9223372036854775809'), fn () => Ints::fromDb('12.5'),
            fn () => Ints::add(PHP_INT_MAX, 1), fn () => Ints::neg(PHP_INT_MIN), fn () => Ints::sum([PHP_INT_MAX, 1])] as $call) {
            try {
                $call();
                $this->fail('overflowed');
            } catch (\OverflowException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_isolation_levels_are_normalized_across_drivers(): void
    {
        $this->assertSame('read committed', \Jd1378\Accounting\Support\AccountingDb::normalizeIsolation('READ-COMMITTED'));
        $this->assertSame('repeatable read', \Jd1378\Accounting\Support\AccountingDb::normalizeIsolation('REPEATABLE-READ'));
        $this->assertSame('read committed', \Jd1378\Accounting\Support\AccountingDb::normalizeIsolation('read committed'));
        $this->assertSame('serializable', \Jd1378\Accounting\Support\AccountingDb::normalizeIsolation(' SERIALIZABLE '));
    }
}
