<?php

namespace App\Services\Study\Control;

use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * A control action (start the feed, continue or replace a run) that must not run, and why. The
 * message is the console's English text; reason and params let the dashboard translate it
 * (lang `study.control.refused.{reason}`).
 */
final class ControlRefused extends RuntimeException
{
    /** @param  array<string, scalar>  $params */
    public function __construct(string $message, public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
