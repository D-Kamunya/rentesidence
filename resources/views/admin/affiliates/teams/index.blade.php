@extends('admin.layouts.app')
@section('content')
@php $cp = fn ($v) => 'KSh ' . number_format((float) $v, 2); @endphp
<div class="main-content">
  <div class="page-content">
    <div class="container-fluid">
      <div class="page-content-wrapper p-30 radius-20" style="background:#f6f7f9;">
        @include('admin.affiliates.teams._style')

        <div class="atm-head">
          <div>
            <h1>{{ __('Affiliate teams') }}</h1>
            <p>{{ __('How the team program is doing: whether the partners team leads bring on are landing owners, what the program costs, and any payouts that need a closer look. Read-only.') }}</p>
          </div>
          <span class="atm-status {{ $summary['enabled'] ? 'is-on' : '' }}">
            {{ $summary['enabled'] ? __('Program on') : __('Program off') }}
            · {{ rtrim(rtrim(number_format($summary['rate'], 2), '0'), '.') }}% · {{ __('unlocks at :n paying owner(s)', ['n' => $summary['min']]) }}
          </span>
        </div>
        @unless ($summary['enabled'])
          <div class="atm-note">{{ __('The program is switched off (Admin → Settings → Affiliate Settings), so no new team earnings are being paid and team links do not attribute. Existing teams are shown for reference.') }}</div>
        @endunless

        <div class="atm-kpis">
          <div class="atm-kpi"><span>{{ __('Team leads') }}</span><b>{{ $summary['leads'] }}</b><small>{{ __('affiliates with at least one partner') }}</small></div>
          <div class="atm-kpi"><span>{{ __('Partners') }}</span><b>{{ $summary['partners'] }}</b><small>{{ __(':n joined this month', ['n' => $summary['joined_this_month']]) }}</small></div>
          <div class="atm-kpi atm-kpi--key"><span>{{ __('Partners landing owners') }}</span>
            <b>{{ $summary['producing_partners'] }}@if ($summary['partners'] > 0)<em> / {{ $summary['partners'] }} · {{ round($summary['producing_partners'] / $summary['partners'] * 100) }}%</em>@endif</b>
            <small>{{ __('have at least one paying owner: the main sign the program works') }}</small></div>
          <div class="atm-kpi"><span>{{ __('Team earnings this month') }}</span><b>{{ $cp($summary['team_this_month']) }}</b><small>{{ __(':a all time (paid by us)', ['a' => $cp($summary['team_lifetime'])]) }}</small></div>
          <div class="atm-kpi"><span>{{ __('Program cost this month') }}</span>
            <b>{{ $summary['cost_share'] === null ? '—' : $summary['cost_share'] . '%' }}</b>
            <small>{{ __('team earnings as a share of all affiliate commissions (stays at or below :r%)', ['r' => rtrim(rtrim(number_format($summary['rate'], 2), '0'), '.')]) }}</small></div>
          <div class="atm-kpi {{ $summary['flags'] ? 'atm-kpi--warn' : '' }}"><span>{{ __('Payouts to check') }}</span><b>{{ $summary['flags'] }}</b><small>{{ __('pending withdrawals to a number tied to the same team') }}</small></div>
        </div>

        <div class="atm-card">
          <table class="atm-table">
            <thead><tr>
              <th>{{ __('Team lead') }}</th><th>{{ __('Own paying owners') }}</th><th>{{ __('Partners') }}</th>
              <th class="r">{{ __('Team earnings this month') }}</th><th class="r">{{ __('All time') }}</th><th>{{ __('Checks') }}</th><th></th>
            </tr></thead>
            <tbody>
              @forelse ($leads as $l)
                <tr>
                  <td><div class="atm-name">{{ $l->name }}</div><div class="atm-meta">{{ $l->email }}</div></td>
                  <td>{{ $l->paying }} <span class="atm-pill {{ $l->unlocked ? 'is-ok' : 'is-off' }}">{{ $l->unlocked ? __('Unlocked') : __('Paused') }}</span></td>
                  <td>{{ $l->partners }} <div class="atm-meta">{{ __(':n of them landing owners', ['n' => $l->producing]) }}</div></td>
                  <td class="r">{{ $cp($l->this_month) }}</td>
                  <td class="r">{{ $cp($l->lifetime) }}</td>
                  <td>@if ($l->flags)<span class="atm-flag">⚠ {{ trans_choice('{1} 1 payout to check|[2,*] :count payouts to check', $l->flags, ['count' => $l->flags]) }}</span>@else<span class="atm-meta">—</span>@endif</td>
                  <td class="r"><a class="atm-btn" href="{{ route('admin.affiliates.teams.show', $l->id) }}">{{ __('View team') }}</a></td>
                </tr>
              @empty
                <tr><td colspan="7" class="atm-empty">{{ __('No teams yet. Once affiliates with paying owners share their team link, their teams appear here.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <p class="atm-foot">{{ __('"Paused" means the lead currently has fewer paying owners than the unlock level, so they earn nothing on their team until they do. Flagged payouts are never blocked automatically: review them on Accounts & Withdrawals.') }}</p>
      </div>
    </div>
  </div>
</div>
@endsection
