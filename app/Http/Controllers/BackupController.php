<?php

namespace App\Http\Controllers;

use App\Backup\BackupWriter;
use App\Filament\Pages\BackupRestore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Downloads a full backup. A plain route rather than a Livewire action,
 * which would hold the whole file in memory.
 */
class BackupController extends Controller
{
    public function __invoke(BackupWriter $writer): BinaryFileResponse
    {
        abort_unless(BackupRestore::canAccess(), 403);

        $path = $writer->create();

        activity('backup')->causedBy(auth()->user())->event('backup')->log('Backup downloaded');

        $response = response()
            ->download($path, 'bill-desk-backup-'.now()->format('Y-m-d-His').'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();

        // File downloads are marked public by default; no proxy may keep a copy of this one.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
