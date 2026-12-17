<?php

namespace App\Services\Payment\Status;

/**
 * What a payment provider says about one payment, in provider-neutral terms. Every checker
 * (M-Pesa STK today; card, bank, other mobile money later) answers with one of these, so the
 * reconciler and the verify pages never read a provider's raw codes.
 */
final class PaymentStatus
{
    public const PAID    = 'paid';     // money moved: settle it
    public const FAILED  = 'failed';   // final: no money moved (cancelled, timed out, wrong PIN, no funds…)
    public const PENDING = 'pending';  // the provider is still processing: ask again later
    public const UNKNOWN = 'unknown';  // couldn't tell (provider unreachable, unrecognised answer): ask again, never act

    /** Code on an UNKNOWN answer when the provider's firewall blocked us: stop asking it for this run. */
    public const BLOCKED = 'blocked';

    private function __construct(
        public readonly string $state,
        public readonly ?string $code = null,
        public readonly ?string $description = null,
    ) {
    }

    public static function paid(?string $code = null, ?string $description = null): self
    {
        return new self(self::PAID, $code, $description);
    }

    public static function failed(?string $code = null, ?string $description = null): self
    {
        return new self(self::FAILED, $code, $description);
    }

    public static function pending(?string $code = null, ?string $description = null): self
    {
        return new self(self::PENDING, $code, $description);
    }

    public static function unknown(?string $code = null, ?string $description = null): self
    {
        return new self(self::UNKNOWN, $code, $description);
    }

    public function isPaid(): bool
    {
        return $this->state === self::PAID;
    }

    public function isFailed(): bool
    {
        return $this->state === self::FAILED;
    }

    public function isBlocked(): bool
    {
        return $this->state === self::UNKNOWN && $this->code === self::BLOCKED;
    }

    /** Neither paid nor failed: nothing may be changed on the strength of this answer. */
    public function isOpen(): bool
    {
        return $this->state === self::PENDING || $this->state === self::UNKNOWN;
    }
}
