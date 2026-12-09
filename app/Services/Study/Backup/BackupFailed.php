<?php

namespace App\Services\Study\Backup;

use RuntimeException;

/** A backup that cannot be trusted: the reason goes into the alert. */
final class BackupFailed extends RuntimeException {}
