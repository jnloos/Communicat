<?php

namespace App\Services\Study\Studies;

use Livewire\Component;

/**
 * A study is a strategy for planning its runs and choosing its dashboard; everything downstream sees only Runs and
 * Personas. Registered in config('study.studies').
 */
interface Study
{
    /** The `study` tag of its runs and personas, and the name study:plan takes. */
    public function name(): string;

    /**
     * What the export ships under study/<name>/, so the archive explains its own design.
     *
     * @return array<string, string> path in the folder => file content
     */
    public function exportFiles(): array;

    /**
     * Batch labels in plan order; each is also the batch tag value of its runs. Only append: planned labels never
     * change.
     *
     * @return list<string>
     */
    public function batches(): array;

    /**
     * The runs of one batch. Keys, tags of the design and titles are the same on every call; whom a run seats may be
     * drawn anew, so only PlanWriter's stored cast counts.
     *
     * @return list<Run>
     *
     * @throws \InvalidArgumentException when $batch is not one of batches()
     */
    public function plan(string $batch): array;

    /**
     * The Livewire component class /study renders for this study (a subclass of StandardDashboard, or
     * StandardDashboard itself). It is mounted with `study` = name().
     *
     * @return class-string<Component>
     */
    public function dashboard(): string;
}
