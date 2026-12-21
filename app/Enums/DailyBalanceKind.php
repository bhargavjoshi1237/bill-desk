<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What a daily balance line is: money in a portal / account, a customer's
 * advance (they left money with us, so it isn't ours), or a customer's due
 * (they owe us).
 */
enum DailyBalanceKind: string implements HasColor, HasLabel
{
    case Balance = 'balance';
    case Advance = 'advance';
    case Due = 'due';

    public function getLabel(): string
    {
        return match ($this) {
            self::Balance => __('Balance'),
            self::Advance => __('Advance (jama)'),
            self::Due => __('Due'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Balance => 'gray',
            self::Advance => 'success',
            self::Due => 'danger',
        };
    }
}
