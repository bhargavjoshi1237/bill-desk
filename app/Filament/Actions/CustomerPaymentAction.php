<?php

namespace App\Filament\Actions;

use App\Enums\PaymentMode;
use App\Models\Customer;
use App\Models\Entry;
use App\Models\Payment;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * "Record payment" on a customer: takes money against their old outstanding
 * in one go and spreads it over their unpaid entries, oldest first. Part
 * payments are fine; the newest entries simply stay open.
 */
final class CustomerPaymentAction
{
    public static function make(): Action
    {
        return Action::make('customerPayment')
            ->label(__('Record payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->visible(fn (Customer $record): bool => Money::toPaise(self::owed($record)) > 0
                && auth()->user()->can('create', Payment::class))
            ->modalHeading(fn (Customer $record): string => __('Record payment from :customer', ['customer' => $record->name]))
            ->modalDescription(fn (Customer $record): string => __(':customer owes :amount. The payment is applied to the oldest unpaid entries first.', [
                'customer' => $record->name,
                'amount' => Money::format(self::owed($record)),
            ]))
            ->fillForm(fn (Customer $record): array => [
                'paid_on' => today()->toDateString(),
                'amount' => self::owed($record),
                'mode' => PaymentMode::Cash->value,
            ])
            ->schema(fn (Customer $record): array => [
                DatePicker::make('paid_on')
                    ->label(__('Payment date'))
                    ->maxDate(today())
                    ->required(),
                TextInput::make('amount')
                    ->label(__('Amount received'))
                    ->numeric()
                    ->prefix('₹')
                    ->minValue(0.01)
                    ->step(0.01)
                    ->required()
                    ->helperText(__('Maximum allowed: :amount', ['amount' => Money::format(self::owed($record))]))
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            if (Money::toPaise($value) > Money::toPaise(self::owed($record))) {
                                $fail(__('This is more than the customer owes (:amount).', ['amount' => Money::format(self::owed($record))]));
                            }
                        },
                    ]),
                ToggleButtons::make('mode')
                    ->label(__('Payment mode'))
                    ->options(PaymentMode::class)
                    ->inline()
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('reference')
                    ->label(__('Reference / UTR / Cheque no.'))
                    ->maxLength(255),
                Textarea::make('notes')
                    ->label(__('Notes'))
                    ->rows(2),
            ])
            ->action(function (Customer $record, array $data): void {
                $count = DB::transaction(fn (): int => self::apply($record, $data));

                Notification::make()
                    ->success()
                    ->title(__('Payment recorded'))
                    ->body(trans_choice('Applied to :count entry. Outstanding is now :amount.|Applied to :count entries. Outstanding is now :amount.', $count, [
                        'amount' => Money::format(self::owed($record, fresh: true)),
                    ]))
                    ->send();
            });
    }

    /**
     * What the customer owes right now. The outstanding table already loads
     * it as outstanding_total; elsewhere it is summed from the open entries.
     */
    public static function owed(Customer $customer, bool $fresh = false): string
    {
        if (! $fresh && isset($customer->outstanding_total)) {
            return Money::fromPaise(Money::toPaise($customer->outstanding_total));
        }

        return Money::fromPaise(Money::toPaise($customer->entries()->open()->sum('outstanding')));
    }

    /**
     * One payment per entry, oldest unpaid entry first, until the money runs out.
     *
     * @param  array<string, mixed>  $data
     * @return int How many entries got a payment.
     */
    private static function apply(Customer $customer, array $data): int
    {
        $remaining = Money::toPaise($data['amount']);
        $count = 0;

        $entries = $customer->entries()->open()
            ->orderBy('entry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($entries as $entry) {
            /** @var Entry $entry */
            if ($remaining <= 0) {
                break;
            }

            $paise = min($remaining, Money::toPaise($entry->outstanding));

            if ($paise <= 0) {
                continue;
            }

            $entry->payments()->create([
                'paid_on' => $data['paid_on'],
                'amount' => Money::fromPaise($paise),
                'mode' => $data['mode'],
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $remaining -= $paise;
            $count++;
        }

        return $count;
    }
}
