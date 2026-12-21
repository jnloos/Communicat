<?php

namespace App\Discussion\Support;

use Illuminate\Support\Number;

/** Numbers in the app locale's format. Every statistic goes through here, so the views agree. */
final class LocaleNumber
{
    public static function decimal(float|int $value, int $places): string
    {
        return (string) Number::format($value, precision: $places, locale: app()->getLocale());
    }

    /** A share from 0..1 as a percentage with a space before the sign. */
    public static function percent(float $fraction, int $places = 1): string
    {
        return self::decimal($fraction * 100, $places).' %';
    }
}
