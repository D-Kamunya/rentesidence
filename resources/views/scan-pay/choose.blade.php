@extends('saas.frontend.layouts.app')
@section('content')
@php $pageTitle = $pageTitle ?? __('Choose what to pay'); @endphp

{{-- Two or more unpaid months: the tenant PICKS (nothing preselected), and every button names its
     month, so nobody pays October believing it was December (pay-card decision 3). --}}

<style>
  .sp-page{background:#FAF9F6;}
  .sp-wrap{max-width:520px;margin:0 auto;padding:160px 20px 90px;}
  .sp-card{background:#FFFFFF;border:1px solid #E6E1D8;border-radius:18px;padding:30px 26px;
    box-shadow:0 1px 2px rgba(20,23,28,.04),0 10px 30px rgba(20,23,28,.05);}
  .sp-eyebrow{font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#185FA5;margin:0 0 6px;}
  .sp-card h1{font-size:22px;font-weight:750;color:#1B1E22;margin:0 0 6px;}
  .sp-lead{font-size:14.5px;line-height:1.6;color:#6B7280;margin:0 0 20px;}
  .sp-row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px;padding:14px 0;border-top:1px solid #EFEBE4;}
  .sp-row__month{font-size:16px;font-weight:700;color:#1B1E22;margin:0;}
  .sp-row__meta{font-size:13px;color:#6B7280;margin:2px 0 0;}
  .sp-tag{display:inline-block;margin-left:6px;font-size:11px;font-weight:700;border-radius:999px;padding:1px 8px;vertical-align:middle;}
  .sp-tag--late{color:#B42318;background:#FEE4E2;}
  .sp-tag--due{color:#92590A;background:#FEF3DC;}
  .sp-pay{flex:none;display:inline-block;background:#3ab54a;color:#fff;font-weight:700;font-size:14px;border-radius:10px;
    padding:10px 14px;text-decoration:none;white-space:nowrap;}
  .sp-pay:hover{background:#2e8f3b;color:#fff;}
  .sp-note{font-size:13px;color:#6B7280;line-height:1.55;margin:18px 0 0;}
  .sp-forget{display:block;text-align:center;font-size:13px;color:#6B7280;margin:18px 0 0;}
</style>

<div class="sp-page">
<div class="sp-wrap">
  <div class="sp-card">
    <p class="sp-eyebrow">{{ optional($tenant->property)->name }}@if(optional($tenant->unit)->unit_name) · {{ $tenant->unit->unit_name }}@endif</p>
    <h1>{{ __('Which month are you paying?') }}</h1>
    <p class="sp-lead">{{ __('Hi :name, you have :count unpaid invoices. Pick the one you want to pay now.', ['name' => optional($tenant->user)->first_name, 'count' => $invoices->count()]) }}</p>

    @foreach ($invoices as $inv)
      @php
        $overdue = \Carbon\Carbon::parse($inv->due_date)->lt(today());
        $types = $inv->invoiceItems->map(fn ($i) => optional($i->invoiceType)->name)->filter()->unique()->implode(', ');
      @endphp
      <div class="sp-row">
        <div>
          <p class="sp-row__month">{{ $inv->month }}
            @if ($overdue)<span class="sp-tag sp-tag--late">{{ __('Overdue') }}</span>@else<span class="sp-tag sp-tag--due">{{ __('Due :date', ['date' => \Carbon\Carbon::parse($inv->due_date)->format('j M')]) }}</span>@endif
          </p>
          {{-- The month label carries no year and can repeat (rent + water both "September"), so the
               type and the full due date are what tell two rows apart. --}}
          <p class="sp-row__meta">{{ $types ?: __('Invoice') }} · {{ __('due :date', ['date' => \Carbon\Carbon::parse($inv->due_date)->format('j M Y')]) }} · #{{ $inv->invoice_no }}</p>
        </div>
        <a class="sp-pay" href="{{ route('scan.pay.pick', ['token' => $token, 'invoice' => $inv->id]) }}">
          {{ __('Pay :month · KES :amount', ['month' => $inv->month, 'amount' => number_format($inv->amount, fmod((float) $inv->amount, 1) == 0 ? 0 : 2)]) }}
        </a>
      </div>
    @endforeach

    <p class="sp-note">{{ __('You’ll see the full invoice before any M-Pesa prompt. Pay the others the same way afterwards.') }}</p>
    <a class="sp-forget" href="{{ route('pay-card.forget') }}">{{ __('Not you? Forget this phone') }}</a>
  </div>
</div>
</div>
@endsection
