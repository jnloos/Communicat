<?php

namespace App\Discussion\Values;

/**
 * A turn's selection as stored in job_logs.selection, and the one place that
 * knows its shape: the top-level keys (selector, speaker_id, signals,
 * reasoning, tie_broken, tokens) and the signals each selector writes --
 *
 *   RoundRobinSelector    seat
 *   HighestBidSelector    bids (token => priority), fallbacks (tokens whose bid was unreadable)
 *   OrchestratorSelector  token, fallback
 *   JudgeSelector         token, fallback
 *   BlindJudgeSelector    label, order (letter => expert id), fallback
 *
 * The signals name experts by their prompt token, the seat ("S2"), which means
 * something only within its run; tokens (token => expert id, every contributing
 * expert) keeps the mapping with the record. Runs before seat tokens have no
 * tokens key and name experts as "E" plus their id, which the readers fall back to.
 *
 * It wraps the stored array rather than mapping it onto fields, because old
 * runs may carry keys or malformed values no current selector writes, and
 * toArray() must hand every one of them back unchanged.
 */
final readonly class SelectionRecord
{
    /** How runs before seat tokens named an expert: "E" and its id. */
    private const LEGACY_PREFIX = 'E';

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

    public function speakerId(): ?int
    {
        $speaker = $this->data['speaker_id'] ?? null;

        return $speaker === null ? null : (int) $speaker;
    }

    public function reasoning(): ?string
    {
        return self::string($this->data['reasoning'] ?? null);
    }

    public function tieBroken(): ?bool
    {
        $tieBroken = $this->data['tie_broken'] ?? null;

        return $tieBroken === null ? null : (bool) $tieBroken;
    }

    /** The blind judge's letter. */
    public function label(): ?string
    {
        return self::string($this->signals()['label'] ?? null);
    }

    /**
     * Whether the selector fell back: for Orchestrator and the judges the
     * model's pick was unreadable, for Score any agent's bid was (not
     * necessarily the speaker's). Null for a selector that records neither
     * (round robin).
     */
    public function fallback(): ?bool
    {
        $signals = $this->signals();

        if (array_key_exists('fallback', $signals)) {
            return $signals['fallback'] === null ? null : (bool) $signals['fallback'];
        }

        return array_key_exists('fallbacks', $signals) ? $signals['fallbacks'] !== [] : null;
    }

    /**
     * An expert's bid in a Score turn. An unreadable bid is stored as the
     * lowest priority with its token listed in fallbacks: that 1 was never
     * said, so the bid is null and flagged as imputed. Not a Score turn, or
     * no expert: both null.
     *
     * @return array{bid: int|null, imputed: bool|null}
     */
    public function bidOf(?int $expertId): array
    {
        $signals = $this->signals();

        if (! is_array($signals['bids'] ?? null) || $expertId === null) {
            return ['bid' => null, 'imputed' => null];
        }

        $token = $this->tokenOf($expertId);

        if (in_array($token, $signals['fallbacks'] ?? [], true)) {
            return ['bid' => null, 'imputed' => true];
        }

        return ['bid' => $signals['bids'][$token] ?? null, 'imputed' => false];
    }

    /** The token the record names an expert by: from tokens, else the legacy E-token of an older run. */
    private function tokenOf(int $expertId): string
    {
        $tokens = $this->data['tokens'] ?? null;

        return (is_array($tokens) ? self::keyOf($expertId, $tokens) : null) ?? self::LEGACY_PREFIX.$expertId;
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

    /** The key an expert id stands under: a letter in the order signal, a token in tokens. */
    private static function keyOf(int $expertId, array $order): ?string
    {
        foreach ($order as $letter => $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id === $expertId) {
                return (string) $letter;
            }
        }

        return null;
    }
}
