<?php

namespace App\Services\Study\Studies;

/**
 * Thesis study, see docs/study.md.
 *
 * Optional for a Study: what it adds to the plan preview (study:plan --dry-run), its own numbers and which prompt to
 * show. Without it the preview shows no extra tables and the first run of each batch as the prompt sample.
 */
interface DescribesPlan
{
    /**
     * @param  list<Run>  $runs
     * @return array{tables: list<array{title: string, columns: list<string>, rows: list<list<int|float|string>>}>, notes: list<string>}
     */
    public function describe(array $runs): array;

    /**
     * The run whose real prompt the dry run shows, per batch.
     *
     * @param  list<Run>  $runs
     * @return array<string, array{0: Run, 1: string}> batch => [run, persona uuid]
     */
    public function promptSamples(array $runs): array;
}
