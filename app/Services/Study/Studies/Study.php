<?php

namespace App\Services\Study\Studies;

use App\Services\Study\Planning\RunPlan;

/**
 * Thesis study, see docs/study.md.
 *
 * One study the module can plan and run, registered in config('study.studies') (Studies).
 * A study decides on its own where its data lives and how it plans; everything after
 * the plan (writer, queue, feed, dashboard, export) only sees the RunPlans it returns.
 */
interface Study
{
    /** The `study` tag of its runs and personas, and the name study:plan takes. */
    public function name(): string;

    public function scenarioCount(): int;

    /**
     * The runs of scenarios $from to $to (1-based). A pure function: the same study always
     * gives the same runs, so study:replace can recompute a run at any time.
     *
     * @return list<RunPlan>
     */
    public function plan(int $from, int $to): array;

    /** @return array<string, array{self: string, roster: string}> attribute name => prompt templates, in prompt order */
    public function attributes(): array;

    /**
     * The first-name pools, for the preview's table of how evenly each pool is used.
     *
     * @return array<string, list<string>> pool label => first-name ids
     */
    public function namePools(): array;

    /**
     * What the export ships under study/<name>/, so the archive explains its own design.
     *
     * @return array<string, string> path in the folder => file content
     */
    public function exportFiles(): array;
}
