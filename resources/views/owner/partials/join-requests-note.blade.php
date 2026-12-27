{{--
  Requests this owner sent to people who already have an account (claim with consent): waiting for them to
  confirm, or answered "no" in the last 14 days. Shows only what the OWNER typed (never the account's own
  details) and only the signed-in owner's requests. Renders nothing when there are none.
--}}
@php
    $jrOwner = auth()->check() && (int) auth()->user()->role === USER_ROLE_OWNER ? (int) auth()->id() : 0;
    $jrList  = $jrOwner && app(\App\Services\AccountClaimService::class)->ready()
        ? \App\Models\AccountClaim::where('owner_user_id', $jrOwner)
            ->where('kind', \App\Models\AccountClaim::KIND_OWNER_ADD)
            ->where(function ($q) {
                $q->where('status', \App\Models\AccountClaim::STATUS_PENDING)
                  ->orWhere(fn ($d) => $d->where('status', \App\Models\AccountClaim::STATUS_DECLINED)->where('responded_at', '>', now()->subDays(14)));
            })
            ->latest('id')->limit(20)->get()
        : collect();
@endphp
@if ($jrList->isNotEmpty())
    <div id="csJoinRequests" role="status"
         style="padding:14px 16px;margin:0 0 18px;border:1px solid #B5D4F4;background:#F3F8FD;border-radius:12px;color:#0C447C;font-size:14px;line-height:1.5;">
        <strong style="display:block;color:#0C447C;margin-bottom:4px;">
            {{ trans_choice(':count request to add a tenant|:count requests to add tenants', $jrList->count(), ['count' => $jrList->count()]) }}
        </strong>
        <div style="color:#33506E;margin-bottom:8px;">{{ __('These people already have a Centresidence account, so they confirm before they are added. Once they accept, their tenancy starts with the unit and rent you set.') }}</div>
        @foreach ($jrList as $jr)
            @php
                $jrName = $jr->typedName() ?: __('Tenant');
                $jrLive = $jr->isLive();
                $jrUnit = $jr->unit_id ? \App\Models\PropertyUnit::find($jr->unit_id) : null;
            @endphp
            <div data-join-request="{{ $jr->id }}" style="display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;padding:8px 0;border-top:1px solid #D6E6F6;">
                <span style="font-weight:600;color:#1B1E22;min-width:140px;">{{ $jrName }}@if ($jrUnit)<span style="font-weight:400;color:#5F6B7A;"> · {{ $jrUnit->unit_name ?: __('Unit') }}</span>@endif</span>
                <span style="flex:1;min-width:180px;color:#5F6B7A;font-size:13px;">
                    @if ($jr->status === \App\Models\AccountClaim::STATUS_DECLINED)
                        <span style="color:#993C1D;font-weight:600;">{{ __('Said no') }}</span> · {{ $jr->responded_at?->diffForHumans() }}
                    @elseif (! $jr->sent_at && ! $jr->unit_id)
                        {{-- A request goes out only with its home chosen (AccountClaimService::assertReadyToSend). --}}
                        <span style="color:#854F0B;font-weight:600;">{{ __('Not finished') }}</span> · {{ __('no unit was chosen. Withdraw it and add them again from Add Tenant.') }}
                    @elseif (! $jr->sent_at)
                        <span style="color:#854F0B;font-weight:600;">{{ __('Not sent yet') }}</span> · {{ __('the setup wasn’t saved') }}
                    @elseif (! $jrLive)
                        <span style="color:#854F0B;font-weight:600;">{{ __('Link expired') }}</span> · {{ __('resend to try again') }}
                    @else
                            {{ __('Waiting for them') }} · {{ __('sent :when', ['when' => $jr->sent_at->diffForHumans()]) }}
                    @endif
                </span>
                @if ($jr->status === \App\Models\AccountClaim::STATUS_PENDING)
                    @if ($jr->sent_at || $jr->unit_id)
                    <button type="button" class="cs-jr-act" data-url="{{ route('owner.tenant.join-request.resend', $jr->id) }}"
                            style="background:none;border:0;padding:0;color:#185FA5;font-weight:600;cursor:pointer;">{{ $jr->sent_at ? __('Resend') : __('Send') }}</button>
                    @endif
                    <button type="button" class="cs-jr-act" data-url="{{ route('owner.tenant.join-request.cancel', $jr->id) }}" data-confirm="1"
                            style="background:none;border:0;padding:0;color:#993C1D;font-weight:600;cursor:pointer;">{{ __('Withdraw') }}</button>
                @endif
            </div>
        @endforeach
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('#csJoinRequests .cs-jr-act').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var go = function () {
                        fetch(btn.dataset.url, {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': @json(csrf_token()), 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                        }).then(function (r) { return r.json(); }).then(function (res) {
                            if (window.toastr) { res.status ? toastr.success(res.message) : toastr.error(res.message); }
                            if (res.status) { setTimeout(function () { window.location.reload(); }, 900); }
                        });
                    };
                    if (!btn.dataset.confirm || typeof csConfirm !== 'function') { return go(); }
                    csConfirm({
                        title: @json(__('Withdraw this request?')),
                        message: @json(__('Their link stops working. You can send a new request later.')),
                        confirmText: @json(__('Withdraw'))
                    }).then(function (ok) { if (ok) go(); });
                });
            });
        });
    </script>
@endif
