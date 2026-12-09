<?php

namespace App\Services\Study\Planning;

use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * The one entry for study:plan and the planning page, so both check, preview
 * and write a wave the same way: prepare() → preview() → record() → apply().
 */
final class WavePlanning
{
    public function __construct(
        private readonly WaveRules $rules,
        private readonly WaveWriter $writer,
        private readonly PlanPreview $preview,
    ) {}

    public function prepare(string $json, int $number, int $from, int $to): PreparedWave
    {

        try {
            $manifest = Manifest::fromJson($json);
        } catch (InvalidManifest $exception) {
            return new PreparedWave(null, $number, $from, $to, [], $exception->problems);
        }

        $check = $this->rules->check($manifest, $number, $from, $to);
        $problems = [...$check['hard'], ...$check['overridable']];
        $plans = WaveRules::rangeFits($manifest, $from, $to) ? (new Planner)->plan($manifest, $from, $to) : [];

        if ($plans !== []) {
            $problems = [...$problems, ...$this->writer->problems($manifest, $plans)];
        }

        return new PreparedWave($manifest, $number, $from, $to, $plans, $problems, $check['overridable']);
    }

    /** @return array<string, mixed> see PlanPreview::of() */
    public function preview(PreparedWave $wave, User $owner, bool $withPrompts = true): array
    {
        return $this->preview->of($wave, $owner, $withPrompts);
    }

    /**
     * The wave's row: created, or the existing one when an interrupted apply
     * continues (WaveRules let it through only with the same file and range, and only for its own user).
     *
     * @param  string|null  $overrideReason  set (study:plan --force, the page's override) to waive the overridable
     *                                       WaveRules problems; a blank reason is refused, a hard problem never waived
     *
     * @throws WaveRefused
     */
    public function record(PreparedWave $wave, User $owner, ?string $overrideReason = null): StudyWave
    {
        $overrideReason = $overrideReason === null ? null : trim($overrideReason);

        if ($overrideReason === '') {
            throw new WaveRefused(['An override needs a reason.']);
        }

        $overridden = null;
        if (! $wave->isAcceptable()) {
            if ($overrideReason === null || ! $wave->canOverride()) {
                throw new WaveRefused($wave->problems);
            }
            $overridden = $wave->overridable;
        }

        $existing = StudyWave::where('study', $wave->manifest->study())->where('number', $wave->number)->first();

        if ($existing === null) {
            $row = StudyWave::record($wave->manifest, $wave->number, $wave->from, $wave->to, $owner->id, $overridden === null ? null : $overrideReason, $overridden);

            if ($overridden !== null) {
                StudyEvent::create([
                    'kind' => 'wave_forced',
                    'level' => 'warn',
                    'message' => "Wave {$row->number} of study {$row->study} planned over overridden wave rules: ".implode(' ', $overridden)." Reason: {$overrideReason}",
                ]);
            }

            return $row;
        }

        // The runs belong to the user the wave was planned for; resuming as another would silently ignore the request.
        if ($existing->user_id !== $owner->id) {
            throw new WaveRefused(["Wave {$existing->number} belongs to user {$existing->user_id}; resume it with that user, not {$owner->id}."]);
        }

        return $existing;
    }

    /**
     * Writes every run of the wave; applied_at only once all exist.
     *
     * @param  (callable(int $scenario): void)|null  $progress
     *
     * @throws WaveRefused
     */
    public function apply(StudyWave $wave, ?callable $progress = null): void
    {
        $owner = $wave->user ?? throw new RuntimeException("Wave {$wave->id} has no owner any more; plan it again as an admin.");

        $this->writer->write($wave, $owner, $progress);

        if (! $wave->isApplied()) {
            $wave->update(['applied_at' => now()]);
        }
    }
}
