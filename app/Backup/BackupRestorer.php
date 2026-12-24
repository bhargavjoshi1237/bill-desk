<?php

namespace App\Backup;

use App\Models\Entry;
use App\Support\Money;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Adds whatever a backup has and the app doesn't. Records already in the app
 * are never changed, so restoring the same file twice adds nothing.
 *
 * Records keep their id (entry numbers are printed on receipts) unless the
 * app uses it for something else; then they get a new one and everything
 * pointing to them follows. Rows are written directly, not through the
 * models, so amounts stay as they were and the activity log isn't flooded.
 */
final class BackupRestorer
{
    private const CHUNK = 200;

    /**
     * Id in the backup => id in the app, per table.
     *
     * @var array<string, array<int, int>>
     */
    private array $ids = [];

    /**
     * @return array{tables: array<string, array{added: int, existing: int, skipped: int}>, files: int}
     */
    public function restore(BackupReader $backup): array
    {
        // Read it all first, so a damaged file is refused before anything is written.
        $rows = [];

        foreach (BackupTables::names() as $table) {
            $rows[$table] = $backup->rows($table);
        }

        $this->ids = [];

        $results = DB::transaction(fn (): array => collect($rows)
            ->map(fn (array $rows, string $table): array => $this->restoreTable($table, $rows))
            ->all());

        Settings::flush();

        return ['tables' => $results, 'files' => $this->restoreFiles($backup)];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{added: int, existing: int, skipped: int}
     */
    private function restoreTable(string $table, array $rows): array
    {
        if ($rows === []) {
            return ['added' => 0, 'existing' => 0, 'skipped' => 0];
        }

        $columns = collect(Schema::getColumns($table))->keyBy('name')->all();
        $parents = $this->parents($table);
        $linked = [];

        foreach ($rows as $row) {
            if (($row = $this->link($table, $row, $parents, $columns)) !== null) {
                $linked[$row['id']] = $row;
            }
        }

        $identity = BackupTables::IDENTITY[$table];
        $existing = DB::table($table)->orderBy('id')
            ->get(array_values(array_unique(['id', 'created_at', ...array_values((array) ($identity['unique'] ?? [])), ...($identity['same'] ?? []), ...array_values((array) ($identity['set'] ?? []))])))
            ->keyBy('id');

        $matches = $this->match($identity, $linked, $existing, array_map(fn (array $column): string => $column['type_name'], $columns));
        $nextId = max([0, ...$existing->keys()->all(), ...array_keys($linked)]) + 1;
        $new = [];

        foreach ($linked as $id => $row) {
            if (array_key_exists($id, $matches)) {
                if ($matches[$id] !== null) {
                    $this->ids[$table][$id] = $matches[$id];
                }

                continue;
            }

            $row['id'] = $existing->has($id) ? $nextId++ : $id;
            $this->ids[$table][$id] = $row['id'];
            $new[] = $this->values($row, $columns);
        }

        foreach (array_chunk($new, self::CHUNK) as $chunk) {
            DB::table($table)->insert($chunk);
        }

        if ($new !== []) {
            $this->moveIdCounter($table);
        }

        if ($table === 'payments') {
            $this->retotalEntries($new);
        }

        return [
            'added' => count($new),
            'existing' => count($matches),
            'skipped' => count($rows) - count($linked),
        ];
    }

    /**
     * Columns that point to another backed-up table. Read from the database,
     * so a new foreign key needs no change here.
     *
     * @return array<string, string> column => table
     */
    private function parents(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->filter(fn (array $key): bool => count($key['columns']) === 1 && isset(BackupTables::IDENTITY[$key['foreign_table']]))
            ->mapWithKeys(fn (array $key): array => [$key['columns'][0] => $key['foreign_table']])
            ->all();
    }

    /**
     * Point the row at the ids its parents have in the app. Null when a
     * parent it can't do without is in neither the backup nor the app.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $parents
     * @param  array<string, array<string, mixed>>  $columns
     * @return array<string, mixed>|null
     */
    private function link(string $table, array $row, array $parents, array $columns): ?array
    {
        foreach ($parents as $column => $parent) {
            if (($row[$column] ?? null) === null) {
                continue;
            }

            $row[$column] = $this->ids[$parent][$row[$column]] ?? null;

            if ($row[$column] === null && ! $columns[$column]['nullable']) {
                return null;
            }
        }

        if ($table === 'activity_log') {
            foreach (['subject', 'causer'] as $morph) {
                $parent = BackupTables::MODELS[$row["{$morph}_type"] ?? ''] ?? null;
                $id = $row["{$morph}_id"] ?? null;

                // Records deleted before the backup are only known by their old id.
                if ($parent !== null && $id !== null) {
                    $row["{$morph}_id"] = $this->ids[$parent][$id] ?? $id;
                }
            }
        }

        return $row;
    }

    /**
     * Find the backup rows that are already in the app (see BackupTables).
     *
     * @param  array<string, mixed>  $identity
     * @param  array<int, array<string, mixed>>  $rows  By their id in the backup.
     * @param  Collection<int, object>  $existing  By id.
     * @param  array<string, string>  $types
     * @return array<int, int|null> Id in the backup => id in the app, if a single record stands for it.
     */
    private function match(array $identity, array $rows, Collection $existing, array $types): array
    {
        $key = fn (array|object $row, array $columns): string => json_encode(array_map(
            fn (string $column): string => self::normalize(((array) $row)[$column] ?? null, $types[$column] ?? ''),
            $columns,
        ));

        if (isset($identity['set'])) {
            $kept = $existing->mapWithKeys(fn (object $row): array => [$key($row, [$identity['set']]) => true]);

            return array_map(
                fn (): null => null,
                array_filter($rows, fn (array $row): bool => $kept->has($key($row, [$identity['set']]))),
            );
        }

        $matches = [];

        foreach ($rows as $id => $row) {
            if ($existing->has($id)
                && filled($row['created_at'] ?? null)
                && $key($row, ['created_at']) === $key($existing[$id], ['created_at'])) {
                $matches[$id] = $id;
            }
        }

        if (isset($identity['unique'])) {
            $column = $identity['unique'];
            $owners = $existing->filter(fn (object $row): bool => filled($row->{$column}))
                ->mapWithKeys(fn (object $row, int $id): array => [$key($row, [$column]) => $id]);

            foreach (array_diff_key($rows, $matches) as $id => $row) {
                if (filled($row[$column] ?? null) && $owners->has($key($row, [$column]))) {
                    $matches[$id] = $owners[$key($row, [$column])];
                }
            }
        }

        if (isset($identity['same'])) {
            $unclaimed = [];

            foreach ($existing->except(array_values($matches)) as $id => $row) {
                $unclaimed[$key($row, $identity['same'])][] = $id;
            }

            foreach (array_diff_key($rows, $matches) as $id => $row) {
                $same = $key($row, $identity['same']);

                if (! empty($unclaimed[$same])) {
                    $matches[$id] = array_shift($unclaimed[$same]);
                }
            }
        }

        return $matches;
    }

    /**
     * SQLite and Postgres write the same value differently (100000 and
     * "100000.00", or a date with and without a time).
     */
    private static function normalize(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'date' => substr((string) $value, 0, 10),
            'datetime', 'timestamp', 'timestamptz' => CarbonImmutable::parse($value)->format('Y-m-d H:i:s'),
            'numeric', 'decimal' => number_format((float) $value, 3, '.', ''),
            default => mb_strtolower(trim((string) $value)),
        };
    }

    /**
     * Keep the columns this version of the app has, as the types it expects.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function values(array $row, array $columns): array
    {
        $values = array_diff_key(array_intersect_key($row, $columns), array_flip(BackupTables::HIDDEN));

        foreach ($values as $column => $value) {
            if ($value !== null && in_array($columns[$column]['type_name'], ['bool', 'boolean', 'tinyint'], true)) {
                $values[$column] = (bool) $value;
            }
        }

        return $values;
    }

    /**
     * Postgres doesn't notice ids written by hand, so move its counter past
     * them (never back), or the next new record would clash.
     */
    private function moveIdCounter(string $table): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::select("
            SELECT setval(counter.name::regclass, latest.id)
            FROM (SELECT pg_get_serial_sequence('{$table}', 'id') AS name) counter,
                 (SELECT MAX(id) AS id FROM {$table}) latest
            WHERE latest.id > COALESCE(pg_sequence_last_value(counter.name::regclass), 0)
        ");
    }

    /**
     * An entry that stayed in the app but got a deleted payment back has to
     * count it again. Restored entries already come with the right totals.
     *
     * @param  array<int, array<string, mixed>>  $payments
     */
    private function retotalEntries(array $payments): void
    {
        Entry::query()
            ->whereKey(array_values(array_unique(array_column($payments, 'entry_id'))))
            ->withSum('payments', 'amount')
            ->get()
            ->filter(fn (Entry $entry): bool => Money::toPaise($entry->amount_received) !== Money::toPaise($entry->payments_sum_amount))
            ->each(fn (Entry $entry) => $entry->recalculate()->saveQuietly());
    }

    /**
     * Put back documents that customers refer to but are no longer on the disk.
     */
    private function restoreFiles(BackupReader $backup): int
    {
        $disk = Storage::disk(BackupWriter::DISK);

        return collect(BackupWriter::proofFiles())
            ->reject(fn (string $file): bool => $disk->exists($file))
            ->filter(fn (string $file): bool => ($contents = $backup->file($file)) !== null && $disk->put($file, $contents, 'private'))
            ->count();
    }
}
