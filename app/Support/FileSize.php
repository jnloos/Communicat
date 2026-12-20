<?php

namespace App\Support;

use App\Discussion\Support\LocaleNumber;

/** Byte counts for people ("3.0 MB" in English, "3,0 MB" in German): the one formatter of the backups page and the study. */
final class FileSize
{
    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), 4) : 0;

        return $i === 0 ? "{$bytes} B" : LocaleNumber::decimal($bytes / 1024 ** $i, 1).' '.$units[$i];
    }
}
