<?php

namespace App\Http\Controllers;

use App\Services\AccountClaimService;

/**
 * The public "Confirm it's you" page (claim with consent). Whoever holds the link got it on the account's
 * own email or phone, the same proof "forgot password" accepts. Opening the link changes nothing (mail
 * scanners open links); only the buttons (POST) answer.
 */
class AccountClaimController extends Controller
{
    public function __construct(private AccountClaimService $claims)
    {
    }

    public function show(string $token)
    {
        $claim = $this->claims->findByToken($token);
        if (! $claim || ! $claim->isLive()) {
            return response()->view('account-claim.confirm', ['state' => 'ended'], 410);
        }

        return view('account-claim.confirm', ['state' => 'ask', 'token' => $token] + $this->claims->describe($claim));
    }

    public function accept(string $token)
    {
        $r = $this->claims->accept($token);

        return view('account-claim.confirm', [
            'state'    => $r['ok'] ? 'accepted' : 'refused',
            'kind'     => $r['kind'],
            'message'  => $r['message'],
            'outcome'  => $r['outcome'] ?? null,
            'unit'     => $r['unit'] ?? null,
            'property' => $r['property'] ?? null,
        ]);
    }

    public function decline(string $token)
    {
        $r = $this->claims->decline($token);

        return view('account-claim.confirm', ['state' => $r['ok'] ? 'declined' : 'ended', 'kind' => $r['kind']]);
    }
}
