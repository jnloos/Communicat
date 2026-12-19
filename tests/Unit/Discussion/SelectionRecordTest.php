<?php

namespace Tests\Unit\Discussion;

use App\Discussion\Values\SelectionRecord;
use PHPUnit\Framework\TestCase;

class SelectionRecordTest extends TestCase
{
    public function test_round_robin_records_no_fallback(): void
    {
        $record = SelectionRecord::written('RoundRobinSelector', 3, SelectionRecord::seatSignals(2), '', false, []);

        $this->assertNull($record->fallback());
        $this->assertSame([
            'selector' => 'RoundRobinSelector',
            'speaker_id' => 3,
            'signals' => ['seat' => 2],
            'reasoning' => '',
            'tie_broken' => false,
            'tokens' => [],
        ], $record->toArray());
    }

    public function test_score_falls_back_when_any_bid_was_unreadable(): void
    {
        $record = SelectionRecord::written('HighestBidSelector', 1, SelectionRecord::bidSignals(['E1' => 4, 'E2' => 1], ['E2']), '', false, []);

        $this->assertTrue($record->fallback());
    }

    public function test_score_with_every_bid_readable_did_not_fall_back(): void
    {
        $record = SelectionRecord::fromArray(['signals' => SelectionRecord::bidSignals(['E1' => 4], [])]);

        $this->assertFalse($record->fallback());
    }

    public function test_orchestrator_and_judge_fall_back_on_an_unreadable_pick(): void
    {
        $picked = SelectionRecord::written('OrchestratorSelector', 1, SelectionRecord::pickSignals('E1', fallback: false), 'why', false, []);
        $missed = SelectionRecord::written('JudgeSelector', 2, SelectionRecord::pickSignals('E7', fallback: true), 'why', true, []);

        $this->assertFalse($picked->fallback());
        $this->assertTrue($missed->fallback());
        $this->assertSame(['token' => 'E7', 'fallback' => true], $missed->toArray()['signals']);
    }

    public function test_blind_judge_carries_its_label_and_order(): void
    {
        $record = SelectionRecord::written('BlindJudgeSelector', 5, SelectionRecord::blindPickSignals('B', ['A' => 4, 'B' => 5], fallback: false), '', false, []);

        $this->assertFalse($record->fallback());
        $this->assertSame(['label' => 'B', 'order' => ['A' => 4, 'B' => 5], 'fallback' => false], $record->toArray()['signals']);
    }

    public function test_an_empty_or_missing_selection_reads_as_nothing(): void
    {
        $record = SelectionRecord::fromArray(null);

        $this->assertTrue($record->isEmpty());
        $this->assertSame([], $record->toArray());
        $this->assertNull($record->selector());
        $this->assertNull($record->fallback());
    }

    public function test_unknown_keys_and_malformed_signals_survive_a_round_trip(): void
    {
        $stored = ['selector' => 'JudgeSelector', 'speaker_id' => 1, 'signals' => 'x', 'scores' => ['E1' => 8]];

        $this->assertSame($stored, SelectionRecord::fromArray($stored)->toArray());
        $this->assertNull(SelectionRecord::fromArray($stored)->fallback());
    }
}
