<?php

namespace App\Exports;

use App\Models\DailyBalance;
use App\Reports\ReportService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Sheets and PDF data for one day's opening balance report: saved portal /
 * account balances, what customers owed at the start of the day, and the
 * grand total of both.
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
                    [__('Customer pending'), (float) $data['pending_total']],
                    [__('Grand total'), (float) $data['grand_total']],
                ],
            ],
            __('Balances') => [
                'headings' => [__('Portal / account'), __('Amount'), __('Note')],
                'rows' => $data['balances']->map(fn (DailyBalance $line): array => [$line->name, (float) $line->amount, $line->note]),
            ],
            __('Customer pending') => [
                'headings' => [__('Customer'), __('Mobile'), __('Open entries'), __('Outstanding')],
                'rows' => $data['pending']->map(fn (array $row): array => [$row['name'], $row['mobile'], $row['entries'], (float) $row['outstanding']]),
            ],
        ];
    }

    /**
     * @return array{day: CarbonImmutable, balances: Collection<int, DailyBalance>, pending: Collection<int, array<string, mixed>>, balances_total: string, pending_total: string, grand_total: string}
     */
    public static function data(CarbonImmutable $day): array
    {
        $balances = DailyBalance::query()->whereDate('balance_date', $day->toDateString())->orderBy('sort')->orderBy('id')->get();
        $pending = app(ReportService::class)->pendingAtStartOf($day);

        $balancesTotal = Money::fromPaise($balances->sum(fn (DailyBalance $line): int => Money::toPaise($line->amount)));
        $pendingTotal = Money::fromPaise($pending->sum(fn (array $row): int => Money::toPaise($row['outstanding'])));

        return [
            'day' => $day,
            'balances' => $balances,
            'pending' => $pending,
            'balances_total' => $balancesTotal,
            'pending_total' => $pendingTotal,
            'grand_total' => Money::add($balancesTotal, $pendingTotal),
        ];
    }
}
