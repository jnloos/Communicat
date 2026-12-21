<?php

namespace App\Discussion\Logging;

use App\Discussion\Agents\StudyAgent;
use App\Discussion\ModelDrifted;
use App\Discussion\Support\ModelIdentity;
use Laravel\Ai\Events\StepCompleted;

/**
 * Throws ModelDrifted when a gateway answers with another model; providers that only echo the
 * request are skipped. Registered after RecordPromptLog, so the call is logged first.
 */
class GuardAgainstModelDrift
{
    public function handle(StepCompleted $event): void
    {
        $agent = $event->agent;

        if (! $agent instanceof StudyAgent || ! $agent->model->reportsServedModel()) {
            return;
        }

        $served = (string) $event->response->meta->model;

        if (ModelIdentity::matches($agent->model->model, $served)) {
            return;
        }

        throw new ModelDrifted($agent->model->model, $served);
    }
}
