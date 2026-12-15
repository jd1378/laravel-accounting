<?php

namespace Jd1378\Accounting\Posting;

use Jd1378\Accounting\Enums\TransferKind;
use LogicException;

/**
 * Turns balanced lines into balanced transfers. Deterministic (the same set
 * of lines always gives the same transfers, whatever order they were written
 * in), integer-only and without multiplication. A line of PHP_INT_MIN (whose
 * negation does not fit) and a balance paired with itself are refused.
 *
 * Per currency, debit lines are matched against credit lines twice:
 *   A. on units: each step moves min(units left) and min(base left);
 *   B. on base left over (rounding, exchange results, revaluation): rows of
 *      amount 0.
 * Which debit ends up paired with which credit carries no meaning; readers
 * work from the entry, never from the pairing.
 *
 * @internal
 */
final class Pairer
{
    /**
     * @param  list<ResolvedLine>  $lines  balanced per currency in amount and base amount
     * @return list<PairedTransfer>
     */
    public static function pair(array $lines): array
    {
        $byCurrency = [];
        foreach ($lines as $line) {
            if ($line->amount === PHP_INT_MIN || $line->baseAmount === PHP_INT_MIN) {
                throw new LogicException('A line amount does not fit a 64-bit integer once negated.');
            }
            if ($line->amount === 0 && $line->baseAmount === 0) {
                continue;
            }
            if (($line->amount > 0 && $line->baseAmount < 0) || ($line->amount < 0 && $line->baseAmount > 0)) {
                throw new LogicException('A line cannot move units and base amount in opposite directions.');
            }
            $byCurrency[$line->currency][] = $line;
        }
        ksort($byCurrency, SORT_STRING);

        $out = [];
        foreach ($byCurrency as $currency => $group) {
            // Each key built once, not once per comparison.
            $keys = array_map(self::sortKey(...), $group);
            asort($keys, SORT_STRING);
            $group = array_map(fn (int $i) => $group[$i], array_keys($keys));
            $debits = [];
            $credits = [];
            foreach ($group as $line) {
                if ($line->isDebit()) {
                    $debits[] = [$line, $line->amount, $line->baseAmount];
                } else {
                    $credits[] = [$line, -$line->amount, -$line->baseAmount];
                }
            }

            self::pass($debits, $credits, (string) $currency, true, $out);
            self::pass($debits, $credits, (string) $currency, false, $out);

            foreach ([...$debits, ...$credits] as [, $units, $base]) {
                if ($units !== 0 || $base !== 0) {
                    throw new LogicException("Lines in {$currency} do not balance; nothing to pair them with.");
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: ResolvedLine, 1: int, 2: int}>  $debits
     * @param  list<array{0: ResolvedLine, 1: int, 2: int}>  $credits
     * @param  list<PairedTransfer>  $out
     */
    private static function pass(array &$debits, array &$credits, string $currency, bool $onUnits, array &$out): void
    {
        $dim = $onUnits ? 1 : 2;
        $i = 0;
        $j = 0;
        while ($i < count($debits) && $j < count($credits)) {
            if ($debits[$i][$dim] === 0) {
                $i++;
                continue;
            }
            if ($credits[$j][$dim] === 0) {
                $j++;
                continue;
            }
            if ($debits[$i][0]->accountCode === $credits[$j][0]->accountCode && $debits[$i][0]->partyKey() === $credits[$j][0]->partyKey()) {
                // Callers never put one balance on both sides; a transfer to itself means they did.
                throw new LogicException("Account {$debits[$i][0]->accountCode} would be paired with itself.");
            }
            $units = $onUnits ? min($debits[$i][1], $credits[$j][1]) : 0;
            $base = min($debits[$i][2], $credits[$j][2]);
            $debits[$i][1] -= $units;
            $credits[$j][1] -= $units;
            $debits[$i][2] -= $base;
            $credits[$j][2] -= $base;
            $out[] = new PairedTransfer(
                $debits[$i][0],
                $credits[$j][0],
                $currency,
                $units,
                $base,
                self::kind($debits[$i][0], $credits[$j][0]),
            );
        }
    }

    private static function kind(ResolvedLine $a, ResolvedLine $b): TransferKind
    {
        return $a->kind !== TransferKind::Normal ? $a->kind : $b->kind;
    }

    private static function sortKey(ResolvedLine $l): string
    {
        return implode("\x1f", [
            $l->isDebit() ? '0' : '1', $l->accountCode, $l->partyKey(),
            sprintf('%020d', abs($l->amount)), sprintf('%020d', abs($l->baseAmount)), $l->memo === null ? '0' : '1'.$l->memo, $l->kind->value,
        ]);
    }
}
