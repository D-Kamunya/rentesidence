{{--
    Read-only unit deposit, shown once the owner has a deposit POLICY (auto-booking G2): the policy is
    the single source of truth and the PropertyUnit `saving` hook enforces it server-side, so these
    hidden inputs only keep the existing form validation / JS happy — they can't change anything.

    @param array  $policy      ['policy' => ..., 'value' => ...] from DepositPolicyService::forOwner
    @param string $typeName    input name for the type   (e.g. 'security_deposit_type' or 'propertyUnit[security_deposit_type][]')
    @param string $amountName  input name for the amount
    @param string $typeId      optional id for the type input
    @param string $amountId    optional id for the amount input
    @param string $labelClass  optional label class to match the host form
--}}
@php
    $svc = app(\App\Services\DepositPolicyService::class);
    [$dpType, $dpAmount] = $svc->unitTerms($policy['policy'], $policy['value']);
    $dpLabel = $svc->label($policy['policy'], $policy['value']);
@endphp
<div class="dp-locked">
    <input type="hidden" name="{{ $typeName }}" @if(!empty($typeId)) id="{{ $typeId }}" @endif value="{{ $dpType }}">
    <input type="hidden" name="{{ $amountName }}" @if(!empty($amountId)) id="{{ $amountId }}" @endif value="{{ $dpAmount }}">
    <span class="dp-locked__val"><i class="ri-lock-line"></i> {{ $dpLabel }}</span>
    <a href="{{ route('owner.booking.index') }}#depositPolicy" class="dp-locked__link" target="_blank" rel="noopener">{{ __('Set by your deposit policy — change') }}</a>
</div>
@once
<style>
.dp-locked { display: flex; flex-direction: column; gap: 2px; padding: 8px 10px; border-radius: 8px; background: #F4F9FE; border: 0.5px solid #B5D4F4; }
.dp-locked__val { font-size: 13px; font-weight: 600; color: #0B3A66; display: inline-flex; align-items: center; gap: 5px; }
.dp-locked__link { font-size: 11.5px; color: #185FA5; text-decoration: underline; }
.dp-locked__link:hover { color: #134D87; }
</style>
@endonce
