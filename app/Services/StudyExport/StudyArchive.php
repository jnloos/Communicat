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

        run_title repeats the run's readable title from runs.csv in the other two
        files; join by run_uuid, the title is for reading only.

        The texts of the discussions: turns.csv, message is what the speaker said in
        that turn (empty when nobody spoke) and thought is the speaker's private
        thought of that turn (empty when none was recorded). participants.csv,
        persona_description is the description text the agent's persona read.

        participants.csv has one column per persona tag category and one per persona
        attribute (its value for that agent, empty when it has none; the name gets
        the prefix "attribute " when it matches another column). runs.csv has
        attribute_visibility: one cell like "Role=all; gender=own", per attribute
        none, own or all, what the run's prompts revealed of it (the setting frozen
        when the run started; empty when no attribute is defined).
        turns_interrupted counts turns lost to an infrastructure error (connection,
        overload, timeout); they are no failure of the model and are not in
        turns_failed_without_speaking. code_commit and code_dirty are the commit
        the run started on and whether the checkout had local changes (empty for
        runs started before 15.11.2026 or without git).

        participants.csv, expert_id and expert_token: the prompts name an agent by
        its seat ("S2"), which is unique only within its run; expert_id (this
        database) and expert_uuid identify the persona across runs. selection_json
        in turns.csv names agents by that seat token and carries "tokens" (token =>
        expert_id). Runs before 03.12.2026 named them as "E" plus expert_id and have
        no "tokens". The tag column "description" is the letter (A, B, C) of the
        scenario description the persona read, so seat and text can be separated.

        turns.csv, selector columns: fallback is 1 when the selector could not read
        its decision and drew the speaker instead (Orchestrator and the judges: the
        pick; Score: any agent's bid; the Jev selectors: the Jev request failed or
        its answer was unreadable; a Jev Score turn: any agent's Jev bid), empty for
        round robin. The Jev columns are filled only for the Jev pipelines and say
        two different things, so they are two columns. speaker_probability (0 to 1):
        the probability a Jev pick (Jev Orchestrator, Jev Quality, Jev Blind
        Quality) gave the agent who spoke; for the blind judge, the one it gave the
        speaker's letter. speaker_jev_score (1 to 5, unrounded): in Jev Score, the
        expected urgency level Jev gave the agent who spoke (speaker_bid holds the
        rounded bid the selector read). Both are empty when Jev gave nothing
        readable or was not asked (one candidate, or no draft handed in). A Jev run
        stops when Jev has not answered for several turns in a row (ai.jev.max_fallback_turns,
        every Jev request of each turn failed): the turn that stopped it is a row with
        spoken 0 and the draw it made, and nobody spoke in it.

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
     */
    public function write(string $path, array $tables): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not open {$path} for writing.");
        }

        // Each table goes to a file of its own first: ZipArchive reads the files only at close(), and a string would hold the whole table in memory.
        $files = [];

        try {
            foreach ($tables as $name => [$columns, $rows]) {
                $files[] = $file = $this->csv($columns, $rows);
                $zip->addFile($file, $name);
            }

            $zip->addFromString('README.txt', self::README."\n");

            if (! $zip->close()) {
                throw new RuntimeException("Could not finish the archive {$path}.");
            }
        } finally {
            array_map(fn (string $file) => @unlink($file), $files);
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
