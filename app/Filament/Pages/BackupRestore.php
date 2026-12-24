<?php

namespace App\Filament\Pages;

use App\Backup\BackupReader;
use App\Backup\BackupRestorer;
use App\Backup\BackupTables;
use App\Backup\InvalidBackupException;
use App\Enums\NavigationGroup;
use App\Filament\Concerns\HasFormContentWidth;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\Activitylog\Models\Activity;
use Throwable;
use UnitEnum;

/**
 * Download everything in the app as one .zip, and add back from such a file
 * whatever is missing. Admins only.
 */
class BackupRestore extends Page
{
    use HasFormContentWidth;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Administration;

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'backup';

    /**
     * What the restore just done on this page did.
     *
     * @var array{tables: array<string, array{added: int, existing: int, skipped: int}>, files: int}|null
     */
    public ?array $result = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->is_active && $user->isAdmin();
    }

    public static function getNavigationLabel(): string
    {
        return __('Backup & restore');
    }

    public function getTitle(): string
    {
        return __('Backup & restore');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('restore')
                ->label(__('Restore from backup'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->modalDescription(__('Only missing records are added. Records already in the app are never changed or duplicated.'))
                ->modalSubmitActionLabel(__('Restore'))
                ->schema([
                    FileUpload::make('file')
                        ->label(__('Backup file'))
                        ->helperText(__('A .zip file downloaded from this page.'))
                        ->acceptedFileTypes(['application/zip', 'application/x-zip', 'application/x-zip-compressed'])
                        ->maxSize(BackupReader::MAX_KILOBYTES)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    if (! $this->restoreFrom($data['file'] ?? null)) {
                        $action->halt();
                    }
                }),
            Action::make('download')
                ->label(__('Download backup'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(fn (): string => route('backup.download')),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Backup restored'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->schema(fn (): array => $this->resultEntries())
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->visible(fn (): bool => $this->result !== null),
                Section::make(__('What a backup contains'))
                    ->description(__('One .zip file with everything below and the uploaded ID proof documents. It holds Aadhaar / PAN details and logins, so keep it somewhere private.'))
                    ->schema([
                        TextEntry::make('last_backup')
                            ->label(__('Last backup downloaded'))
                            ->state(fn (): ?string => $this->lastBackup())
                            ->placeholder(__('Never'))
                            ->columnSpanFull(),
                        ...array_map(
                            fn (string $table, string $label): TextEntry => TextEntry::make("count_{$table}")
                                ->label($label)
                                ->state(fn (): string => number_format(DB::table($table)->count())),
                            array_keys(BackupTables::labels()),
                            BackupTables::labels(),
                        ),
                    ])
                    ->columns(['default' => 2, 'sm' => 3, 'lg' => 4]),
                Section::make(__('How restoring works'))
                    ->schema([
                        TextEntry::make('how')
                            ->hiddenLabel()
                            ->state([
                                __('Only missing records are added. Records already in the app are never changed or duplicated.'),
                                __('Anything deleted after the backup was made comes back, including user logins.'),
                                __('If something goes wrong halfway, nothing is changed.'),
                            ])
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ]),
            ]);
    }

    /**
     * @return bool Whether the restore went through.
     */
    private function restoreFrom(mixed $file): bool
    {
        abort_unless(static::canAccess(), 403);

        // Anything but a fresh upload (e.g. a path typed into the request) is refused.
        if (! $file instanceof TemporaryUploadedFile) {
            return $this->failed(InvalidBackupException::notABackup()->getMessage());
        }

        try {
            $this->result = app(BackupRestorer::class)->restore(BackupReader::open($file->getRealPath()));
        } catch (InvalidBackupException $exception) {
            return $this->failed($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed(__('Something went wrong, so nothing was changed.'));
        }

        // It holds personal data, so don't wait for Livewire's daily clean-up.
        $file->delete();

        activity('backup')->causedBy(auth()->user())->event('restore')->log('Backup restored');

        Notification::make()
            ->success()
            ->title(__('Backup restored'))
            ->body(__(':added records added, :existing were already there.', [
                'added' => number_format(array_sum(array_column($this->result['tables'], 'added'))),
                'existing' => number_format(array_sum(array_column($this->result['tables'], 'existing'))),
            ]))
            ->send();

        return true;
    }

    private function failed(string $message): bool
    {
        Notification::make()
            ->danger()
            ->title(__('The backup was not restored'))
            ->body($message)
            ->persistent()
            ->send();

        return false;
    }

    /**
     * @return array<TextEntry>
     */
    private function resultEntries(): array
    {
        $entries = [];

        foreach ($this->result['tables'] ?? [] as $table => $counts) {
            $entries[] = TextEntry::make("result_{$table}")
                ->label(BackupTables::labels()[$table] ?? $table)
                ->state(__($counts['skipped'] > 0
                    ? ':added added, :existing already there, :skipped skipped'
                    : ':added added, :existing already there', array_map(number_format(...), $counts)))
                ->color($counts['added'] > 0 ? 'success' : 'gray');
        }

        $entries[] = TextEntry::make('result_files')
            ->label(__('ID proof documents'))
            ->state(__(':added added', ['added' => number_format($this->result['files'] ?? 0)]));

        return $entries;
    }

    private function lastBackup(): ?string
    {
        $activity = Activity::query()->with('causer')
            ->where('log_name', 'backup')
            ->where('event', 'backup')
            ->latest('id')
            ->first();

        return $activity
            ? $activity->created_at->format('d-m-Y h:i A').($activity->causer ? " ({$activity->causer->name})" : '')
            : null;
    }
}
