<?php

namespace Tests\Unit;

use App\Support\FileSize;
use Tests\TestCase;

class FileSizeTest extends TestCase
{
    public function test_sizes_read_in_the_largest_fitting_unit(): void
    {
        $this->assertSame('0 B', FileSize::human(0));
        $this->assertSame('512 B', FileSize::human(512));
        $this->assertSame('3.0 MB', FileSize::human(3 * 1024 * 1024));
        $this->assertSame('1.5 GB', FileSize::human((int) (1.5 * 1024 ** 3)));
    }

    public function test_the_decimal_separator_follows_the_app_locale(): void
    {
        app()->setLocale('de');

        $this->assertSame('1,5 GB', FileSize::human((int) (1.5 * 1024 ** 3)));
    }
}
