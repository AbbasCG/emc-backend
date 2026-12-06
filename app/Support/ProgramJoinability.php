<?php

namespace App\Support;

use App\Exceptions\ProgramJourneyException;
use Carbon\CarbonImmutable;

/**
 * The answer of ProgramJoinService::joinability(): EVERY join check that failed, in the order join() reports them, plus the meeting
 * link and the window. join() throws the first failure; the dashboard join card (GET /api/student/program-join-cards) reads the same
 * object, so a card can never offer what join refuses (nor hide what join allows).
 *
 * The URL is for join() only: never serialise this object into a response.
 */
final class ProgramJoinability
{
    /** The refusals a card may still show (the participant is in, the meeting is theirs): the rest hide the card. */
    public const CARD_TOLERATED = ['EMAIL_NOT_VERIFIED', 'NOT_YET_OPEN', 'NO_LINK'];

    /** @param list<ProgramJourneyException> $failures */
    public function __construct(
        public readonly array $failures,
        public readonly ?string $url,
        public readonly CarbonImmutable $opensAt,
    ) {
    }

    public function allowed(): bool
    {
        return $this->failures === [];
    }

    public function first(): ?ProgramJourneyException
    {
        return $this->failures[0] ?? null;
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_map(fn (ProgramJourneyException $e) => $e->errorCode, $this->failures);
    }

    public function has(string $code): bool
    {
        return in_array($code, $this->codes(), true);
    }

    /** Whether a dashboard card may show this meeting: nothing failed beyond an unverified e-mail, a window not open yet, a missing link. */
    public function cardVisible(): bool
    {
        return array_diff($this->codes(), self::CARD_TOLERATED) === [];
    }
}
