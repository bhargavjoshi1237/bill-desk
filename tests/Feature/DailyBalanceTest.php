<?php

namespace Tests\Feature;

use App\Exports\DailyBalanceExport;
use App\Filament\Pages\DailyBalance;
use App\Models\DailyBalance as DailyBalanceLine;
use App\Models\Entry;
use App\Models\Payment;
use App\Models\User;
use App\Reports\ReportService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class DailyBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Seeded entries are on 25 Oct: Rahul owes 1,02,500, Amit paid in full, Rajesh owes 42,000.
        Carbon::setTestNow('2026-10-27 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@example.com')->first());
    }

    public function test_pending_counts_entries_and_payments_before_the_day(): void
    {
        $reports = app(ReportService::class);

        // Nothing was owed before the first entries were made.
        $this->assertTrue($reports->pendingAtStartOf(CarbonImmutable::parse('2026-10-25'))->isEmpty());

        $rajesh = Entry::whereHas('customer', fn ($q) => $q->where('name', 'Rajesh'))->first();
        Payment::factory()->create(['entry_id' => $rajesh->id, 'amount' => 42000, 'paid_on' => '2026-10-26']);

        // At the start of the 26th Rajesh's payment hasn't come in yet.
        $pending = $reports->pendingAtStartOf(CarbonImmutable::parse('2026-10-26'));
        $this->assertSame(['Rahul' => '102500.00', 'Rajesh' => '42000.00'], $pending->pluck('outstanding', 'name')->all());

        // By the 27th it has.
        $pending = $reports->pendingAtStartOf(CarbonImmutable::parse('2026-10-27'));
        $this->assertSame(['Rahul' => '102500.00'], $pending->pluck('outstanding', 'name')->all());
    }

    public function test_saving_balances_and_copying_them_to_the_next_day(): void
    {
        Livewire::test(DailyBalance::class)
            // The date first: picking a day reloads the lines.
            ->fillForm(['date' => '2026-10-26'])
            ->fillForm([
                'lines' => [
                    ['name' => 'MOS', 'amount' => 7990, 'note' => null],
                    ['name' => 'DHARM LEVANA', 'amount' => -1500.50, 'note' => 'advance'],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['MOS' => '7990.00', 'DHARM LEVANA' => '-1500.50'],
            DailyBalanceLine::query()->whereDate('balance_date', '2026-10-26')->orderBy('sort')->pluck('amount', 'name')->all(),
        );

        // Today has nothing saved yet, so the 26th's lines are offered as a start.
        Livewire::test(DailyBalance::class)
            ->assertSet('copiedFrom', '26-10-2026')
            ->assertSchemaStateSet(['date' => '2026-10-27'])
            ->assertSee('7990');

        $data = DailyBalanceExport::data(CarbonImmutable::parse('2026-10-26'));
        $this->assertSame('6489.50', $data['balances_total']);
        $this->assertSame('144500.00', $data['pending_total']);
        $this->assertSame('150989.50', $data['grand_total']);
    }

    public function test_exports_download(): void
    {
        Livewire::test(DailyBalance::class)->callAction('excel')->assertFileDownloaded('daily-balance-2026-10-27.xlsx');
        Livewire::test(DailyBalance::class)->callAction('pdf')->assertFileDownloaded('daily-balance-2026-10-27.pdf');
    }
}
