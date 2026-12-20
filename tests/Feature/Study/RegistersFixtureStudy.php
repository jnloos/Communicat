<?php

namespace Tests\Feature\Study;

/** Makes a FixtureStudy the one registered study, where study:plan, study:replace and the dashboard find it by name. */
trait RegistersFixtureStudy
{
    protected function registerStudy(FixtureStudy $study): void
    {
        config(['study.studies' => [FixtureStudy::class]]);
        $this->app->instance(FixtureStudy::class, $study);
    }
}
