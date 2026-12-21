<?php

namespace App\Discussion;

use RuntimeException;

/**
 * The response names another model than requested, so the run ends instead of mixing models. A
 * date suffix is not drift (ModelIdentity).
 */
final class ModelDrifted extends RuntimeException implements AbortsRun
{
    public function __construct(
        public readonly string $requested,
        public readonly string $served,
    ) {
        parent::__construct("Asked for model [{$requested}], but [{$served}] answered.");
    }
}
