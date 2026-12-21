<?php

namespace App\Services\Tags;

/**
 * Matches tag names ignoring case and surrounding space. Statistics templates, import and study export all use it, so
 * they resolve names alike.
 */
final class TagNames
{
    public static function same(string $a, string $b): bool
    {
        return self::normal($a) === self::normal($b);
    }

    /** The form two names are compared in. */
    public static function normal(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
