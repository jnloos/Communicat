<?php

namespace App\Discussion;

use Throwable;

/**
 * An error no later turn can get past, such as a missing key or a rejected request. TurnRunner
 * logs the turn, then rethrows so the run stops.
 */
interface AbortsRun extends Throwable {}
