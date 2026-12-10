<?php

namespace App\Services\Study\Watch;

/** One message of the monitoring: what it is about (kind), how bad, and the text. */
final readonly class Alert
{
    public function __construct(
        public string $kind,
        public AlertLevel $level,
        public string $title,
        public string $body = '',
        /** The run it is about, so study_events can count give-ups per run. */
        public ?int $projectId = null,
    ) {}

    public function text(): string
    {
        return $this->body === '' ? $this->title : "{$this->title}\n{$this->body}";
    }

    public static function duration(int $minutes): string
    {
        return $minutes < 120 ? "{$minutes} min" : intdiv($minutes, 60).' h';
    }
}
