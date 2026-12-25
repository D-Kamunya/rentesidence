{{--
  Tenant logins held until the landlord confirms their email (TenantLoginHold). Shown where logins
  are sent and paid for, not only on the dashboard, so the owner sees the pause where they'd look.
    context 'tenants' — Tenants list: how many are held, and that nothing else waits.
    context 'sms'     — SMS Credits: held messages are not sent and not charged yet.
    context 'tenant'  — one tenant's page: pass tenantUserId (+ tenantName); shows only if THAT login is held.
  Renders nothing when nothing is held. The owner is always the signed-in user (no other owner's count).
--}}
@php
    $hlContext = $context ?? 'tenants';
    $hlOwner   = auth()->check() && (int) auth()->user()->role === USER_ROLE_OWNER ? (int) auth()->id() : 0;
    $hlHold    = app(\App\Services\TenantLoginHold::class);
    if (! $hlOwner) {
        $hlCount = 0;
    } elseif ($hlContext === 'tenant') {
        $hlCount = ! empty($tenantUserId) && $hlHold->isHeld((int) $tenantUserId, $hlOwner) ? 1 : 0;
    } else {
        $hlCount = $hlHold->heldCount($hlOwner);
    }
@endphp
@if ($hlCount > 0)
    <div id="{{ $hlContext === 'tenant' ? 'tdLoginHeld' : 'csHeldLoginsNote' }}" role="status"
         style="display:flex;gap:12px;align-items:flex-start;padding:14px 16px;margin:0 0 18px;border:1px solid #F3D9A4;background:#FFFAEF;border-radius:12px;color:#7C4A03;font-size:14px;line-height:1.5;">
        <i class="ri-time-fill" style="font-size:20px;color:#D97706;line-height:1.2;" aria-hidden="true"></i>
        <div style="flex:1;min-width:0;">
            @if ($hlContext === 'tenant')
                <strong style="display:block;color:#5B3A06;">{{ __('Login on hold') }}</strong>
                {{ __(':name hasn\'t received a login yet. It goes out by SMS and email the moment you confirm your email address.', ['name' => ($tenantName ?? '') ?: __('This tenant')]) }}
            @else
                <strong style="display:block;color:#5B3A06;">
                    {{ trans_choice(':count tenant login is on hold|:count tenant logins are on hold', $hlCount, ['count' => $hlCount]) }}
                </strong>
                @if ($hlContext === 'sms')
                    {{ __('Not sent and not charged yet. They go out by SMS and email, using your SMS credits, the moment you confirm your email address.') }}
                @else
                    {{ __('Those tenants haven\'t received their login yet. They go out by SMS and email the moment you confirm your email address. Nothing else is waiting: you can keep adding tenants and invoices.') }}
                @endif
            @endif
            <form method="POST" action="{{ route('confirm-email.resend') }}" style="margin:8px 0 0;">
                @csrf
                <button type="submit" style="background:none;border:0;padding:0;color:#185FA5;font-weight:600;cursor:pointer;">
                    {{ __('Send the confirmation link again') }} →
                </button>
            </form>
        </div>
    </div>
@endif
