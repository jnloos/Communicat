<?php

namespace App\Services\Study\Studies;

use App\Services\Study\Planning\TagSpec;

/**
 * Thesis study, see docs/study.md.
 *
 * One planned persona: name, description and attributes, plus the tags the analysis reads. Its uuid addresses its
 * content, so the same persona in several runs is one record as long as its content agrees.
 */
interface Persona
{
    public function uuid(): string;

    public function name(): string;

    public function description(): string;

    /** @return array<string, string> attribute name => value; the names are keys of attributeTemplates() */
    public function attributes(): array;

    /**
     * The definitions of its attributes, which study:plan creates (and checks against the database): attribute
     * name => prompt templates, in prompt order. Personas of one plan that share a name share its templates.
     *
     * @return array<string, array{self: string, roster: string}>
     */
    public function attributeTemplates(): array;

    /** @return array<string, string> tag key => value */
    public function tags(): array;

    /** @return array<string, TagSpec> persona tag key => category; the same keys as tags() */
    public function tagCategories(): array;
}
