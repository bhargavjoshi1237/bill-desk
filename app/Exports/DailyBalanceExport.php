<?php

namespace App\Exports;

use App\Enums\DailyBalanceKind;
use App\Models\DailyBalance;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Sheets and PDF data for one day's opening balance report: saved portal /
 * account balances, customer advances and dues typed in by hand, and the
 * grand total (balances + dues − advances).
 */
final class DailyBalanceExport
{
    /**
     * @return array<string, array{headings: array<string>, rows: iterable<array<mixed>>}>
     */
    public static function sheets(CarbonImmutable $day): array
    {
        $data = self::data($day);

        return [
            __('Summary') => [
                'headings' => [__('Measure'), __('Value')],
                'rows' => [
                    [__('Date'), $day],
                    [__('Portal & account balances'), (float) $data['balances_total']],
                    [__('Customer advance (jama)'), (float) $data['advance_total']],
                    [__('Customer due'), (float) $data['due_total']],
                    [__('Grand total'), (float) $data['grand_total']],
                ],
            ],
            __('Balances') => [
                'headings' => [__('Portal / account'), __('Amount'), __('Note')],
                'rows' => $data['balances']->map(fn (DailyBalance $line): array => [$line->name, (float) $line->amount, $line->note]),
            ],
            __('Customer advance & due') => [
                'headings' => [__('Customer'), __('Advance / due'), __('Amount'), __('Note')],
                'rows' => $data['customers']->map(fn (DailyBalance $line): array => [$line->name, $line->kind->getLabel(), (float) $line->amount, $line->note]),
            ],
        ];
    }

    /**
     * @return array{day: CarbonImmutable, balances: Collection<int, DailyBalance>, customers: Collection<int, DailyBalance>, balances_total: string, advance_total: string, due_total: string, grand_total: string}
     */
    public static function data(CarbonImmutable $day): array
    {
        $lines = DailyBalance::query()->whereDate('balance_date', $day->toDateString())->orderBy('sort')->orderBy('id')->get();
        [$balances, $customers] = $lines->partition(fn (DailyBalance $line): bool => $line->kind === DailyBalanceKind::Balance);

        $sum = fn (Collection $lines): int => $lines->sum(fn (DailyBalance $line): int => Money::toPaise($line->amount));
        $balancesTotal = $sum($balances);
        $advanceTotal = $sum($customers->where('kind', DailyBalanceKind::Advance));
        $dueTotal = $sum($customers->where('kind', DailyBalanceKind::Due));

        return [
            'day' => $day,
            'balances' => $balances->values(),
            'customers' => $customers->values(),
            'balances_total' => Money::fromPaise($balancesTotal),
            'advance_total' => Money::fromPaise($advanceTotal),
            'due_total' => Money::fromPaise($dueTotal),
            'grand_total' => Money::fromPaise($balancesTotal + $dueTotal - $advanceTotal),
        ];
    }
}
