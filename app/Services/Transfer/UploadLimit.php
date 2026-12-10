<?php

namespace App\Services\Transfer;

use Illuminate\Http\UploadedFile;

/** The largest bundle the page can really accept: our cap, or less if PHP's own upload limits are lower. */
final class UploadLimit
{
    /** Mirrors Livewire's default rule for temporary uploads (max:12288); above it Livewire refuses first. */
    public const CAP_KB = 12288;

    /**
     * Symfony reads upload_max_filesize and post_max_size. Unlimited (0) on both leaves the cap.
     * shortcut: a -1 on one of them also leaves the cap, even if the other one is lower; upgrade if a server sets -1.
     */
    public static function kilobytes(): int
    {
        $bytes = UploadedFile::getMaxFilesize();

        return $bytes > 0 ? min(self::CAP_KB, max(1, intdiv((int) $bytes, 1024))) : self::CAP_KB;
    }

    public static function megabytes(): int
    {
        return max(1, intdiv(self::kilobytes(), 1024));
    }
}
