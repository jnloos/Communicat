<?php

namespace App\Services\Study\Progress;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * What the study's host has left: free space of the storage disk and the size of the database.
 * Operations only, like StudyProgress.
 */
class HostSize
{
    /** The least free space of the storage disk and the backup folder's disk (they may be different mounts). */
    public function freeBytes(): ?int
    {
        $free = array_filter(
            array_map(fn (string $dir) => is_dir($dir) ? @disk_free_space($dir) : false, [storage_path(), (string) config('study.backup.path')]),
            fn (float|false $bytes) => $bytes !== false,
        );

        return $free === [] ? null : (int) min($free);
    }

    /** sqlite: the file; mysql/mariadb: data plus indexes of the current schema; else, or in memory: null. */
    public function dbBytes(?Connection $connection = null): ?int
    {
        $connection ??= DB::connection();

        return match ($connection->getDriverName()) {
            'sqlite' => is_file($file = $connection->getDatabaseName()) ? filesize($file) : null,
            'mysql', 'mariadb' => $this->mysqlBytes($connection),
            default => null,
        };
    }

    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), 4) : 0;

        return $i === 0 ? "{$bytes} B" : number_format($bytes / 1024 ** $i, 1, '.', '').' '.$units[$i];
    }

    private function mysqlBytes(Connection $connection): ?int
    {
        $bytes = $connection->selectOne(
            'select sum(data_length + index_length) as bytes from information_schema.tables where table_schema = ?',
            [$connection->getDatabaseName()],
        )?->bytes;

        return $bytes === null ? null : (int) $bytes;
    }
}
