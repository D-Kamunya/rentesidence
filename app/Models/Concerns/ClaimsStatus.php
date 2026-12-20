<?php

namespace App\Models\Concerns;

/**
 * Move a payout row from one status to the next EXACTLY once. Reading the status and then acting on it
 * lets two requests (a double click, two admins, a callback racing a timeout) both pass the check and
 * both refund or both pay. Here the check IS the write: only one caller can win.
 */
trait ClaimsStatus
{
    /** True only for the caller that made the transition; everyone else gets false and must not touch money. */
    public function claimStatus(int|string $from, array $changes): bool
    {
        $won = static::query()->whereKey($this->getKey())->where('status', $from)->update($changes) === 1;
        $this->refresh();

        return $won;
    }
}
