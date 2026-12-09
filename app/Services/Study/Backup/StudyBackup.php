<?php

namespace App\Services\Study\Backup;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Hourly copy of the study database. VACUUM INTO is one consistent snapshot while the workers keep writing
 * (a plain file copy could catch a half-written page). Sqlite only: a MySQL dump is out of scope.
 */
class StudyBackup
{
    /** The tables the restore test counts; one that does not exist is skipped. */
    private const TABLES = ['projects', 'messages', 'job_logs'];

    public function __construct(private readonly BackupVerifier $verifier) {}

    /**
     * @return array{path: string, bytes: int, counts: array<string, int>}
     *
     * @throws BackupFailed the broken copy is deleted before this is thrown
     */
    public function run(): array
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            throw new BackupFailed("Only sqlite is supported, the default connection is {$connection->getDriverName()}.");
        }

        $dir = config('study.backup.path');
        $path = $dir.'/study-'.now()->format('Y-m-d-His').'.sqlite';

        // Before the try: its cleanup would delete the good copy a run in the same second made.
        if (file_exists($path)) {
            throw new BackupFailed("{$path} exists already (two backups in one second)");
        }

        try {
            is_dir($dir) || mkdir($dir, 0755, true) || throw new BackupFailed("cannot create {$dir}");

            // Read before the copy: a row written in between may only make the copy bigger.
            $before = [];
            foreach (self::TABLES as $table) {
                Schema::hasTable($table) && $before[$table] = DB::table($table)->count();
            }

            $connection->statement('VACUUM INTO '.$connection->getPdo()->quote($path));
            $counts = $this->verifier->verify($path, $before);
        } catch (Throwable $e) {
            @unlink($path);

            throw $e instanceof BackupFailed ? $e : new BackupFailed($e->getMessage(), 0, $e);
        }

        $this->rotate($dir);

        $result = ['path' => $path, 'bytes' => filesize($path), 'counts' => $counts];
        Cache::forever('study.backup.last', ['at' => now()->timestamp, 'path' => $path, 'bytes' => $result['bytes']]);

        return $result;
    }

    /** The timestamp in the name sorts like time; only our own files are ever deleted. */
    private function rotate(string $dir): void
    {
        $files = glob($dir.'/study-*.sqlite') ?: [];
        sort($files);

        // At least 1: keep=0 or an empty env value must not delete the copy just verified.
        foreach (array_slice($files, 0, max(0, count($files) - max(1, (int) config('study.backup.keep')))) as $old) {
            @unlink($old);
        }
    }
}
