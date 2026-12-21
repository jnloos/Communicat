<?php

namespace App\Discussion;

use RuntimeException;

/**
 * A stage could not read a required field from a model answer. Transport and API errors come
 * from the SDK, unwrapped.
 */
class ParseFailure extends RuntimeException {}
