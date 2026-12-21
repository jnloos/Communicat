<?php

namespace App\Services\Study\Control;

use RuntimeException;

/**
 * A refused control action and its reason. The message is the console text; reason and params let the dashboard
 * translate it (`study.control.refused.{reason}`).
 */
final class ControlRefused extends RuntimeException
{
    /** @param  array<string, scalar>  $params */
    public function __construct(string $message, public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
