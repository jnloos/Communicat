<?php

namespace App\Services\Study\Studies;

/**
 * Thesis study, see docs/study.md.
 *
 * The registered studies, config('study.studies'), resolved through the container.
 */
final class Studies
{
    /** @return list<Study> */
    public static function all(): array
    {
        return array_map(fn (string $class) => app($class), config('study.studies'));
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(fn (Study $study) => $study->name(), self::all());
    }

    public static function find(string $name): ?Study
    {
        foreach (self::all() as $study) {
            if ($study->name() === $name) {
                return $study;
            }
        }

        return null;
    }
}
