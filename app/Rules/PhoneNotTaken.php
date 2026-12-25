<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Illuminate\Contracts\Validation\Rule;

/**
 * One phone line, one account: compares the LINE, not the exact text, so "0712 345 678" and "+254712345678"
 * clash (the old unique:users,contact_number let them both in). Pass the account's id on an edit form:
 * keeping one's own number, in any spelling, always passes.
 */
class PhoneNotTaken implements Rule
{
    public function __construct(private ?int $userId = null)
    {
    }

    public function passes($attribute, $value): bool
    {
        return ! PhoneNumber::clashes(is_scalar($value) ? (string) $value : null, $this->userId ?: null);
    }

    public function message(): string
    {
        return __('An account already exists with this phone number.');
    }
}
