<?php

namespace App\Services\Study\Studies;

use App\Services\Study\Planning\TagSpec;

/**
 * Thesis study, see docs/study.md.
 *
 * One planned run: which project to open, with whom on which seat. Its uuid derives from the key (uuid5), so the
 * project is found again without a table of its own.
 */
interface Run
{
    /** Unique per study and attempt; a replacement appends `:aN`. */
    public function key(): string;

    /** The project uuid. */
    public function uuid(): string;

    /** One of Study::batches(). */
    public function batch(): string;

    /** Runs of one batch that share a unit are written in one transaction (main: the name block `B07`). */
    public function unit(): string;

    /** The sidebar group of the owner the run is filed in (main: "{cell} ({study})"). */
    public function group(): string;

    public function title(): string;

    /** @return array<string, mixed> OpenProject's project columns; contains 'pipeline' (string) */
    public function projectAttributes(): array;

    /** @return array<string, string> tag key => value, in the order tagCategories() lists the keys */
    public function tags(): array;

    /** @return array<string, TagSpec> tag key => category; the same keys as tags() */
    public function tagCategories(): array;

    /** @return list<Persona> in seat order, as OpenProject seats them */
    public function seating(): array;

    /** The same run again under the key `...:aN`: everything identical, only the key and so the uuid differ. N >= 1; 1 is the planned run. */
    public function withAttempt(int $attempt): static;

    /** @return array<string, mixed> a stable serialization (golden comparison, debugging) */
    public function toArray(): array;
}
