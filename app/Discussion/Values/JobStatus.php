<?php

namespace App\Discussion\Values;

/**
 * Turn state, stored in job_logs.status. A turn is spoken when words IS NOT NULL, never by
 * Success; Interrupted is infrastructure and stays out of the failure rate.
 */
enum JobStatus: string
{
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
    case Interrupted = 'interrupted';
}
