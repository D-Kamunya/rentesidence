{{--
  "Not finished yet": this owner's DRAFT tenancies. The Tenants list shows active tenants only, so a draft
  (an Add Tenant left half-way, or someone who accepted a request after their unit was let meanwhile) used
  to be reachable only from a bell notice, and was easily lost. Each row: Finish setup (the edit wizard,
  which ends with the move-in invoice choice) or Discard. Renders nothing when there are none.
--}}
@php
    $dnOwner  = auth()->check() && (int) auth()->user()->role === USER_ROLE_OWNER ? (int) auth()->id() : 0;
    $dnQuery = fn () => \App\Models\Tenant::where('owner_user_id', $dnOwner)
        ->where('status', TENANT_STATUS_DRAFT)
        ->whereHas('user');
    $dnTotal  = $dnOwner ? $dnQuery()->count() : 0;
    // Newest first; only 3 open by default so an account with old abandoned drafts keeps its list in view.
    $dnDrafts = $dnTotal ? $dnQuery()->with(['user', 'unit'])->latest('id')->limit(50)->get() : collect();
    $dnShown  = 3;
@endphp
@if ($dnDrafts->isNotEmpty())
    <div id="csDraftTenants" role="status"
         style="padding:14px 16px;margin:0 0 18px;border:1px solid #F3D9A4;background:#FFFAEF;border-radius:12px;color:#7C4A03;font-size:14px;line-height:1.5;">
        <strong style="display:block;color:#5B3A06;margin-bottom:4px;">
            {{ trans_choice(':count tenant not finished yet|:count tenants not finished yet', $dnTotal, ['count' => $dnTotal]) }}
        </strong>
        <div style="color:#7C5A1E;margin-bottom:8px;">{{ __('They aren’t billed and can’t pay until you finish: choose their unit and rent, then set up the first invoice.') }}</div>
        @foreach ($dnDrafts as $dn)
            @php
                $dnName = trim(optional($dn->user)->first_name . ' ' . optional($dn->user)->last_name) ?: __('Tenant');
            @endphp
            <div data-draft-tenant="{{ $dn->id }}" @if ($loop->index >= $dnShown) data-draft-more hidden @endif style="flex-wrap:wrap;gap:8px 14px;align-items:center;padding:8px 0;border-top:1px solid #F1E2C2;">
                <span style="font-weight:600;color:#1B1E22;min-width:140px;">{{ $dnName }}</span>
                <span style="flex:1;min-width:180px;color:#7C6A4A;font-size:13px;">
                    {{ $dn->unit ? __('Unit :unit chosen, not finished', ['unit' => $dn->unit->unit_name]) : __('No unit yet') }}
                    · {{ __('started :when', ['when' => $dn->created_at?->diffForHumans()]) }}
                </span>
                <a href="{{ route('owner.tenant.edit', $dn->id) }}" style="color:#185FA5;font-weight:600;text-decoration:none;">{{ __('Finish setup') }}</a>
                <form method="POST" action="{{ route('owner.tenant.draft.discard') }}" style="margin:0;"
                      data-cs-confirm="{{ __('Discard :name? Nothing was billed. You can add them again later.', ['name' => $dnName]) }}"
                      data-cs-confirm-title="{{ __('Discard this draft?') }}" data-cs-confirm-ok="{{ __('Discard') }}" data-cs-confirm-tone="danger">
                    @csrf
                    <input type="hidden" name="id" value="{{ $dn->id }}">
                    <button type="submit" style="background:none;border:0;padding:0;color:#993C1D;font-weight:600;cursor:pointer;">{{ __('Discard') }}</button>
                </form>
            </div>
        @endforeach
        @if ($dnDrafts->count() > $dnShown)
            <button type="button" data-draft-toggle
                    onclick="var more=document.querySelectorAll('#csDraftTenants [data-draft-more]');var open=this.getAttribute('aria-expanded')==='true';more.forEach(function(r){r.hidden=open;});this.setAttribute('aria-expanded',open?'false':'true');this.textContent=open?this.dataset.more:this.dataset.less;"
                    aria-expanded="false" data-more="{{ __('Show all :count', ['count' => $dnDrafts->count()]) }}" data-less="{{ __('Show fewer') }}"
                    style="background:none;border:0;padding:8px 0 0;color:#185FA5;font-weight:600;cursor:pointer;">{{ __('Show all :count', ['count' => $dnDrafts->count()]) }}</button>
        @endif
    </div>
    <style>#csDraftTenants [data-draft-tenant]:not([hidden]) { display: flex; gap: 8px 14px; align-items: center; padding: 8px 0; border-top: 1px solid #F1E2C2; }</style>
@endif
