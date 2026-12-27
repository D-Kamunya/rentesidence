<?php

namespace App\Exceptions;

/**
 * A claim-with-consent action refused for a reason the owner should read as-is (already answered,
 * sent too recently). Anything else thrown while handling a claim is logged, never shown.
 */
class AccountClaimRefused extends \RuntimeException
{
}
