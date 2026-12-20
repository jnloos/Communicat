<?php

namespace App\Http\Controllers;

use App\Services\Backup\DatabaseBackup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** One backup file as a download. The route guards admins; find() lets only real backup names through. */
class BackupDownloadController extends Controller
{
    public function __invoke(string $file): BinaryFileResponse
    {
        $path = DatabaseBackup::find($file);
        abort_unless($path, 404);

        return response()->download($path);
    }
}
