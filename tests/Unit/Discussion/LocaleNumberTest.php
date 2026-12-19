<?php

namespace Tests\Unit\Discussion;

use App\Discussion\Support\LocaleNumber;
use Tests\TestCase;

class LocaleNumberTest extends TestCase
{
    public function test_the_format_follows_the_app_locale(): void
    {
        app()->setLocale('en');
        $this->assertSame('75.0 %', LocaleNumber::percent(0.75));
        $this->assertSame('1,234.5', LocaleNumber::decimal(1234.5, 1));
        $this->assertSame('0.25', LocaleNumber::decimal(0.25, 2));

        app()->setLocale('de');
        $this->assertSame('75,0 %', LocaleNumber::percent(0.75));
        $this->assertSame('0,25', LocaleNumber::decimal(0.25, 2));
    }
}
