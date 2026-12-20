<?php

namespace App\Services\Study\Studies;

use Livewire\Component;

/**
 * Thesis study, see docs/study.md.
 *
 * A study is a strategy: it says how its runs are planned and how its dashboard looks. Everything after the plan
 * (writer, queue, feed, verify, export, dashboard shell) only sees Runs and Personas. Registered in
 * config('study.studies') (Studies).
 */
interface Study
{
    /** The `study` tag of its runs and personas, and the name study:plan takes. */
    public function name(): string;

    /** @return array<string, array{self: string, roster: string}> attribute name => prompt templates, in prompt order */
    public function attributes(): array;

    /**
     * What the export ships under study/<name>/, so the archive explains its own design.
     *
     * @return array<string, string> path in the folder => file content
     */
    public function exportFiles(): array;

    /**
     * The portions the study is planned, queued, verified and replaced in, in order. A label is also the value of
     * the batch tag (category config('study.tags.batch')) on every run of the batch. Only append: labels of
     * planned batches never change.
     *
     * @return list<string>
     */
    public function batches(): array;

    /**
     * The runs of one batch. A pure function: the same study always gives the same runs, so study:replace can
     * recompute a run at any time. Every Run::batch() equals $batch.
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
