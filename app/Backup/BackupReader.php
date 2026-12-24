<?php

namespace App\Backup;

use ZipArchive;

/**
 * Opens a file made by BackupWriter and refuses anything else.
 */
final class BackupReader
{
    /** Largest file that can be uploaded for a restore. Keep docker/php.ini in step. */
    public const MAX_KILOBYTES = 100 * 1024;

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function __construct(
        private readonly ZipArchive $zip,
        private readonly array $manifest,
    ) {}

    public static function open(string $path): self
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw InvalidBackupException::notABackup();
        }

        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);

        if (! is_array($manifest)
            || ($manifest['app'] ?? null) !== BackupWriter::APP
            || ! is_int($manifest['format'] ?? null)
            || ! is_array($manifest['tables'] ?? null)) {
            throw InvalidBackupException::notABackup();
        }

        if ($manifest['format'] > BackupWriter::FORMAT) {
            throw InvalidBackupException::tooNew();
        }

        return new self($zip, $manifest);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $table): array
    {
        // Made before this table existed.
        if (! array_key_exists($table, $this->manifest['tables'])) {
            return [];
        }

        $rows = json_decode((string) $this->zip->getFromName("data/{$table}.json"), true);

        if (! is_array($rows)
            || count($rows) !== $this->manifest['tables'][$table]
            || ! collect($rows)->every(fn (mixed $row): bool => is_array($row) && is_int($row['id'] ?? null))) {
            throw InvalidBackupException::damaged();
        }

        return $rows;
    }

    public function file(string $path): ?string
    {
        $contents = $this->zip->getFromName("files/{$path}");

        return $contents === false ? null : $contents;
    }
}
