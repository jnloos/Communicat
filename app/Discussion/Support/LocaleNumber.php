<?php

namespace App\Discussion\Support;

/**
 * Numbers in the app locale's format. Every statistic goes through here, so the views agree.
 * Plain number_format, so no server needs ext-intl.
 */
final class LocaleNumber
{
    /** Decimal and thousands separator per language; anything else reads as English. */
    private const SEPARATORS = [
        'de' => [',', '.'],
        'en' => ['.', ','],
    ];

    public static function decimal(float|int $value, int $places): string
    {
        [$decimal, $thousands] = self::SEPARATORS[self::language()] ?? self::SEPARATORS['en'];

        return number_format($value, $places, $decimal, $thousands);
    }

    /** A share from 0..1 as a percentage with a space before the sign. */
    public static function percent(float $fraction, int $places = 1): string
    {
        return self::decimal($fraction * 100, $places).' %';
    }

    private static function language(): string
    {
        return strtolower(explode('_', str_replace('-', '_', app()->getLocale()))[0]);
    }
}
