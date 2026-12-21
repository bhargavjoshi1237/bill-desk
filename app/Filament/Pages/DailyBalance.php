<?php

namespace App\Filament\Pages;

use App\Enums\DailyBalanceKind;
use App\Enums\NavigationGroup;
use App\Enums\UserSection;
use App\Exports\DailyBalanceExport;
use App\Exports\Spreadsheet;
use App\Models\DailyBalance as DailyBalanceLine;
use App\Models\Portal;
use App\Pdf\PdfDocument;
use App\Reports\ReportService;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Opening balance report for one day, like the "DAILY BALANCE REPORT" sheet:
 * staff type what each portal / account holds at the start of the day, plus
 * customer advances (money left with us) and dues they track by hand.
 * Grand total = balances + dues − advances. What customers owe on entries
 * is on the Outstanding page, not here.
 *
 * @property-read Schema $form
 */
class DailyBalance extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Reports;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'daily-balance';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Set when the lines shown were copied from an earlier day and not saved yet.
     */
    public ?string $copiedFrom = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->canSee(UserSection::DailyBalance) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Daily balance');
    }

    public function getTitle(): string
    {
        return __('Daily balance');
    }

    public function mount(): void
    {
        $this->loadDay(today()->toDateString());
    }

    /**
     * Fill the form with the day's saved lines, or with the latest earlier
     * day's lines as a starting point.
     */
    public function loadDay(?string $date): void
    {
        $day = CarbonImmutable::parse($date ?: today());
        $lines = $this->linesOn($day->toDateString());
        $this->copiedFrom = null;

        if ($lines->isEmpty() && ($previous = DailyBalanceLine::query()->whereDate('balance_date', '<', $day->toDateString())->max('balance_date'))) {
            $previous = CarbonImmutable::parse($previous);
            $lines = $this->linesOn($previous->toDateString());
            $this->copiedFrom = $previous->format('d-m-Y');
        }

        [$balances, $customers] = $lines->partition(fn (DailyBalanceLine $line): bool => $line->kind === DailyBalanceKind::Balance);

        $this->form->fill([
            'date' => $day->toDateString(),
            'lines' => $balances->map(fn (DailyBalanceLine $line): array => [
                'name' => $line->name,
                'amount' => (float) $line->amount,
                'note' => $line->note,
            ])->values()->all(),
            'customer_lines' => $customers->map(fn (DailyBalanceLine $line): array => [
                'name' => $line->name,
                'kind' => $line->kind->value,
                'amount' => (float) $line->amount,
                'note' => $line->note,
            ])->values()->all(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $total = fn (string $key): \Closure => fn (Get $get): string => Money::format($this->totals($get)[$key]);

        return $schema
            ->components([
                Section::make()
                    ->schema([
                        DatePicker::make('date')
                            ->label(__('Date'))
                            ->maxDate(today())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (?string $state) => $this->loadDay($state)),
                        TextEntry::make('balances_total')
                            ->label(__('Portal & account balances'))
                            ->state($total('balances'))
                            ->size(TextSize::Large)
                            ->weight(FontWeight::Bold),
                        TextEntry::make('advance_total')
                            ->label(__('Customer advance (jama)'))
                            ->state($total('advance'))
                            ->size(TextSize::Large)
                            ->weight(FontWeight::Bold)
                            ->color('success'),
                        TextEntry::make('due_total')
                            ->label(__('Customer due'))
                            ->state($total('due'))
                            ->size(TextSize::Large)
                            ->weight(FontWeight::Bold)
                            ->color('danger'),
                        TextEntry::make('grand_total')
                            ->label(__('Grand total'))
                            ->state($total('grand'))
                            ->size(TextSize::Large)
                            ->weight(FontWeight::Bold)
                            ->color('primary'),
                    ])
                    ->columns(['default' => 2, 'lg' => 5]),
                Section::make(__('Portal & account balances'))
                    ->icon(Heroicon::OutlinedBuildingLibrary)
                    ->description(fn (): string => $this->copiedFrom
                        ? __('Not saved yet for this day. Copied from :date — update the amounts and save.', ['date' => $this->copiedFrom])
                        : __('What each portal or account holds at the start of the day. Use a minus amount for money owed.'))
                    ->schema([
                        Repeater::make('lines')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make(__('Portal / account')),
                                TableColumn::make(__('Amount')),
                                TableColumn::make(__('Note')),
                            ])
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('Portal / account'))
                                    ->datalist(fn (): array => $this->nameSuggestions())
                                    ->required()
                                    ->maxLength(100),
                                TextInput::make('amount')
                                    ->label(__('Amount'))
                                    ->numeric()
                                    ->prefix('₹')
                                    ->step(0.01)
                                    ->required()
                                    ->live(onBlur: true),
                                TextInput::make('note')
                                    ->label(__('Note'))
                                    ->maxLength(255),
                            ])
                            ->defaultItems(0)
                            ->reorderable()
                            ->addActionLabel(__('Add line'))
                            ->live(),
                    ]),
                Section::make(__('Customer advance & due'))
                    ->icon(Heroicon::OutlinedUsers)
                    ->description(__('Money a customer left with us (advance / jama) or still owes us (due), with their name. Grand total = balances + due − advance.'))
                    ->schema([
                        Repeater::make('customer_lines')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make(__('Customer')),
                                TableColumn::make(__('Advance / due')),
                                TableColumn::make(__('Amount')),
                                TableColumn::make(__('Note')),
                            ])
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('Customer'))
                                    ->datalist(fn (): array => $this->customerSuggestions())
                                    ->required()
                                    ->maxLength(100),
                                Select::make('kind')
                                    ->label(__('Advance / due'))
                                    ->options([
                                        DailyBalanceKind::Advance->value => DailyBalanceKind::Advance->getLabel(),
                                        DailyBalanceKind::Due->value => DailyBalanceKind::Due->getLabel(),
                                    ])
                                    ->default(DailyBalanceKind::Advance->value)
                                    ->selectablePlaceholder(false)
                                    ->required()
                                    ->live(),
                                TextInput::make('amount')
                                    ->label(__('Amount'))
                                    ->numeric()
                                    ->prefix('₹')
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->required()
                                    ->live(onBlur: true),
                                TextInput::make('note')
                                    ->label(__('Note'))
                                    ->maxLength(255),
                            ])
                            ->defaultItems(0)
                            ->reorderable()
                            ->addActionLabel(__('Add customer'))
                            ->live(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label(__('Save balances'))
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ]),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $day = CarbonImmutable::parse($state['date']);

        $lines = collect(array_values($state['lines'] ?? []))
            ->map(fn (array $line): array => [...$line, 'kind' => DailyBalanceKind::Balance->value])
            ->concat(array_values($state['customer_lines'] ?? []))
            ->values();

        DB::transaction(function () use ($lines, $day): void {
            // One by one so the activity log keeps the old amounts.
            $this->linesOn($day->toDateString())->each->delete();

            foreach ($lines as $sort => $line) {
                DailyBalanceLine::query()->create([
                    'balance_date' => $day->toDateString(),
                    'kind' => $line['kind'],
                    'name' => trim($line['name']),
                    'amount' => $line['amount'],
                    'note' => $line['note'] ?? null,
                    'sort' => $sort,
                ]);
            }
        });

        $this->copiedFrom = null;

        Notification::make()
            ->success()
            ->title(__('Balances saved for :date', ['date' => $day->format('d-m-Y')]))
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('excel')
                    ->label(__('Excel (.xlsx)'))
                    ->icon(Heroicon::OutlinedTableCells)
                    ->action(fn () => Spreadsheet::download('daily-balance-'.$this->day()->toDateString(), DailyBalanceExport::sheets($this->day()))),
                Action::make('pdf')
                    ->label(__('PDF'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->action(fn () => PdfDocument::download('daily-balance', fn (): array => DailyBalanceExport::data($this->day()), 'daily-balance-'.$this->day()->toDateString())),
            ])
                ->label(__('Export'))
                ->tooltip(__('Exports the saved balances for the selected day.'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->button()
                ->color('gray'),
        ];
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['date'] ?? today());
    }

    /**
     * @return Collection<int, DailyBalanceLine>
     */
    private function linesOn(string $date): Collection
    {
        return DailyBalanceLine::query()->whereDate('balance_date', $date)->orderBy('sort')->orderBy('id')->get();
    }

    /**
     * Totals from the lines as currently typed (not only as saved).
     *
     * @return array{balances: string, advance: string, due: string, grand: string}
     */
    private function totals(Get $get): array
    {
        $sum = fn (iterable $lines): int => collect($lines)->sum(fn (array $line): int => Money::toPaise($line['amount'] ?? 0));
        $customers = collect($get('customer_lines') ?? []);

        $balances = $sum($get('lines') ?? []);
        $advance = $sum($customers->where('kind', DailyBalanceKind::Advance->value));
        $due = $sum($customers->where('kind', DailyBalanceKind::Due->value));

        return [
            'balances' => Money::fromPaise($balances),
            'advance' => Money::fromPaise($advance),
            'due' => Money::fromPaise($due),
            'grand' => Money::fromPaise($balances + $due - $advance),
        ];
    }

    /**
     * @return array<string>
     */
    private function nameSuggestions(): array
    {
        return Portal::query()->where('is_active', true)->pluck('name')
            ->merge(DailyBalanceLine::query()->where('kind', DailyBalanceKind::Balance)->distinct()->pluck('name'))
            ->unique(fn (string $name): string => mb_strtoupper($name))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Names typed on earlier days plus customers who owe on entries right now.
     *
     * @return array<string>
     */
    private function customerSuggestions(): array
    {
        return DailyBalanceLine::query()->where('kind', '!=', DailyBalanceKind::Balance)->distinct()->pluck('name')
            ->merge(app(ReportService::class)->outstandingCustomersQuery()->pluck('name'))
            ->unique(fn (string $name): string => mb_strtoupper($name))
            ->sort()
            ->values()
            ->all();
    }
}
