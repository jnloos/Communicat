<?php

namespace App\Services\StudyExport;

use RuntimeException;
use ZipArchive;

/**
 * The ZIP the study export ships: CSV files plus README.txt.
 *
 * The files are meant for R or Python, not for a spreadsheet. Text cells
 * (titles, reasoning, errors) are written verbatim: no Excel formula escaping,
 * because a prefixed quote would alter the data the analysis reads. README.txt
 * in the archive says so to whoever opens it.
 */
final class StudyArchive
{
    /** Shipped as README.txt, so whoever opens the ZIP reads how before a spreadsheet mangles a cell. */
    private const README = <<<'TXT'
        Communicat study export

        runs.csv          one row per run
        participants.csv  one row per agent of a run, joined to runs by run_uuid
        turns.csv         one row per turn, joined by run_uuid and expert_uuid
        study/<name>/     the design the runs were planned from: study.json (seed,
                          model, pipelines, name blocks, attribute templates),
                          names.json (name pools) and scenarios/sNN.json (topic,
                          titles and descriptions of each scenario); one folder
                          per study whose runs are in the export

        runs.csv, title is the run's readable title and description the discussion
        topic every prompt of the run carried.

        The texts of the discussions: turns.csv, message is what the speaker said in
        that turn (empty when nobody spoke); with turn_index it rebuilds the chat.
        participants.csv, persona_description is the description text the agent's
        persona read.

        participants.csv has one column per persona tag category and one per persona
        attribute (its value for that agent, empty when it has none; the name gets
        the prefix "attribute " when it matches another column). runs.csv has
        attribute_visibility: one cell like "Role=all; gender=own", per attribute
        none, own or all, what the run's prompts revealed of it (the setting frozen
        when the run started; empty when no attribute is defined).
        turns_interrupted counts turns lost to an infrastructure error (connection,
        overload, timeout); they are no failure of the model and are not in
        turns_failed_without_speaking. code_commit is the commit the run started on
        (empty for runs started before 15.11.2026 or without git).

        participants.csv, expert_token: the prompts name an agent by its seat ("S2"),
        which is unique only within its run; expert_uuid identifies the persona
        across runs. selection_json in turns.csv names agents by that seat token:
        join it to expert_token within the run. Its "tokens" and "order" map to
        internal ids that the archive does not carry. The tag column "description"
        is the letter (A, B, C) of the scenario description the persona read, so
        seat and text can be separated.

        turns.csv, selector columns: fallback is 1 when the selector could not read
        its decision and drew the speaker instead (Orchestrator and the judges: the
        pick; Score: any agent's bid), empty for round robin. selection_json is the
        whole decision: every agent's bid (Score, "bids"; an unreadable bid is
        stored as 1 and listed in "fallbacks"), the judge's pick ("token", or the
        blind judge's "label") and tie_broken. A turn was spoken when words is set.

        Read the files with R (readr::read_csv) or Python (pandas.read_csv): UTF-8,
        comma separated, quoted where needed. An empty cell means "not recorded",
        never 0.

        Spreadsheets: do not open the files with a double click. Excel reads a cell
        that starts with =, +, - or @ (some model reasoning does) as a formula and
        shows #NAME? or a wrong value. Import them instead (Data > From Text/CSV)
        and set the text columns to type Text.
        TXT;

    /**
     * @param  array<string, array{list<string>, iterable<array<string, scalar|null>>}>  $tables  file name => [columns, rows]
     * @param  array<string, string>  $files  name in the archive => content, stored as it is
     */
    public function write(string $path, array $tables, array $files = []): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not open {$path} for writing.");
        }

        // Each table goes to a file of its own first: ZipArchive reads the files only at close(), and a string would hold the whole table in memory.
        $temporary = [];

        try {
            foreach ($tables as $name => [$columns, $rows]) {
                $temporary[] = $file = $this->csv($columns, $rows);
                $zip->addFile($file, $name);
            }

            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }

            $zip->addFromString('README.txt', self::README."\n");

            if (! $zip->close()) {
                throw new RuntimeException("Could not finish the archive {$path}.");
            }
        } finally {
            array_map(fn (string $file) => @unlink($file), $temporary);
        }
    }

    /**
     * NULL becomes an empty cell, never 0; a float is rounded to six places.
     *
     * @param  list<string>  $columns
     * @param  iterable<array<string, scalar|null>>  $rows
     * @return string the path of the written CSV file
     */
    private function csv(array $columns, iterable $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'study-export') ?: throw new RuntimeException('Could not create a temporary file for the export.');
        $handle = fopen($file, 'w');

        fputcsv($handle, $columns, escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, array_map(function (string $column) use ($row) {
                $value = $row[$column] ?? null;

                return $value === null ? '' : (is_float($value) ? round($value, 6) : $value);
            }, $columns), escape: '');
        }

        fclose($handle);

        return $file;
    }
}
