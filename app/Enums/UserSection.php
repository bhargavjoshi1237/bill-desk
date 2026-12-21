<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Screens an admin can show or hide for each operator. Entries and customers
 * are always available, since that is the day-to-day work.
 */
enum UserSection: string implements HasDescription, HasLabel
{
    case Dashboard = 'dashboard';
    case Payments = 'payments';
    case Outstanding = 'outstanding';
    case Reports = 'reports';
    case DailyBalance = 'daily_balance';

    public function getLabel(): string
    {
        return match ($this) {
            self::Dashboard => __('Dashboard figures'),
            self::Payments => __('Payments list'),
            self::Outstanding => __('Outstanding & dues'),
            self::Reports => __('Reports'),
            self::DailyBalance => __('Daily balance'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Dashboard => __('Day-wise totals, stats and charts on the dashboard.'),
            self::Payments => __('The list of all payments received.'),
            self::Outstanding => __('Who owes how much, and taking their payment.'),
            self::Reports => __('Period reports and exports.'),
            self::DailyBalance => __('Portal and account balances, customer advances and dues.'),
        };
    }

    /**
     * What an operator sees until an admin picks otherwise.
     *
     * @return array<string>
     */
    public static function defaults(): array
    {
        return [self::Payments->value, self::Outstanding->value];
    }
}
