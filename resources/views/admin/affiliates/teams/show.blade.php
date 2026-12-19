@extends('admin.layouts.app')
@section('content')
@php $cp = fn ($v) => 'KSh ' . number_format((float) $v, 2); @endphp
<div class="main-content">
  <div class="page-content">
    <div class="container-fluid">
      <div class="page-content-wrapper p-30 radius-20" style="background:#f6f7f9;">
        @include('admin.affiliates.teams._style')

        <a class="atm-back" href="{{ route('admin.affiliates.teams.index') }}">‹ {{ __('All teams') }}</a>
        <div class="atm-head">
          <div>
            <h1>{{ __('Team of :n', ['n' => $lead->name]) }}</h1>
            <p>{{ $lead->email }}@if ($lead->recruiter) · {{ __('they are themselves on :n\'s team', ['n' => $lead->recruiter]) }}@endif</p>
          </div>
          <span class="atm-status {{ $lead->unlocked ? 'is-on' : '' }}">{{ $lead->unlocked ? __('Unlocked') : __('Paused: below :n paying owner(s)', ['n' => $min]) }}</span>
        </div>

        @if (count($lead->flags))
          <div class="atm-note" style="background:#FDECEA;border-color:#f0b8b0;color:#B42318;">⚠ {{ implode(' ', $lead->flags) }}</div>
        @endif

        <div class="atm-kpis">
          <div class="atm-kpi"><span>{{ __('Own paying owners') }}</span><b>{{ $lead->paying }}</b><small>{{ __('needed to unlock and keep earning: :n', ['n' => $min]) }}</small></div>
          <div class="atm-kpi"><span>{{ __('Own sales commission (all time)') }}</span><b>{{ $cp($lead->own_sales) }}</b><small>{{ __('from their own owners') }}</small></div>
          <div class="atm-kpi atm-kpi--key"><span>{{ __('Team earnings') }}</span><b>{{ $cp($lead->earnings['this_month']) }}</b><small>{{ __('this month · :a all time', ['a' => $cp($lead->earnings['lifetime'])]) }}</small></div>
        </div>

        <div class="atm-card">
          <div class="atm-card__head">{{ __('Partners (:n)', ['n' => $partners->count()]) }}</div>
          <table class="atm-table">
            <thead><tr>
              <th>{{ __('Partner') }}</th><th>{{ __('Joined') }}</th><th>{{ __('Academy') }}</th><th>{{ __('Paying owners') }}</th>
              <th class="r">{{ __('Own sales commission') }}</th><th class="r">{{ __('Earned the lead') }}</th><th>{{ __('Checks') }}</th>
            </tr></thead>
            <tbody>
              @foreach ($partners as $p)
                <tr>
                  <td><div class="atm-name">{{ $p->name }}</div><div class="atm-meta">{{ $p->email }}</div></td>
                  <td>{{ optional($p->joined)->format('j M Y') }}</td>
                  <td>{!! $p->certified ? '<span class="atm-pill is-ok">' . e(__('Certified')) . '</span>' : '<span class="atm-pill is-off">' . e(__('In progress')) . '</span>' !!}</td>
                  <td>{{ $p->paying }}</td>
                  <td class="r">{{ $cp($p->own_sales) }}</td>
                  <td class="r">{{ $cp($p->earned_lead) }}</td>
                  <td>
                    @if (count($p->flags))
                      <span class="atm-flag">⚠ {{ __('Payout to check') }}</span>
                      <div class="atm-flagtext">{{ implode(' ', $p->flags) }}</div>
                    @else<span class="atm-meta">—</span>@endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>

        <div class="atm-card">
          <div class="atm-card__head">{{ __('Team earnings by line') }}</div>
          <table class="atm-table">
            <thead><tr><th>{{ __('Line') }}</th><th class="r">{{ __('This month') }}</th><th class="r">{{ __('All time') }}</th></tr></thead>
            <tbody>
              @foreach ($byLine as $l)
                <tr class="{{ $l['lifetime'] != 0 ? '' : 'is-zero' }}"><td>{{ $l['label'] }}</td><td class="r">{{ $cp($l['this_month']) }}</td><td class="r">{{ $cp($l['lifetime']) }}</td></tr>
              @endforeach
              <tr class="is-total"><td>{{ __('Total') }}</td><td class="r">{{ $cp($lead->earnings['this_month']) }}</td><td class="r">{{ $cp($lead->earnings['lifetime']) }}</td></tr>
            </tbody>
          </table>
        </div>
        <p class="atm-foot">{{ __('Each partner keeps their full commission; the lead\'s team earnings are paid by Centresidence on top. Flagged payouts are never blocked automatically: review them on Accounts & Withdrawals.') }}</p>
      </div>
    </div>
  </div>
</div>
@endsection
