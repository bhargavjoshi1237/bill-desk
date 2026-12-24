<?php

namespace App\Providers;

use App\Backup\BackupReader;
use App\Policies\ActivityPolicy;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Activity::class, ActivityPolicy::class);

        // Shared hosts don't always tell PHP the request came over HTTPS.
        URL::forceHttps($this->app->isProduction());

        // Livewire stops every upload at 12 MB, too small for a backup with documents.
        // Other upload fields set their own, lower limit.
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.BackupReader::MAX_KILOBYTES]]);

        // Indian formats everywhere: 25-10-2026 and ₹1,02,500.00.
        Table::configureUsing(fn (Table $table) => $table
            ->defaultDateDisplayFormat('d-m-Y')
            ->defaultDateTimeDisplayFormat('d-m-Y h:i A')
            ->defaultNumberLocale('en_IN')
            ->defaultCurrency('inr'));

        Schema::configureUsing(fn (Schema $schema) => $schema
            ->defaultDateDisplayFormat('d-m-Y')
            ->defaultDateTimeDisplayFormat('d-m-Y h:i A')
            ->defaultNumberLocale('en_IN')
            ->defaultCurrency('inr'));

        DatePicker::configureUsing(fn (DatePicker $picker) => $picker
            ->native(false)
            ->displayFormat('d-m-Y')
            ->firstDayOfWeek(1)
            ->closeOnDateSelection());

        // Styled dropdowns everywhere instead of the browser's native <select>.
        Select::configureUsing(fn (Select $select) => $select->native(false));
        SelectFilter::configureUsing(fn (SelectFilter $filter) => $filter->native(false));

        Event::listen(Login::class, function (Login $event): void {
            activity('auth')->causedBy($event->user)->event('login')->log('Logged in');
        });
    }
}
