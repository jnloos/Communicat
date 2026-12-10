<?php

namespace Tests\Feature\Study\Progress;

use App\Services\Study\Progress\HostSize;
use Tests\TestCase;

class HostSizeTest extends TestCase
{
    public function test_the_free_disk_space_is_a_positive_number_of_bytes(): void
    {
        $free = (new HostSize)->freeBytes();

        $this->assertIsInt($free);
        $this->assertGreaterThan(0, $free);
    }

    public function test_sizes_read_in_the_largest_fitting_unit(): void
    {
        $this->assertSame('512 B', HostSize::human(512));
        $this->assertSame('3.0 MB', HostSize::human(3 * 1024 * 1024));
        $this->assertSame('1.5 GB', HostSize::human((int) (1.5 * 1024 ** 3)));
    }
}
