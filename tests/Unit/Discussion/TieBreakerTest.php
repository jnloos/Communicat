<?php

namespace Tests\Unit\Discussion;

use App\Discussion\Support\TieBreaker;
use App\Models\Expert;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TieBreakerTest extends TestCase
{
    private const DRAWS = 20_000;

    /** @return list<Expert> */
    private function experts(int $count): array
    {
        return array_map(fn (int $id) => (new Expert)->forceFill(['id' => $id]), range(1, $count));
    }

    public function test_a_single_candidate_wins(): void
    {
        $this->assertSame(1, (new TieBreaker)->pick($this->experts(1))->id);
    }

    public function test_it_refuses_an_empty_list(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TieBreaker)->pick([]);
    }

    /** The bounds lie more than 7 standard errors out, so a fair draw practically never fails here. */
    #[TestWith([2])]
    #[TestWith([3])]
    public function test_every_candidate_wins_equally_often_and_no_draw_depends_on_the_last(int $count): void
    {
        $breaker = new TieBreaker;
        $experts = $this->experts($count);
        $picks = array_map(fn () => $breaker->pick($experts)->id, range(1, self::DRAWS));

        $repeats = 0;
        foreach (array_slice($picks, 1) as $index => $pick) {
            $repeats += (int) ($pick === $picks[$index]);
        }

        $this->assertEqualsWithDelta(1 / $count, $repeats / (self::DRAWS - 1), 0.025, 'repeated picks');
        $this->assertCount($count, array_count_values($picks));
        foreach (array_count_values($picks) as $wins) {
            $this->assertEqualsWithDelta(1 / $count, $wins / self::DRAWS, 0.025, 'wins');
        }
    }
}
