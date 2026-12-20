<?php

namespace App\Services\Backup;

use RuntimeException;

/** A backup that cannot be trusted: the reason goes into the Discord message and the log. */
final class BackupFailed extends RuntimeException {}
