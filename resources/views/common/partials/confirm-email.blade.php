{{-- "Confirm your email" reminder for a signed-in owner or affiliate. Blocks nothing; only withdrawals wait for it. --}}
@if (! session('demo_mode') && app(\App\Services\UserEmailVerifyService::class)->needsConfirming(auth()->user()))
    <div class="mb-4" id="csConfirmEmail" style="background:#FEF9EE;border:1px solid #F5E4C3;color:#854F0B;border-radius:10px;padding:13px 16px;font-size:13.5px;line-height:1.55;">
        <strong>{{ __('Confirm your email') }}</strong>
        <div style="overflow-wrap:anywhere;">{{ __('We sent a link to :email. You\'ll need it confirmed before you can withdraw money.', ['email' => auth()->user()->email]) }}</div>
        @php $ceHeld = (int) auth()->user()->role === USER_ROLE_OWNER ? app(\App\Services\TenantLoginHold::class)->heldCount((int) auth()->id()) : 0; @endphp
        @if ($ceHeld > 0)
            <div style="margin-top:4px;" id="csHeldLogins">{{ trans_choice(':count tenant is waiting for their login. It goes out as soon as you confirm.|:count tenants are waiting for their logins. They go out as soon as you confirm.', $ceHeld, ['count' => $ceHeld]) }}</div>
        @endif
        <div style="display:flex;flex-wrap:wrap;gap:6px 18px;margin-top:8px;align-items:center;">
            <form method="POST" action="{{ route('confirm-email.resend') }}" style="margin:0;">
                @csrf
                <button type="submit" style="background:#185FA5;color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:600;font-size:13px;">{{ __('Send the link again') }}</button>
            </form>
            <a href="{{ route('profile') }}" style="color:#185FA5;font-weight:600;">{{ __('Wrong address? Change it') }}</a>
        </div>
    </div>
@endif
