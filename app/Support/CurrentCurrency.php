<?php

namespace App\Support;

use App\Models\Currency;

/**
 * The active currency, looked up ONCE per request / queued job (bound as a scoped service, so Laravel
 * forgets it after each request and each job; a currency change made in admin shows on the next one).
 * Before this, every currencyPrice() asked the database twice (symbol + placement): ~140 queries on a
 * tenant's invoice page with 57 invoices.
 */
class CurrentCurrency
{
    private bool $loaded = false;
    private ?Currency $row = null;

    public function row(): ?Currency
    {
        if (! $this->loaded) {
            $this->row = Currency::where('current_currency', 'on')->first();
            $this->loaded = true;
        }

        return $this->row;
    }
}
