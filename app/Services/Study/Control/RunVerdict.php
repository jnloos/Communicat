<?php

namespace App\Services\Study\Control;

/** What a run's failure streak calls for: carry on, wait park_seconds, or give the run up. */
enum RunVerdict
{
    case Continue;
    case Park;
    case GiveUp;
}
