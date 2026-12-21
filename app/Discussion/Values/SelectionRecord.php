<?php

namespace App\Discussion\Values;

/**
 * Shape of job_logs.selection in one place; the signals per selector are listed below.
 * Experts are named by seat token ("S2", valid only within the run; `tokens` maps
 * token => expert id), and runs before seat tokens use "E" plus the id.
 *
 *   RoundRobinSelector    seat
 *   HighestBidSelector    bids (token => priority), fallbacks (tokens whose bid was unreadable)
 *   OrchestratorSelector  token, fallback
 *   JudgeSelector         token, fallback
 *   BlindJudgeSelector    label, order (letter => expert id), fallback
 *
 * Wraps the raw array so unknown keys of old runs survive toArray().
 */
final readonly class SelectionRecord
{
    private function __construct(private array $data) {}

    public static function fromArray(?array $selection): self
    {
        return new self($selection ?? []);
    }

    /**
     * What a selector's Selection stores; Selection::toArray() goes through here.
     *
     * @param  array<string, int>  $tokens  token => expert id (Project::promptIds())
     */
    public static function written(string $selector, int $speakerId, array $signals, string $reasoning, bool $tieBroken, array $tokens): self
    {
        return new self([
            'selector' => $selector,
            'speaker_id' => $speakerId,
            'signals' => $signals,
            'reasoning' => $reasoning,
            'tie_broken' => $tieBroken,
            'tokens' => $tokens,
        ]);
    }

    /** @param  array<string, int>  $bids  token => priority, an unreadable bid already imputed */
    public static function bidSignals(array $bids, array $fallbacks): array
    {
        return ['bids' => $bids, 'fallbacks' => $fallbacks];
    }

    /** The orchestrator's or the judge's pick, as the token the model answered with. */
    public static function pickSignals(?string $token, bool $fallback): array
    {
        return ['token' => $token, 'fallback' => $fallback];
    }

    /** @param  array<string, int>  $order  letter => expert id */
    public static function blindPickSignals(?string $label, array $order, bool $fallback): array
    {
        return ['label' => $label, 'order' => $order, 'fallback' => $fallback];
    }

    public static function seatSignals(int $seat): array
    {
        return ['seat' => $seat];
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function isEmpty(): bool
    {
        return $this->data === [];
    }

    public function selector(): ?string
    {
        return self::string($this->data['selector'] ?? null);
    }

    public function reasoning(): ?string
    {
        return self::string($this->data['reasoning'] ?? null);
    }

    /**
     * Whether the selector fell back (Score: any agent's bid was unreadable). Null for round
     * robin.
     */
    public function fallback(): ?bool
    {
        $signals = $this->signals();

        if (array_key_exists('fallback', $signals)) {
            return $signals['fallback'] === null ? null : (bool) $signals['fallback'];
        }

        return array_key_exists('fallbacks', $signals) ? $signals['fallbacks'] !== [] : null;
    }

    private function signals(): array
    {
        $signals = $this->data['signals'] ?? null;

        return is_array($signals) ? $signals : [];
    }

    /** A malformed value from an old run or a bundle reads as absent instead of throwing. */
    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
