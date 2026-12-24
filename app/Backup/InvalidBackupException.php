<?php

namespace App\Backup;

use RuntimeException;

/**
 * The chosen file can't be restored. The message is shown to the user.
 */
final class InvalidBackupException extends RuntimeException
{
    public static function notABackup(): self
    {
        return new self(__('This is not a Bill Desk backup file.'));
    }

    public static function damaged(): self
    {
        return new self(__('This backup file is damaged or incomplete.'));
    }

    public static function tooNew(): self
    {
        return new self(__('This backup was made by a newer version of the app.'));
    }
}
