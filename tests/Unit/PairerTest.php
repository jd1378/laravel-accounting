<?php

namespace Jd1378\Accounting\Tests\Unit;

use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Posting\Pairer;
use Jd1378\Accounting\Posting\ResolvedLine;
use LogicException;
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
     * amount, every transfer is non-negative and not empty, never meets one
     * balance (account and party) on both sides, and the transfers reproduce
     * every line exactly, party included.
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
                // Some lines share account W, told apart by party (a debit
                // party never equals a credit party, so no balance meets itself).
                foreach ($debits as $i => $a) {
                    $shared = mt_rand(0, 1) === 1;
                    $lines[] = new ResolvedLine($shared ? 'W' : "D{$i}", $currency, $a, $debitBase[$i], $shared ? 'user' : null, $shared ? "d{$i}" : null);
                }
                foreach ($credits as $i => $a) {
                    $shared = mt_rand(0, 1) === 1;
                    $lines[] = new ResolvedLine($shared ? 'W' : "C{$i}", $currency, -$a, -$creditBase[$i], $shared ? 'user' : null, $shared ? "c{$i}" : null);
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
                $this->assertNotSame($t->debit->accountCode.'|'.$t->debit->partyKey(), $t->credit->accountCode.'|'.$t->credit->partyKey());
                foreach ([[$t->debit, 1], [$t->credit, -1]] as [$line, $sign]) {
                    $k = $line->accountCode.'|'.$line->partyKey().'|'.$t->currency;
                    $rebuilt[$k][0] = ($rebuilt[$k][0] ?? 0) + $sign * $t->amount;
                    $rebuilt[$k][1] = ($rebuilt[$k][1] ?? 0) + $sign * $t->baseAmount;
                }
            }
            $expected = [];
            foreach ($lines as $l) {
                $k = $l->accountCode.'|'.$l->partyKey().'|'.$l->currency;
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

    public function test_lines_it_cannot_store_are_refused(): void
    {
        foreach ([
            'opposite directions' => [new ResolvedLine('A', 'USD', 5, -5), new ResolvedLine('B', 'USD', -5, 5)],
            'unbalanced' => [new ResolvedLine('A', 'USD', 5, 5), new ResolvedLine('B', 'USD', -4, -4)],
            'paired with itself' => [new ResolvedLine('A', 'USD', 5, 5), new ResolvedLine('A', 'USD', -5, -5)],
            'PHP_INT_MIN' => [new ResolvedLine('A', 'USD', PHP_INT_MAX, PHP_INT_MAX), new ResolvedLine('B', 'USD', 1, 1),
                new ResolvedLine('C', 'USD', PHP_INT_MIN, PHP_INT_MIN)],
        ] as $what => $lines) {
            try {
                Pairer::pair($lines);
                $this->fail("paired lines with {$what}");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_one_account_pairs_between_two_parties(): void
    {
        $t = Pairer::pair([new ResolvedLine('2150', 'USD', 5, 5, 'user', '1'), new ResolvedLine('2150', 'USD', -5, -5, 'user', '2')]);

        $this->assertSame([['user:1', 'user:2']], array_map(fn ($p) => [$p->debit->partyKey(), $p->credit->partyKey()], $t));
    }

    public function test_lines_differing_only_in_kind_pair_the_same_whatever_their_order(): void
    {
        $lines = [
            new ResolvedLine('1000', 'USD', 100, 100), new ResolvedLine('1000', 'USD', 100, 100, kind: TransferKind::Exchange),
            new ResolvedLine('2000', 'USD', -100, -100), new ResolvedLine('3000', 'USD', -100, -100),
        ];
        $shape = fn (array $ts) => array_map(fn ($p) => [$p->debit->accountCode, $p->credit->accountCode, $p->kind->value], $ts);

        $this->assertSame($shape(Pairer::pair($lines)), $shape(Pairer::pair([$lines[1], $lines[0], $lines[2], $lines[3]])));
    }

    public function test_a_null_and_an_empty_memo_pair_the_same_whatever_their_order(): void
    {
        $lines = [
            new ResolvedLine('1200', 'USD', 100, 100, memo: null), new ResolvedLine('1200', 'USD', 100, 100, memo: ''),
            new ResolvedLine('2000', 'USD', -200, -200),
        ];
        $shape = fn (array $ts) => array_map(fn ($p) => [$p->debit->memo, $p->amount], $ts);

        $this->assertSame($shape(Pairer::pair($lines)), $shape(Pairer::pair([$lines[1], $lines[0], $lines[2]])));
    }
}
