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
}
