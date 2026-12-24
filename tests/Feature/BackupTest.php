<?php

namespace Tests\Feature;

use App\Backup\BackupReader;
use App\Backup\BackupRestorer;
use App\Backup\BackupTables;
use App\Backup\BackupWriter;
use App\Backup\InvalidBackupException;
use App\Enums\DailyBalanceKind;
use App\Enums\EntryStatus;
use App\Filament\Pages\BackupRestore;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\DailyBalance;
use App\Models\Entry;
use App\Models\Payment;
use App\Models\Portal;
use App\Models\User;
use App\Support\Settings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Carbon::setTestNow('2026-10-25 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@example.com')->first());
    }

    protected function tearDown(): void
    {
        array_map(fn (string $file) => @unlink($file), $this->files);

        parent::tearDown();
    }

    public function test_every_table_is_backed_up_or_left_out_on_purpose(): void
    {
        $leftOut = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'sessions'];

        $this->assertEqualsCanonicalizing([...BackupTables::names(), ...$leftOut], array_column(Schema::getTables(), 'name'));
        $this->assertSame(BackupTables::names(), array_keys(BackupTables::labels()));
    }

    public function test_only_admins_can_download_a_backup(): void
    {
        $this->get('/backup/download')
            ->assertOk()
            ->assertDownload('bill-desk-backup-2026-10-25-120000.zip')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertTrue(Activity::query()->where('log_name', 'backup')->where('event', 'backup')->exists());

        $this->actingAs(User::where('email', 'operator@example.com')->first())->get('/backup/download')->assertForbidden();
        $this->actingAs(User::factory()->admin()->inactive()->create())->get('/backup/download')->assertForbidden();

        auth()->logout();
        $this->get('/backup/download')->assertRedirect('/admin/login');
    }

    public function test_a_backup_holds_every_record_but_no_login_tokens(): void
    {
        DB::table('users')->update(['remember_token' => 'secret-token']);

        $zip = new ZipArchive;
        $zip->open($this->backup());
        $manifest = json_decode($zip->getFromName('manifest.json'), true);

        $this->assertSame($this->counts(), $manifest['tables']);
        $this->assertSame(3, $manifest['tables']['entries']);
        $this->assertStringContainsString('Rahul', $zip->getFromName('data/customers.json'));
        $this->assertStringNotContainsString('secret-token', $zip->getFromName('data/users.json'));
    }

    public function test_restoring_over_the_same_data_changes_nothing(): void
    {
        $backup = $this->backup();
        $before = $this->contents();

        $result = $this->restore($backup);

        $this->assertSame(0, $this->total($result, 'added'));
        $this->assertSame(0, $this->total($result, 'skipped'));
        $this->assertSame(array_sum($this->counts()), $this->total($result, 'existing'));
        $this->assertEquals($before, $this->contents());
    }

    public function test_records_edited_after_the_backup_are_kept_as_they_are(): void
    {
        $backup = $this->backup();

        $this->travel(1)->days();
        $rahul = Customer::where('name', 'Rahul')->first();
        $rahul->update(['name' => 'Rahul Sharma', 'mobile' => '9000000009']);
        $rahul->entries()->first()->update(['bill_amount' => 123456]);
        $counts = $this->counts();

        $this->restore($backup);

        $this->assertSame($counts, $this->counts());
        $this->assertSame('Rahul Sharma', $rahul->refresh()->name);
        $this->assertSame('123456.00', $rahul->entries()->first()->bill_amount);
    }

    public function test_deleted_records_come_back_with_their_own_id_and_amounts(): void
    {
        $rajesh = Customer::where('name', 'Rajesh')->first();
        $entry = $rajesh->entries()->first();
        $payment = $entry->payments()->first();
        $backup = $this->backup();

        $entry->delete();
        $rajesh->delete();

        $result = $this->restore($backup);

        $this->assertSame(['added' => 1, 'existing' => 2, 'skipped' => 0], $result['tables']['customers']);
        $this->assertSame(['added' => 1, 'existing' => 2, 'skipped' => 0], $result['tables']['entries']);
        $this->assertSame($rajesh->getAttributes()['mobile'], Customer::findOrFail($rajesh->id)->mobile);
        $this->assertSame('42000.00', Entry::findOrFail($entry->id)->outstanding);
        $this->assertSame($entry->id, Payment::findOrFail($payment->id)->entry_id);
    }

    public function test_a_restored_payment_counts_on_its_entry_again(): void
    {
        $entry = Customer::where('name', 'Amit')->first()->entries()->first();
        $backup = $this->backup();

        $entry->payments()->first()->delete();
        $this->assertSame('51250.00', $entry->refresh()->outstanding);

        $this->restore($backup);

        $this->assertSame('0.00', $entry->refresh()->outstanding);
        $this->assertSame(EntryStatus::Paid, $entry->status);
    }

    public function test_a_payment_typed_in_again_is_not_doubled(): void
    {
        $entry = Customer::where('name', 'Amit')->first()->entries()->first();
        $payment = $entry->payments()->first();
        $backup = $this->backup();

        $this->travel(1)->days();
        $payment->delete();
        $entry->payments()->create($payment->only(['paid_on', 'amount', 'mode', 'reference']));

        $this->restore($backup);

        $this->assertSame(1, $entry->payments()->count());
        $this->assertSame('51250.00', $entry->refresh()->amount_received);
    }

    public function test_real_repeats_are_all_kept(): void
    {
        $rahul = Customer::where('name', 'Rahul')->first();
        $rahul->entries()->first()->replicate()->save();
        $backup = $this->backup();

        $rahul->entries()->orderBy('id')->first()->delete();
        $this->restore($backup);
        $this->assertSame(2, $rahul->entries()->count());

        $this->restore($backup);
        $this->assertSame(2, $rahul->entries()->count());
    }

    public function test_restoring_into_another_app_links_records_to_the_right_parents(): void
    {
        $rahulId = Customer::where('name', 'Rahul')->value('id');
        $entryId = Entry::where('customer_id', $rahulId)->value('id');
        $backup = $this->backup();

        $this->emptyTheApp();
        $this->travel(1)->days();

        // The new app already uses the same ids for other records, and has some of the same masters.
        $admin = User::factory()->admin()->create(['id' => User::max('id') + 1, 'email' => 'Admin@example.com']);
        $this->actingAs($admin);
        $hdfc = Bank::factory()->create(['id' => 1, 'name' => 'HDFC Bank']);
        $digiSeva = Portal::factory()->create(['id' => 1, 'name' => 'Digi Seva']);
        $stranger = Customer::factory()->create(['id' => $rahulId, 'name' => 'Someone Else', 'mobile' => '9000000001']);
        $strangersEntry = Entry::factory()->create(['id' => $entryId, 'customer_id' => $stranger->id, 'bank_id' => $hdfc->id, 'portal_id' => $digiSeva->id, 'bill_amount' => 700]);

        $result = $this->restore($backup);

        $this->assertSame(0, $this->total($result, 'skipped'));
        $this->assertSame(16, Bank::count());
        $this->assertSame(2, Portal::count());
        $this->assertSame(4, Customer::count());
        $this->assertSame(4, Entry::count());
        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['admin@example.com'])->count());

        $this->assertSame('Someone Else', $stranger->refresh()->name);
        $this->assertSame('700.00', $strangersEntry->refresh()->bill_amount);
        $this->assertSame(1, $stranger->entries()->count());

        $rahul = Customer::where('name', 'Rahul')->sole();
        $this->assertNotSame($stranger->id, $rahul->id);
        $this->assertSame('Axis Bank', $rahul->entries()->sole()->bank->name);
        $this->assertSame('MOS', $rahul->entries()->sole()->portal->name);
        $this->assertTrue($rahul->entries()->sole()->card->customer->is($rahul));

        $amit = Customer::where('name', 'Amit')->sole()->entries()->sole();
        $this->assertSame($hdfc->id, $amit->bank_id);
        $this->assertSame($digiSeva->id, $amit->portal_id);
        $this->assertSame('51250.00', $amit->payments()->sole()->amount);
        $this->assertTrue($amit->creator->is($admin));

        // The history follows the records to their new ids.
        $this->assertTrue(Activity::query()->where('subject_type', Customer::class)->where('subject_id', $rahul->id)->where('event', 'created')->exists());

        // A second time there is nothing left to add, and new records still get free ids.
        $counts = $this->counts();
        $this->assertSame(0, $this->total($this->restore($backup), 'added'));
        $this->assertSame($counts, $this->counts());

        $new = Entry::factory()->create(['customer_id' => $rahul->id]);
        $this->assertSame(5, Entry::count());
        $this->assertSame((int) Entry::max('id'), $new->id);
    }

    public function test_a_day_of_balances_saved_again_is_not_doubled(): void
    {
        $line = fn (string $date, int $amount) => DailyBalance::query()->create([
            'balance_date' => $date, 'kind' => DailyBalanceKind::Balance, 'name' => 'MOS', 'amount' => $amount,
        ]);

        $line('2026-10-23', 100);
        $line('2026-10-24', 200);
        $backup = $this->backup();

        // Saving a day replaces its lines; the other day is lost altogether.
        $this->travel(1)->days();
        DailyBalance::query()->get()->each->delete();
        $line('2026-10-24', 250);

        $this->restore($backup);

        $this->assertSame(['100.00', '250.00'], DailyBalance::query()->orderBy('balance_date')->get()->pluck('amount')->all());
    }

    public function test_documents_are_backed_up_and_put_back(): void
    {
        Storage::disk('local')->put('id-proofs/aadhaar.jpg', 'photo');
        Storage::disk('local')->put('id-proofs/kept.jpg', 'old photo');
        Storage::disk('local')->put('other/private.txt', 'not part of a backup');
        Customer::where('name', 'Rahul')->first()->update(['id_proof_files' => ['id-proofs/aadhaar.jpg', 'id-proofs/kept.jpg', 'id-proofs/gone.jpg']]);

        $backup = $this->backup();
        Storage::disk('local')->delete('id-proofs/aadhaar.jpg');
        Storage::disk('local')->put('id-proofs/kept.jpg', 'new photo');

        $this->assertSame(1, $this->restore($backup)['files']);
        $this->assertSame('photo', Storage::disk('local')->get('id-proofs/aadhaar.jpg'));
        $this->assertSame('new photo', Storage::disk('local')->get('id-proofs/kept.jpg'));

        $zip = new ZipArchive;
        $zip->open($backup);
        $this->assertFalse($zip->locateName('files/other/private.txt'));
        $this->assertSame(['id-proofs/gone.jpg'], json_decode($zip->getFromName('manifest.json'), true)['missing_files']);
    }

    public function test_settings_are_restored_and_used_right_away(): void
    {
        Settings::set(['business_name' => 'Shree Bill Desk']);
        $backup = $this->backup();

        DB::table('settings')->delete();
        Settings::flush();
        $this->assertNotSame('Shree Bill Desk', Settings::businessName());

        $this->restore($backup);
        $this->assertSame('Shree Bill Desk', Settings::businessName());
    }

    public function test_other_and_damaged_files_are_refused(): void
    {
        $text = $this->file();
        file_put_contents($text, 'not a zip');

        $otherZip = $this->file();
        $this->changeZip($otherZip, ['readme.txt' => 'hello'], ZipArchive::OVERWRITE);

        $damaged = $this->backup();
        $this->changeZip($damaged, ['data/activity_log.json' => '[]']);

        $newer = $this->backup();
        $this->changeZip($newer, ['manifest.json' => json_encode(['app' => 'bill-desk', 'format' => 99, 'tables' => []])]);

        DB::table('payments')->delete();

        foreach ([$text, $otherZip, $damaged, $newer] as $file) {
            try {
                $this->restore($file);
                $this->fail('The file should have been refused.');
            } catch (InvalidBackupException) {
                $this->assertSame(0, Payment::count());
            }
        }
    }

    public function test_restoring_from_the_page(): void
    {
        $contents = file_get_contents($this->backup());
        DB::table('payments')->delete();

        Livewire::test(BackupRestore::class)
            ->callAction('restore', ['file' => UploadedFile::fake()->createWithContent('backup.zip', $contents)])
            ->assertHasNoFormErrors()
            ->assertNotified('Backup restored')
            ->assertSee('2 added, 0 already there');

        $this->assertSame(2, Payment::count());
        $this->assertTrue(Activity::query()->where('log_name', 'backup')->where('event', 'restore')->exists());
        $this->get('/admin/activity-log')->assertOk()->assertSee('Backup restored');

        Livewire::test(BackupRestore::class)
            ->callAction('restore', ['file' => UploadedFile::fake()->createWithContent('photos.zip', 'something else')])
            ->assertNotified('The backup was not restored');
    }

    private function backup(): string
    {
        return $this->files[] = app(BackupWriter::class)->create();
    }

    private function file(): string
    {
        return $this->files[] = tempnam(sys_get_temp_dir(), 'bill-desk-test-');
    }

    /**
     * @param  array<string, string>  $contents
     */
    private function changeZip(string $path, array $contents, int $flags = 0): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, $flags));

        foreach ($contents as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    /**
     * @return array{tables: array<string, array{added: int, existing: int, skipped: int}>, files: int}
     */
    private function restore(string $path): array
    {
        return app(BackupRestorer::class)->restore(BackupReader::open($path));
    }

    /**
     * @param  array{tables: array<string, array<string, int>>}  $result
     */
    private function total(array $result, string $key): int
    {
        return array_sum(array_column($result['tables'], $key));
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return collect(BackupTables::names())->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    /**
     * @return array<string, array<int, object>>
     */
    private function contents(): array
    {
        return collect(BackupTables::names())->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
    }

    private function emptyTheApp(): void
    {
        foreach (array_reverse(BackupTables::names()) as $table) {
            DB::table($table)->delete();
        }
    }
}
