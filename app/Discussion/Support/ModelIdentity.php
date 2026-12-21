<?php

namespace App\Discussion\Support;

/**
 * Whether the served model is the requested one, ignoring a provider prefix and a date suffix.
 * Stricter than starts-with, so gpt-5-mini never passes for gpt-5.
 */
final class ModelIdentity
{
    /** -2025-08-07, -20250807 or -0613. */
    private const SNAPSHOT_SUFFIX = '/^-(\d{4}-\d{2}-\d{2}|\d{8}|\d{4})$/';

    /** An answer that names no model is "not reported", which is no drift. */
    public static function matches(string $requested, string $served): bool
    {
        $served = trim($served);

        if ($served === '') {
            return true;
        }

        $asked = self::baseName($requested);
        $answered = self::baseName($served);

        return $answered === $asked
            || (str_starts_with($answered, $asked) && preg_match(self::SNAPSHOT_SUFFIX, substr($answered, strlen($asked))) === 1);
    }

    private static function baseName(string $id): string
    {
        $id = trim($id);
        $slash = strrpos($id, '/');

        return strtolower($slash === false ? $id : substr($id, $slash + 1));
    }
}
