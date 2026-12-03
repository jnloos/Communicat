<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Planning\Manifest;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\RunPlan;
use Tests\TestCase;

/** A manifest with "seating": "block": the focus seat and the descriptions on the seats are drawn per scenario and block, apart from each other. */
class PlannerBlockSeatingTest extends TestCase
{
    private const SCENARIOS = 24;

    private Manifest $manifest;

    /** @var list<RunPlan> */
    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manifest = self::blockManifest();
        $this->plan = (new Planner)->plan($this->manifest, 1, self::SCENARIOS);
    }

    /** The probe manifest seated by block and reusing names, its six scenarios repeated up to 24. */
    public static function blockManifest(?int $masterSeed = null): Manifest
    {
        $data = json_decode(ManifestTest::fixture('probe-manifest.json'), true);
        $data['seating'] = 'block';
        $data['name_draw'] = 'reuse';
        $data['master_seed'] = $masterSeed ?? $data['master_seed'];
        // Each repeat gets texts of its own, as distinct scenarios have: a persona's uuid hangs on them.
        $data['scenarios'] = array_map(function (int $id) use ($data) {
            $scenario = $data['scenarios'][($id - 1) % count($data['scenarios'])];
            $scenario['descriptions'] = array_map(fn (string $text) => "{$text} (scenario {$id})", $scenario['descriptions']);

            return ['id' => $id] + $scenario;
        }, range(1, self::SCENARIOS));

        return Manifest::fromJson(json_encode($data));
    }

    public function test_the_focus_keeps_its_seat_over_all_status_cells_and_pipelines_of_a_block(): void
    {
        $seats = [];
        foreach ($this->plan as $run) {
            $seats["{$run->scenario}:{$run->block}"][] = $run->seatOf('focus');
        }

        $this->assertCount(self::SCENARIOS * 16, $seats);
        foreach ($seats as $block => $twelve) {
            $this->assertCount(4 * 3, $twelve);
            $this->assertCount(1, array_unique($twelve), $block);
        }
    }

    public function test_every_persona_reads_the_description_of_its_letter_and_duo1_sits_before_duo2(): void
    {
        foreach ($this->plan as $run) {
            $descriptions = $this->manifest->scenario($run->scenario)['descriptions'];

            foreach ($run->seating() as $persona) {
                $this->assertSame($descriptions[$persona->letter], $persona->description, $run->key);
                $this->assertSame($persona->letter, $persona->tags()['description'], $run->key);
            }
            $this->assertEqualsCanonicalizing(['A', 'B', 'C'], array_map(fn ($persona) => $persona->letter, $run->seating()), $run->key);
            $this->assertLessThan($run->seatOf('duo2'), $run->seatOf('duo1'), $run->key);
        }
    }

    public function test_the_letters_on_the_seats_hold_over_all_twelve_runs_of_a_block(): void
    {
        $letters = [];
        foreach ($this->plan as $run) {
            $letters["{$run->scenario}:{$run->block}"][] = implode('', array_map(fn ($persona) => $persona->letter, $run->seating()));
        }

        foreach ($letters as $block => $twelve) {
            $this->assertCount(4 * 3, $twelve);
            $this->assertCount(1, array_unique($twelve), $block);
        }
    }

    /** Loose bounds against a broken draw ("seat 1 always reads A", "the focus always reads A"), not a balance the planner promises. */
    public function test_each_seat_and_the_focus_read_every_letter_in_25_to_42_percent_of_the_blocks(): void
    {
        $bySeat = [];
        $byFocus = [];
        foreach ($this->plan as $run) {
            if ($run->pipeline !== $this->manifest->pipelines()[0] || $run->focusStatus.$run->duoStatus !== 'hh') {
                continue; // one run per block
            }
            foreach ($run->seating() as $index => $persona) {
                $bySeat[$index + 1][$persona->letter] = ($bySeat[$index + 1][$persona->letter] ?? 0) + 1;
            }
            $focus = $run->personas['focus']->letter;
            $byFocus[$focus] = ($byFocus[$focus] ?? 0) + 1;
        }

        foreach ([...array_map(fn (int $seat) => ["seat {$seat}", $bySeat[$seat]], array_keys($bySeat)), ['focus', $byFocus]] as [$label, $counts]) {
            $this->assertSame(self::SCENARIOS * 16, array_sum($counts), $label);
            $this->assertCount(3, $counts, $label);
            foreach ($counts as $letter => $blocks) {
                $share = $blocks / array_sum($counts);
                $this->assertTrue($share >= 0.25 && $share <= 0.42, "{$label} letter {$letter}: {$share}");
            }
        }
    }

    public function test_the_letters_are_drawn_apart_from_the_focus_seat(): void
    {
        // Under the old rule the letter followed the seat: the focus on seat 2 always read B.
        $focusLetters = [];
        foreach ($this->plan as $run) {
            $focusLetters[$run->seatOf('focus')][$run->personas['focus']->letter] = true;
        }

        foreach ($focusLetters as $seat => $letters) {
            $this->assertCount(3, $letters, "the focus on seat {$seat} reads every letter somewhere");
        }
    }

    public function test_the_master_seed_decides_the_seats_and_the_letters(): void
    {
        $seatsOf = fn (array $plan) => array_map(fn (RunPlan $run) => [$run->seats, array_map(fn ($persona) => $persona->letter, $run->seating())], $plan);

        $this->assertSame($seatsOf($this->plan), $seatsOf((new Planner)->plan(self::blockManifest(), 1, self::SCENARIOS)));
        $this->assertNotSame($seatsOf($this->plan), $seatsOf((new Planner)->plan(self::blockManifest(4712), 1, self::SCENARIOS)));
    }

    /** A loose bound against a broken draw such as "always seat 1", not a balance the planner promises. */
    public function test_every_seat_gets_between_25_and_42_percent_of_a_pipelines_runs(): void
    {
        $counts = [];
        foreach ($this->plan as $run) {
            $counts[$run->pipeline][$run->seatOf('focus')] = ($counts[$run->pipeline][$run->seatOf('focus')] ?? 0) + 1;
        }

        foreach ($counts as $pipeline => $seats) {
            $this->assertSame(self::SCENARIOS * 16 * 4, array_sum($seats), $pipeline);
            $this->assertCount(3, $seats, $pipeline);
            foreach ($seats as $seat => $runs) {
                $share = $runs / array_sum($seats);
                $this->assertTrue($share >= 0.25 && $share <= 0.42, "{$pipeline} seat {$seat}: {$share}");
            }
        }
    }
}
