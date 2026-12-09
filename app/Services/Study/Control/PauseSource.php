<?php

namespace App\Services\Study\Control;

/** Who paused the study: a person (study:pause, later the dashboard) the circuit breaker or the integrity check (study:verify). */
enum PauseSource: string
{
    case Manual = 'manual';
    case Breaker = 'breaker';
    case Integrity = 'integrity';
}
