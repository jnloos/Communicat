<?php

namespace Tests\Unit\Transfer;

use App\Services\Transfer\UploadLimit;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

class UploadLimitTest extends TestCase
{
    public function test_the_limit_never_exceeds_the_cap_or_the_php_limits(): void
    {
        $php = UploadedFile::getMaxFilesize();

        $this->assertLessThanOrEqual(UploadLimit::CAP_KB, UploadLimit::kilobytes());
        $this->assertGreaterThanOrEqual(1, UploadLimit::kilobytes());
        $this->assertGreaterThanOrEqual(1, UploadLimit::megabytes());

        if ($php > 0) {
            $this->assertLessThanOrEqual(max(1, intdiv((int) $php, 1024)), UploadLimit::kilobytes());
        }
    }
}
