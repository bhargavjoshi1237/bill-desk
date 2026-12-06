<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Exports\DailyBalanceExport;
use App\Exports\Spreadsheet;
use App\Filament\Resources\Customers\CustomerResource;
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
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Opening balance report for one day, like the "DAILY BALANCE REPORT" sheet:
 * staff type what each portal / account holds at the start of the day, the
 * customer pending list comes from the entries, and both add up to a grand
 * total.
 *
 * @property-read Schema $form
 */
class DailyBalance extends Page implements HasTable
{
    use InteractsWithTable;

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

    /**
     * @var array<string, Collection<int, array<string, mixed>>>
     */
    private array $pendingByDay = [];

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

        $this->form->fill([
            'date' => $day->toDateString(),
            'lines' => $lines->map(fn (DailyBalanceLine $line): array => [
                'name' => $line->name,
                'amount' => (float) $line->amount,
                'note' => $line->note,
            ])->all(),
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
                        TextEntry::make('pending_total')
                            ->label(__('Customer pending'))
                            ->state($total('pending'))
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
                    ->columns(['default' => 2, 'lg' => 4]),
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
                EmbeddedTable::make(),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $day = CarbonImmutable::parse($state['date']);

        DB::transaction(function () use ($state, $day): void {
            // One by one so the activity log keeps the old amounts.
            $this->linesOn($day->toDateString())->each->delete();

            foreach (array_values($state['lines'] ?? []) as $sort => $line) {
                DailyBalanceLine::query()->create([
                    'balance_date' => $day->toDateString(),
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

    public function table(Table $table): Table
    {
        $bold = fn (array $record): ?FontWeight => $record['is_total'] ? FontWeight::Bold : null;

        return $table
            ->heading(fn (): string => __('Customer pending at the start of :date', ['date' => $this->day()->format('d-m-Y')]))
            ->description(__('Entries made before this day, less payments received before it.'))
            ->records(fn (): Collection => $this->pendingRows())
            ->columns([
                TextColumn::make('name')
                    ->label(__('Customer'))
                    ->description(fn (array $record): ?string => $record['mobile'])
                    ->url(fn (array $record): ?string => $record['customer_id'] ? CustomerResource::getUrl('view', ['record' => $record['customer_id']]) : null)
                    ->weight($bold),
                TextColumn::make('entries')
                    ->label(__('Open entries'))
                    ->alignCenter()
                    ->weight($bold),
                TextColumn::make('outstanding')
                    ->label(__('Outstanding'))
                    ->money()
                    ->alignEnd()
                    ->color('danger')
                    ->weight($bold),
            ])
            ->paginated(false)
            ->emptyStateHeading(__('No customer owed money at the start of this day'));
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
     * @return Collection<int, array<string, mixed>>
     */
    private function pending(): Collection
    {
        $date = $this->day()->toDateString();

        return $this->pendingByDay[$date] ??= app(ReportService::class)->pendingAtStartOf($this->day());
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    private function pendingRows(): Collection
    {
        $rows = $this->pending()->mapWithKeys(fn (array $row): array => ["customer-{$row['customer_id']}" => [...$row, 'is_total' => false]]);

        if ($rows->isEmpty()) {
            return $rows;
        }

        return $rows->put('total', [
            'customer_id' => null,
            'name' => __('Total'),
            'mobile' => null,
            'entries' => $rows->sum('entries'),
            'outstanding' => $this->totals()['pending'],
            'is_total' => true,
        ]);
    }

    /**
     * Totals from the lines as currently typed (not only as saved).
     *
     * @return array{balances: string, pending: string, grand: string}
     */
    private function totals(?Get $get = null): array
    {
        $lines = $get ? ($get('lines') ?? []) : ($this->data['lines'] ?? []);

        $balances = Money::fromPaise(collect($lines)->sum(fn (array $line): int => Money::toPaise($line['amount'] ?? 0)));
        $pending = Money::fromPaise($this->pending()->sum(fn (array $row): int => Money::toPaise($row['outstanding'])));

        return [
            'balances' => $balances,
            'pending' => $pending,
            'grand' => Money::add($balances, $pending),
        ];
    }

    /**
     * @return array<string>
     */
    private function nameSuggestions(): array
    {
        return Portal::query()->where('is_active', true)->pluck('name')
            ->merge(DailyBalanceLine::query()->distinct()->pluck('name'))
            ->unique(fn (string $name): string => mb_strtoupper($name))
            ->sort()
            ->values()
            ->all();
    }
}
