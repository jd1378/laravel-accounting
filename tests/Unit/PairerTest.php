<?php

namespace Jd1378\Accounting\Tests\Unit;

use Jd1378\Accounting\Posting\Pairer;
use Jd1378\Accounting\Posting\ResolvedLine;
use PHPUnit\Framework\TestCase;

class PairerTest extends TestCase
{
    public function test_a_one_to_many_entry_pairs_the_obvious_way(): void
    {
        $t = Pairer::pair([
            new ResolvedLine('1200', 'USD', 11_000, 11_000),
            new ResolvedLine('4000', 'USD', -10_000, -10_000),
            new ResolvedLine('2300', 'USD', -1_000, -1_000),
        ]);

        $this->assertSame([['1200', '2300', 1_000], ['1200', '4000', 10_000]],
            array_map(fn ($p) => [$p->debit->accountCode, $p->credit->accountCode, $p->amount], $t));
    }

    public function test_the_order_lines_are_written_in_does_not_matter(): void
    {
        $lines = [
            new ResolvedLine('A', 'USD', 500, 500), new ResolvedLine('B', 'USD', 700, 700),
            new ResolvedLine('C', 'USD', -900, -900), new ResolvedLine('D', 'USD', -300, -300),
        ];
        $shape = fn (array $ts) => array_map(fn ($p) => [$p->debit->accountCode, $p->credit->accountCode, $p->amount], $ts);

        $this->assertSame($shape(Pairer::pair($lines)), $shape(Pairer::pair(array_reverse($lines))));
    }

    /**
     * Property: for any lines balanced per currency in both amount and base
     * amount, every transfer is non-negative and not empty, and the transfers
     * reproduce every line exactly.
     */
    public function test_transfers_always_reproduce_the_lines(): void
    {
        mt_srand(42);
        for ($run = 0; $run < 500; $run++) {
            $lines = [];
            foreach (['USD', 'USDT'] as $currency) {
                $debits = $this->randomSplit(mt_rand(1, 1_000_000), mt_rand(1, 5));
                $credits = $this->randomSplit(array_sum($debits), mt_rand(1, 5));
                $debitBase = $this->randomSplit(mt_rand(0, 1_000_000), count($debits));
                $creditBase = $this->randomSplit(array_sum($debitBase), count($credits));
                foreach ($debits as $i => $a) {
                    $lines[] = new ResolvedLine("D{$i}", $currency, $a, $debitBase[$i]);
                }
                foreach ($credits as $i => $a) {
                    $lines[] = new ResolvedLine("C{$i}", $currency, -$a, -$creditBase[$i]);
                }
                // A base-only adjustment on both sides.
                $adj = mt_rand(0, 50);
                if ($adj > 0) {
                    $lines[] = new ResolvedLine('ADJ+', $currency, 0, $adj);
                    $lines[] = new ResolvedLine('ADJ-', $currency, 0, -$adj);
                }
            }

            $rebuilt = [];
            foreach (Pairer::pair($lines) as $t) {
                $this->assertGreaterThanOrEqual(0, $t->amount);
                $this->assertGreaterThanOrEqual(0, $t->baseAmount);
                $this->assertTrue($t->amount > 0 || $t->baseAmount > 0);
                $this->assertNotSame($t->debit->accountCode, $t->credit->accountCode);
                foreach ([[$t->debit, 1], [$t->credit, -1]] as [$line, $sign]) {
                    $k = $line->accountCode.'|'.$t->currency;
                    $rebuilt[$k][0] = ($rebuilt[$k][0] ?? 0) + $sign * $t->amount;
                    $rebuilt[$k][1] = ($rebuilt[$k][1] ?? 0) + $sign * $t->baseAmount;
                }
            }
            $expected = [];
            foreach ($lines as $l) {
                $k = $l->accountCode.'|'.$l->currency;
                $expected[$k][0] = ($expected[$k][0] ?? 0) + $l->amount;
                $expected[$k][1] = ($expected[$k][1] ?? 0) + $l->baseAmount;
            }
            ksort($rebuilt);
            ksort($expected);
            $this->assertSame($expected, $rebuilt, "run {$run}");
        }
    }

    /** @return list<int> */
    private function randomSplit(int $total, int $parts): array
    {
        $cuts = [];
        for ($i = 1; $i < $parts; $i++) {
            $cuts[] = mt_rand(0, $total);
        }
        sort($cuts);
        $out = [];
        $prev = 0;
        foreach ([...$cuts, $total] as $c) {
            $out[] = $c - $prev;
            $prev = $c;
        }

        return $out;
    }
}
