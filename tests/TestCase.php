<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml turns the study module on; the browser stays unlocked unless a test locks it.
        config(['study.lock_ui' => false]);
    }
}
