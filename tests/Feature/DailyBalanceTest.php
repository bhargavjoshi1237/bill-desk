<?php

namespace Tests\Feature;

use App\Exports\DailyBalanceExport;
use App\Filament\Pages\DailyBalance;
use App\Models\DailyBalance as DailyBalanceLine;
use App\Models\User;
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
                'customer_lines' => [
                    ['name' => 'Suresh', 'kind' => 'advance', 'amount' => 500, 'note' => null],
                    ['name' => 'Ramesh', 'kind' => 'due', 'amount' => 1200, 'note' => 'cash on Monday'],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['MOS' => '7990.00', 'DHARM LEVANA' => '-1500.50', 'Suresh' => '500.00', 'Ramesh' => '1200.00'],
            DailyBalanceLine::query()->whereDate('balance_date', '2026-10-26')->orderBy('sort')->pluck('amount', 'name')->all(),
        );
        $this->assertSame(
            ['MOS' => 'balance', 'DHARM LEVANA' => 'balance', 'Suresh' => 'advance', 'Ramesh' => 'due'],
            DailyBalanceLine::query()->whereDate('balance_date', '2026-10-26')->orderBy('sort')->get()->mapWithKeys(fn ($line) => [$line->name => $line->kind->value])->all(),
        );

        // Today has nothing saved yet, so the 26th's lines are offered as a start.
        Livewire::test(DailyBalance::class)
            ->assertSet('copiedFrom', '26-10-2026')
            ->assertSchemaStateSet(['date' => '2026-10-27'])
            ->assertSet('data.lines', fn (array $lines): bool => array_column($lines, 'name') === ['MOS', 'DHARM LEVANA']
                && array_map(floatval(...), array_column($lines, 'amount')) === [7990.0, -1500.5])
            ->assertSet('data.customer_lines', fn (array $lines): bool => array_column($lines, 'name') === ['Suresh', 'Ramesh']);

        // Grand total = balances + due − advance; what customers owe on entries isn't part of it.
        $data = DailyBalanceExport::data(CarbonImmutable::parse('2026-10-26'));
        $this->assertSame('6489.50', $data['balances_total']);
        $this->assertSame('500.00', $data['advance_total']);
        $this->assertSame('1200.00', $data['due_total']);
        $this->assertSame('7189.50', $data['grand_total']);
    }

    public function test_operators_need_the_daily_balance_section(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);

        $this->actingAs($operator)->get(DailyBalance::getUrl())->assertForbidden();

        $operator->update(['sections' => ['daily_balance']]);

        $this->actingAs($operator)->get(DailyBalance::getUrl())->assertOk();
    }

    public function test_exports_download(): void
    {
        Livewire::test(DailyBalance::class)->callAction('excel')->assertFileDownloaded('daily-balance-2026-10-27.xlsx');
        Livewire::test(DailyBalance::class)->callAction('pdf')->assertFileDownloaded('daily-balance-2026-10-27.pdf');
    }
}
