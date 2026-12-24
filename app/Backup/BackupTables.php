<?php

namespace App\Backup;

use App\Models\Bank;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\DailyBalance;
use App\Models\Entry;
use App\Models\Payment;
use App\Models\Portal;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;

/**
 * Which tables a backup holds, and how a restore recognises a record that is
 * already in the app. Add every new business table here (BackupTest fails
 * until you do). Sessions, cache and queue tables are left out on purpose.
 */
final class BackupTables
{
    /**
     * Parents come before the tables that point to them.
     *
     * A record with the same id and creation time is always the same record.
     * Otherwise it is recognised by:
     * - unique: a column only one record can have.
     * - same: columns that all have to be equal. Each record in the app can
     *   stand for only one in the backup, so real repeats are kept.
     * - set: the app replaces all rows with this value together, so if it has
     *   any, it keeps its own.
     */
    public const IDENTITY = [
        'users' => ['unique' => 'email'],
        'settings' => ['unique' => 'key'],
        'banks' => ['unique' => 'name'],
        'portals' => ['unique' => 'name'],
        'customers' => ['unique' => 'mobile', 'same' => ['name', 'mobile', 'created_at']],
        'customer_cards' => ['same' => ['customer_id', 'bank_id', 'last_four']],
        'entries' => ['same' => ['customer_id', 'customer_card_id', 'bank_id', 'portal_id', 'entry_date', 'bill_amount']],
        'payments' => ['same' => ['entry_id', 'paid_on', 'amount', 'mode', 'reference']],
        'wallet_transactions' => ['same' => ['portal_id', 'transaction_date', 'type', 'amount', 'reference']],
        'daily_balances' => ['set' => 'balance_date'],
        'activity_log' => ['same' => ['created_at', 'log_name', 'event', 'description', 'subject_type', 'subject_id', 'causer_id']],
    ];

    /**
     * Columns that never leave the app.
     */
    public const HIDDEN = ['remember_token'];

    /**
     * Tables behind the record types named in the activity log.
     */
    public const MODELS = [
        User::class => 'users',
        Setting::class => 'settings',
        Bank::class => 'banks',
        Portal::class => 'portals',
        Customer::class => 'customers',
        CustomerCard::class => 'customer_cards',
        Entry::class => 'entries',
        Payment::class => 'payments',
        WalletTransaction::class => 'wallet_transactions',
        DailyBalance::class => 'daily_balances',
    ];

    /**
     * @return array<string>
     */
    public static function names(): array
    {
        return array_keys(self::IDENTITY);
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'users' => __('Users'),
            'settings' => __('Settings'),
            'banks' => __('Banks'),
            'portals' => __('Portals'),
            'customers' => __('Customers'),
            'customer_cards' => __('Credit cards'),
            'entries' => __('Entries'),
            'payments' => __('Payments'),
            'wallet_transactions' => __('Wallet top-ups'),
            'daily_balances' => __('Daily balance'),
            'activity_log' => __('Activity log'),
        ];
    }
}
