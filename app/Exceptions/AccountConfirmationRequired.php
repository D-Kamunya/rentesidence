<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * Thrown inside an approval when the applicant's email or phone belongs to an existing account they
 * haven't proved is theirs. The approval rolls back; the caller then asks the account holder to confirm.
 */
class AccountConfirmationRequired extends \RuntimeException
{
    public function __construct(public readonly User $account)
    {
        parent::__construct(__('This applicant already has an account and must confirm it is theirs first.'));
    }
}
