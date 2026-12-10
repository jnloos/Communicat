<?php

namespace Tests\Feature\Study\Planning;

use App\Models\StudyWave;
use App\Services\Study\Planning\Manifest;
use App\Services\Study\Planning\WaveRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WaveRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_range_must_lie_inside_the_file(): void
    {
        $this->assertSame([], $this->problems($this->manifest(), 1, 1, 3));
        $this->assertStringContainsString('scenarios 1 to 6', implode("\n", $this->problems($this->manifest(), 1, 1, 7)));
        $this->assertStringContainsString('scenarios 1 to 6', implode("\n", $this->problems($this->manifest(), 1, 3, 2)));
        $this->assertNotSame([], $this->problems($this->manifest(), 0, 1, 3));
    }

    public function test_a_later_wave_may_change_the_core_and_leave_gaps(): void
    {
        $this->record($this->manifest(), 1, 1, 3);
        $core = $this->manifest(fn (array $m) => ['turn_budget' => 40] + $m);

        $this->assertSame([], $this->problems($core, 2, 4, 6));
        $this->assertSame([], $this->problems($core, 3, 2, 6));
    }

    public function test_the_same_wave_again_is_accepted_only_with_the_same_file_and_range(): void
    {
        $manifest = $this->manifest();
        $this->record($manifest, 1, 1, 3);

        $this->assertSame([], $this->problems($manifest, 1, 1, 3));
        $this->assertStringContainsString('different range', implode("\n", $this->problems($manifest, 1, 1, 2)));

        $changed = $this->manifest(function (array $m) {
            $m['scenarios'][5]['topic'] = 'Something else?';

            return $m;
        });
        $this->assertStringContainsString('different manifest', implode("\n", $this->problems($changed, 1, 1, 3)));
    }

    public function test_waves_of_another_study_do_not_count(): void
    {
        $this->record($this->manifest(), 1, 1, 2)->update(['study' => 'other']);

        $this->assertSame([], $this->problems($this->manifest(), 1, 1, 3));
    }

    private function problems(Manifest $manifest, int $number, int $from, int $to): array
    {
        return (new WaveRules)->check($manifest, $number, $from, $to);
    }

    private function manifest(?callable $change = null): Manifest
    {
        $data = json_decode(ManifestTest::fixture('probe-manifest.json'), true);

        return Manifest::fromJson(json_encode($change ? $change($data) : $data));
    }

    private function record(Manifest $manifest, int $number, int $from, int $to): StudyWave
    {
        return StudyWave::record($manifest, $number, $from, $to, null);
    }
}
