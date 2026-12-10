<?php

namespace App\Services\Study\Progress;

/**
 * Thesis study, see docs/study.md.
 *
 * What the study's host has left: free space of the storage disk.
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

    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), 4) : 0;

        return $i === 0 ? "{$bytes} B" : number_format($bytes / 1024 ** $i, 1, '.', '').' '.$units[$i];
    }
}
