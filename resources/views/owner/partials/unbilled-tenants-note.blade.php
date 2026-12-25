{{--
  Active tenants whose rent is NOT billed automatically: their unit has no rent type (monthly /
  yearly / custom), so no rent schedule can exist. Never fixed silently (that would start billing
  people at the next run); the owner sets the rent type on the unit and billing starts at once.
    context 'tenants' — Tenants list: who, with a link to the units page.
    context 'tenant'  — one tenant's page: pass tenantId; shows only for that tenant.
  Owner = the signed-in user; renders nothing when everyone is billed.
--}}
@php
    $ubContext = $context ?? 'tenants';
    $ubOwner   = auth()->check() && (int) auth()->user()->role === USER_ROLE_OWNER ? (int) auth()->id() : 0;
    $ubList    = collect();
    if ($ubOwner && \Illuminate\Support\Facades\Schema::hasColumn('property_units', 'rent_type')) {
        try {
            $ubList = \App\Services\InvoiceRecurringService::unbilledTenants($ubOwner, $ubContext === 'tenant' ? ((int) ($tenantId ?? 0) ?: -1) : null);
        } catch (\Throwable $e) {
            $ubList = collect();
        }
    }
    $ubUnitsUrl = \Illuminate\Support\Facades\Route::has('owner.property.allUnit') ? route('owner.property.allUnit') : null;
@endphp
@if ($ubList->isNotEmpty())
    <div id="{{ $ubContext === 'tenant' ? 'tdUnbilled' : 'csUnbilledNote' }}" role="status"
         style="display:flex;gap:12px;align-items:flex-start;padding:14px 16px;margin:0 0 18px;border:1px solid #F5C2C2;background:#FFF7F7;border-radius:12px;color:#7F1D1D;font-size:14px;line-height:1.5;">
        <i class="ri-error-warning-fill" style="font-size:20px;color:#DC2626;line-height:1.2;" aria-hidden="true"></i>
        <div style="flex:1;min-width:0;">
            @if ($ubContext === 'tenant')
                <strong style="display:block;color:#7F1D1D;">{{ __('Rent isn\'t billed automatically') }}</strong>
                {{ __('Their unit, :unit, has no rent type (monthly or yearly), so no monthly invoice is made for them. Set it on the unit and billing starts straight away.', ['unit' => $ubList->first()->unit_name]) }}
            @else
                <strong style="display:block;color:#7F1D1D;">
                    {{ trans_choice(':count tenant isn\'t billed automatically|:count tenants aren\'t billed automatically', $ubList->count(), ['count' => $ubList->count()]) }}
                </strong>
                {{ __('Their unit has no rent type (monthly or yearly), so no monthly invoice is made for them:') }}
                <strong>{{ $ubList->take(5)->map(fn ($t) => $t->name . ($t->unit_name !== '' ? ' (' . $t->unit_name . ')' : ''))->join(', ') }}{{ $ubList->count() > 5 ? ' ' . __('and :n more', ['n' => $ubList->count() - 5]) : '' }}</strong>.
                {{ __('Set the rent type on each unit and billing starts straight away.') }}
            @endif
            @if ($ubUnitsUrl)
                <div style="margin-top:8px;"><a href="{{ $ubUnitsUrl }}" style="color:#185FA5;font-weight:600;">{{ __('Set the rent type in All Units') }} →</a></div>
            @endif
        </div>
    </div>
@endif
