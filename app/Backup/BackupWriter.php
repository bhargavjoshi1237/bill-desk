<?php

namespace App\Backup;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Writes the whole app into one .zip that BackupRestorer can read back:
 *
 *   manifest.json        what the file is and how many records it holds
 *   data/<table>.json    every row of each table in BackupTables
 *   files/id-proofs/...  uploaded customer documents
 */
final class BackupWriter
{
    public const APP = 'bill-desk';

    /** Raise this when older versions of the app could no longer read the file. */
    public const FORMAT = 1;

    /** Where customer documents are uploaded (see CustomerForm). */
    public const DISK = 'local';

    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @return string Path of a temporary file. The caller deletes it.
     */
    public function create(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bill-desk-backup-');
        $zip = new ZipArchive;

        if ($path === false || $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the backup file.');
        }

        $counts = array_fill_keys(BackupTables::names(), 0);

        // Children first, so a record added meanwhile is never saved without its parent.
        foreach (array_reverse(BackupTables::names()) as $table) {
            $rows = DB::table($table)->orderBy('id')->get()
                ->map(fn (object $row): array => Arr::except((array) $row, BackupTables::HIDDEN))
                ->all();

            $counts[$table] = count($rows);
            $zip->addFromString("data/{$table}.json", json_encode($rows, self::JSON));
        }

        $disk = Storage::disk(self::DISK);
        [$files, $missing] = collect(self::proofFiles())->partition(fn (string $file): bool => $disk->exists($file));
        $files->each(fn (string $file) => $zip->addFile($disk->path($file), "files/{$file}"));

        $zip->addFromString('manifest.json', json_encode([
            'app' => self::APP,
            'format' => self::FORMAT,
            'created_at' => now()->toIso8601String(),
            'tables' => $counts,
            'files' => $files->count(),
            'missing_files' => $missing->values()->all(),
        ], self::JSON | JSON_PRETTY_PRINT));

        if (! $zip->close()) {
            throw new RuntimeException('Could not write the backup file.');
        }

        return $path;
    }

    /**
     * Documents the customers in the app refer to, whether or not they are
     * still on the disk.
     *
     * @return array<string>
     */
    public static function proofFiles(): array
    {
        return DB::table('customers')->whereNotNull('id_proof_files')->pluck('id_proof_files')
            ->flatMap(fn (string $files): array => array_values((array) json_decode($files, true)))
            ->filter(fn (mixed $file): bool => is_string($file) && str_starts_with($file, 'id-proofs/') && ! str_contains($file, '..'))
            ->unique()
            ->values()
            ->all();
    }
}
