@extends('admin.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container-fluid">
                    @include('admin.wallet.partials.header', ['active' => 'affiliates', 'sub' => __('Affiliate balances, commissions and payout requests')])

                    {{-- ── KPI Strip ── --}}
                    <div class="cm-kpi-grid">
                        <div class="cm-kpi cm-kpi--blue">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--blue"><svg width="20" height="20" viewBox="0 0 24 24" fill="none"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                                <span class="cm-kpi__label">{{ __('Total Commission Earned') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totals['earned'], 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Across all affiliates') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--blue"></div>
                        </div>
                        <div class="cm-kpi cm-kpi--amber">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--amber"><svg width="20" height="20" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/><polyline points="12 6 12 12 16 14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></div>
                                <span class="cm-kpi__label">{{ __('Pending Requests') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($pendingAmount, 2) }}</p>
                            <p class="cm-kpi__sub">{{ __(':n awaiting approval', ['n' => $pendingCount]) }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--amber"></div>
                        </div>
                        <div class="cm-kpi cm-kpi--green">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none"><rect x="1" y="4" width="22" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><line x1="1" y1="10" x2="23" y2="10" stroke="currentColor" stroke-width="1.8"/></svg></div>
                                <span class="cm-kpi__label">{{ __('Affiliate Wallet Total') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totals['balance'], 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Available for affiliates to withdraw') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--green"></div>
                        </div>
                        <div class="cm-kpi cm-kpi--purple">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12l7 7 7-7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                                <span class="cm-kpi__label">{{ __('Total Withdrawn') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totals['withdrawn'], 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Paid out to affiliates') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--purple"></div>
                        </div>
                    </div>

                    @include('admin.wallet.partials.accounts-panel', [
                        'title'       => __('Affiliate balances'),
                        'accounts'    => $accounts,
                        'search'      => $accountSearch,
                        'action'      => route('admin.affiliate.withdrawals'),
                        'placeholder' => __('Find an affiliate by name, email, phone or code'),
                        'avatar'      => 'cm-avatar--purple',
                        'drawer'      => fn ($a) => route('admin.affiliate.earnings', $a->id),
                        'columns'     => [
                            __('Balance')   => fn ($a) => $a->balance,
                            __('Earned')    => fn ($a) => $a->earned,
                            __('Withdrawn') => fn ($a) => $a->withdrawn,
                        ],
                    ])

                    {{-- ── Withdrawals Table ── --}}
                    <div class="cm-panel">
                        <div class="cm-panel__head">
                            <div class="cm-panel__icon cm-panel__icon--amber">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/><polyline points="12 6 12 12 16 14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                            </div>
                            <h4 class="cm-panel__title">{{ __('Withdrawal Requests') }}</h4>
                            <div class="cm-filters" style="flex-wrap:wrap;gap:8px;">
                                @if($pendingCount)
                                <span class="aw-count-badge">{{ $pendingCount }} {{ __('pending') }}</span>
                                @endif
                                @include('admin.partials.payout-mode-toggle')
                                <div class="aw-filter__wrap">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    <select id="statusFilter" class="aw-filter__select">
                                        <option value="">{{ __('All Statuses') }}</option>
                                        <option value="0">{{ __('Pending') }}</option>
                                        <option value="3">{{ __('Processing') }}</option>
                                        <option value="1">{{ __('Approved') }}</option>
                                        <option value="4">{{ __('Failed') }}</option>
                                        <option value="2">{{ __('Rejected') }}</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="aw-table" id="awTable">
                                <thead>
                                    <tr>
                                        <th>{{ __('Affiliate') }}</th>
                                        <th>{{ __('Amount') }}</th>
                                        <th>{{ __('Phone') }}</th>
                                        <th>{{ __('Method') }}</th>
                                        <th>{{ __('Requested') }}</th>
                                        <th>{{ __('Status') }}</th>
                                        <th>{{ __('Notes') }}</th>
                                        <th>{{ __('Actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($withdrawals as $wd)
                                    <tr data-status="{{ $wd->status }}">
                                        <td>
                                            <div class="aw-owner-cell">
                                                <div class="aw-avatar">{{ strtoupper(substr($wd->affiliate->user->name ?? 'A', 0, 1)) }}</div>
                                                <div>
                                                    @if ($wd->affiliate)
                                                    <button type="button" class="wa-name" data-drawer="{{ route('admin.affiliate.earnings', $wd->affiliate_id) }}" data-name="{{ $wd->affiliate->user->name ?? '—' }}">{{ $wd->affiliate->user->name ?? '—' }}</button>
                                                    @else
                                                    {{-- Orphaned by the pre-2026-12-19 hard-delete Archive: nothing to open. --}}
                                                    <span class="cm-owner-name">—</span>
                                                    @endif
                                                    <div class="aw-owner-email">{{ $wd->affiliate->user->email ?? '' }}</div>
                                                </div>
                                            </div>
                                        </td>
                                        <td><span class="aw-amount-badge">KSh {{ number_format($wd->amount, 2) }}</span></td>
                                        <td class="aw-muted">
                                            {{ $wd->phone ?? '—' }}
                                            @if (!empty($teamFlags[$wd->id]))
                                                {{-- Team program self-recruit signal — review before paying, never auto-blocked. --}}
                                                <div class="aw-team-flag" title="{{ $teamFlags[$wd->id] }}">⚠ {{ __('Team payout number') }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if(in_array($wd->status, [AFFILIATE_WITHDRAWAL_APPROVED, AFFILIATE_WITHDRAWAL_PROCESSING, AFFILIATE_WITHDRAWAL_FAILED]))
                                                @if($wd->settlement_method === 'manual')
                                                    <span class="aw-method-badge aw-method-badge--manual">{{ __('Manual') }}</span>
                                                @else
                                                    <span class="aw-method-badge aw-method-badge--b2c">
                                                        <img src="{{ asset('assets/images/gateway-icon/mpesa.jpg') }}" alt="" style="width:14px;height:14px;border-radius:3px;object-fit:cover;">
                                                        {{ __('M-Pesa B2C') }}
                                                    </span>
                                                @endif
                                            @else
                                                {{-- Settlement method only exists once a payout has been initiated. --}}
                                                <span class="aw-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="aw-date">{{ $wd->created_at->diffForHumans() }}</td>
                                        <td>
                                            @if($wd->status == AFFILIATE_WITHDRAWAL_PENDING)
                                                <span class="aw-status-badge aw-status-badge--pending">{{ __('Pending') }}</span>
                                            @elseif($wd->status == AFFILIATE_WITHDRAWAL_PROCESSING)
                                                <span class="aw-status-badge aw-status-badge--processing">{{ __('Processing') }}</span>
                                            @elseif($wd->status == AFFILIATE_WITHDRAWAL_APPROVED)
                                                <span class="aw-status-badge aw-status-badge--approved">{{ __('Approved') }}</span>
                                            @elseif($wd->status == AFFILIATE_WITHDRAWAL_FAILED)
                                                <span class="aw-status-badge aw-status-badge--failed">{{ __('Failed') }}</span>
                                            @else
                                                <span class="aw-status-badge aw-status-badge--rejected">{{ __('Rejected') }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if($wd->notes)
                                            <span class="aw-notes-cell" title="{{ $wd->notes }}">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                {{ Str::limit($wd->notes, 30) }}
                                            </span>
                                            @else
                                            <span class="aw-muted">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if($wd->status == AFFILIATE_WITHDRAWAL_PENDING)
                                            <div class="aw-action-group">
                                                <button class="aw-btn aw-btn--approve"
                                                        data-id="{{ $wd->id }}"
                                                        data-name="{{ $wd->affiliate->user->name ?? 'Affiliate' }}"
                                                        data-amount="{{ number_format($wd->amount, 2) }}"
                                                        data-phone="{{ $wd->phone ?? '' }}"
                                                        data-team-flag="{{ $teamFlags[$wd->id] ?? '' }}">
                                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                    {{ $payoutMode === 'auto_b2c' ? __('Approve') : __('Mark paid') }}
                                                </button>
                                                <button class="aw-btn aw-btn--reject"
                                                        data-id="{{ $wd->id }}"
                                                        data-name="{{ $wd->affiliate->user->name ?? 'Affiliate' }}"
                                                        data-amount="{{ number_format($wd->amount, 2) }}">
                                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                                                    {{ __('Reject') }}
                                                </button>
                                            </div>
                                            @else
                                            <span class="aw-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="8" class="aw-empty">
                                            <div class="aw-empty__icon">
                                                <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.5"/><line x1="8" y1="12" x2="16" y2="12" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                                            </div>
                                            <p>{{ __('No withdrawal requests found.') }}</p>
                                        </td>
                                    </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @if($withdrawals->hasPages())
                        <div class="aw-pagination">{{ $withdrawals->links() }}</div>
                        @endif
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>

@include('admin.wallet.partials.account-drawer', ['avatar' => 'cm-avatar--purple'])

{{-- ── Approve Modal ── --}}
<div id="approveModal" class="apv-overlay" data-state="closed" aria-modal="true" role="dialog">
    <div class="apv-box">
        <div class="apv-box__head">
            <div class="apv-box__icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12l7 7 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </div>
            <div>
                <p class="apv-box__eyebrow">{{ __('Affiliate Payout') }}</p>
                <h5 class="apv-box__title">{{ __('Approve Withdrawal') }}</h5>
            </div>
            <button type="button" class="apv-box__close" id="closeApproveModal">&times;</button>
        </div>
        <div class="apv-box__body">
            <div class="apv-summary">
                <div class="apv-summary__row">
                    <span class="apv-summary__label">{{ __('Affiliate') }}</span>
                    <span class="apv-summary__value" id="apvName">—</span>
                </div>
                <div class="apv-summary__row">
                    <span class="apv-summary__label">{{ __('Phone') }}</span>
                    <span class="apv-summary__value" id="apvPhone">—</span>
                </div>
                <div class="aw-team-flag aw-team-flag--block" id="apvTeamFlag" hidden></div>
                <div class="apv-summary__row apv-summary__row--highlight">
                    <span class="apv-summary__label">{{ __('Amount') }}</span>
                    <strong class="apv-summary__amount" id="apvAmount">—</strong>
                </div>
            </div>

            {{-- Method toggle — only in automated mode; manual mode forces the manual leg (B2C hidden
                 so the slow/unreliable B2C can't be triggered). The global toggle governs the mode. --}}
            @if($payoutMode === 'auto_b2c')
            <div class="apv-method-row">
                <span class="apv-method-label">{{ __('Settlement Method') }}</span>
                <div class="apv-method-toggle">
                    <button type="button" class="apv-method-btn apv-method-btn--active" id="methodB2c">
                        <img src="{{ asset('assets/images/gateway-icon/mpesa.jpg') }}" alt="" style="width:16px;height:16px;border-radius:3px;object-fit:cover;">
                        {{ __('M-Pesa B2C') }}
                    </button>
                    <button type="button" class="apv-method-btn" id="methodManual">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M9 11l3 3L22 4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('Manual') }}
                    </button>
                </div>
            </div>
            @else
            <p style="font-size:12px;color:#6b7280;margin:0 0 12px;">{{ __('Confirm you have already sent this amount by M-Pesa. This records it as paid — it does not send any money.') }}</p>
            @endif

            {{-- B2C warning (shown only when the B2C method is active) --}}
            <div id="b2cWarning" class="apv-warning">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;margin-top:1px"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><line x1="12" y1="9" x2="12" y2="13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><line x1="12" y1="17" x2="12.01" y2="17" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <span>{{ __('This will trigger an M-Pesa B2C transfer. This action cannot be reversed once sent.') }}</span>
            </div>

            {{-- Notes (required for manual, optional label changes) --}}
            <div class="apv-field">
                <label class="apv-field__label" id="notesLabel">{{ __('Settlement Notes') }} <span class="apv-required">*</span></label>
                <textarea id="apvNotes" class="apv-field__textarea" rows="3"
                          placeholder="{{ __('e.g. Paid via bank transfer ref #12345…') }}"></textarea>
                <p class="apv-field__hint" id="notesHint">{{ __('Required — document how the payment was made.') }}</p>
            </div>

            <div class="apv-box__footer">
                <button type="button" class="apv-btn apv-btn--cancel" id="cancelApproveModal">{{ __('Cancel') }}</button>
                <button type="button" class="apv-btn apv-btn--confirm" id="confirmApproveBtn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    {{ __('Confirm & Send') }}
                </button>
            </div>
        </div>
    </div>
</div>

{{-- ── Reject Modal (NEW) ── --}}
<div id="rejectModal" class="apv-overlay" data-state="closed" aria-modal="true" role="dialog">
    <div class="apv-box">
        <div class="apv-box__head">
            <div class="apv-box__icon apv-box__icon--reject">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </div>
            <div>
                <p class="apv-box__eyebrow">{{ __('Reject Request') }}</p>
                <h5 class="apv-box__title">{{ __('Reject Withdrawal') }}</h5>
            </div>
            <button type="button" class="apv-box__close" id="closeRejectModal">&times;</button>
        </div>
        <div class="apv-box__body">
            <div class="apv-summary">
                <div class="apv-summary__row">
                    <span class="apv-summary__label">{{ __('Affiliate') }}</span>
                    <span class="apv-summary__value" id="rjName">—</span>
                </div>
                <div class="apv-summary__row apv-summary__row--highlight">
                    <span class="apv-summary__label">{{ __('Amount') }}</span>
                    <strong class="apv-summary__amount" id="rjAmount">—</strong>
                </div>
            </div>

            <div class="apv-warning">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;margin-top:1px"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><line x1="12" y1="9" x2="12" y2="13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><line x1="12" y1="17" x2="12.01" y2="17" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <span>{{ __('The funds will be returned to the affiliate\'s available balance. This action cannot be reversed.') }}</span>
            </div>

            <div class="apv-field">
                <label class="apv-field__label">{{ __('Reason for Rejection') }} <span class="apv-required">*</span></label>
                <textarea id="rjNotes" class="apv-field__textarea" rows="3"
                          placeholder="{{ __('e.g. Invalid phone number, KYC not complete, duplicate request…') }}"></textarea>
                <p class="apv-field__hint">{{ __('The affiliate will see this reason. Be clear and helpful.') }}</p>
            </div>

            <div class="apv-box__footer">
                <button type="button" class="apv-btn apv-btn--cancel" id="cancelRejectModal">{{ __('Cancel') }}</button>
                <button type="button" class="apv-btn apv-btn--reject" id="confirmRejectBtn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                    {{ __('Confirm Rejection') }}
                </button>
            </div>
        </div>
    </div>
</div>

@endsection

@push('style')
@include('admin.wallet.partials.styles')
<style>




.aw-pending-dot{flex-shrink:0}

/* ── Panel / Table ── */
.aw-count-badge{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;background:var(--amber);color:var(--white);font-size:11px;font-weight:700;border-radius:20px;padding:0 8px;white-space:nowrap}
.aw-filter__wrap{display:flex;align-items:center;gap:6px;border:0.5px solid var(--gray-200);border-radius:7px;padding:5px 10px;background:var(--white);color:var(--gray-500)}
.aw-filter__wrap:focus-within{border-color:var(--blue);box-shadow:0 0 0 3px rgba(24,95,165,.08)}
.aw-filter__select{border:none;outline:none;background:transparent;font-size:12px;color:var(--gray-700);cursor:pointer;padding:0}

.table-responsive{overflow-x:auto;-webkit-overflow-scrolling:touch}
.aw-table{width:100%;border-collapse:collapse;min-width:800px}
.aw-table thead th{padding:.65rem 1rem;font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-500);background:var(--gray-50);border-bottom:0.5px solid var(--gray-200);text-align:left;white-space:nowrap}
.aw-table tbody td{padding:.8rem 1rem;font-size:13px;color:var(--gray-700);border-bottom:0.5px solid var(--gray-100);vertical-align:middle}
.aw-table tbody tr:last-child td{border-bottom:none}
.aw-table tbody tr:nth-child(even) td{background:var(--gray-50)}
.aw-table tbody tr:hover td{background:var(--gray-100)}
.aw-owner-cell{display:flex;align-items:center;gap:9px}
.aw-avatar{width:30px;height:30px;border-radius:8px;background:var(--purple);color:var(--white);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0}
.aw-owner-name{font-size:13px;font-weight:500;color:var(--gray-900)}.aw-owner-email{font-size:11px;color:var(--gray-400)}
.aw-amount-badge{display:inline-flex;padding:3px 10px;border-radius:99px;font-size:12px;font-weight:700;background:var(--blue-light);color:var(--blue);border:0.5px solid var(--blue-border);white-space:nowrap}
.aw-muted{color:var(--gray-500);font-size:12px}.aw-date{color:var(--gray-500);white-space:nowrap;font-size:12px}
.aw-method-badge{display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:500;white-space:nowrap}
.aw-method-badge--b2c{background:var(--green-light);color:var(--green-dark)}
.aw-method-badge--manual{background:var(--amber-light);color:var(--amber);border:0.5px solid var(--amber-border)}
.aw-status-badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:500;white-space:nowrap}
.aw-status-badge--pending{background:var(--amber-light);color:var(--amber);border:0.5px solid var(--amber-border)}
.aw-status-badge--processing{background:var(--blue-light);color:var(--blue);border:0.5px solid var(--blue-border)}
.aw-status-badge--approved{background:var(--green-light);color:var(--green-dark)}
.aw-status-badge--failed{background:var(--red-light);color:var(--red);border:0.5px solid var(--red-border,transparent)}
.aw-status-badge--rejected{background:var(--red-light);color:var(--red)}
.aw-notes-cell{display:inline-flex;align-items:center;gap:4px;font-size:11px;color:var(--gray-500);cursor:help;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.aw-action-group{display:flex;gap:6px}
.aw-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:7px;font-size:11px;font-weight:500;border:0.5px solid transparent;cursor:pointer;transition:all .13s;white-space:nowrap}
.aw-btn--approve{background:var(--green-light);color:var(--green-dark);border-color:#A7DFC9}
.aw-btn--approve:hover{background:var(--green);color:var(--white)}
.aw-btn--reject{background:var(--red-light);color:var(--red);border-color:#f5c4b8}
.aw-btn--reject:hover{background:var(--red);color:var(--white)}
.aw-empty{text-align:center;padding:2.5rem 1rem !important;color:var(--gray-400);font-size:13px}
.aw-empty__icon{display:flex;justify-content:center;margin-bottom:8px;color:var(--gray-200)}
.aw-pagination{padding:14px 20px;border-top:0.5px solid var(--gray-200);background:var(--gray-50);display:flex;justify-content:flex-end}

/* Approve/Reject modals */
.apv-overlay{position:fixed !important;top:0 !important;left:0 !important;right:0 !important;bottom:0 !important;width:100vw !important;height:100vh !important;background:rgba(17,24,39,.45) !important;backdrop-filter:blur(2px) !important;z-index:99999 !important;display:flex !important;align-items:center !important;justify-content:center !important;visibility:visible !important;opacity:1 !important}
.apv-overlay[data-state="closed"]{display:none !important;visibility:hidden !important;pointer-events:none !important;opacity:0 !important}
.apv-box{background:var(--white) !important;border-radius:14px !important;width:100% !important;max-width:460px !important;box-shadow:0 20px 50px rgba(0,0,0,.18) !important;overflow:hidden !important;position:relative !important;z-index:100000 !important}
.apv-box__head{display:flex;align-items:center;gap:12px;padding:20px 20px 12px;border-bottom:0.5px solid var(--gray-200);background:var(--gray-50)}
.apv-box__icon{width:40px;height:40px;border-radius:10px;background:var(--green-light);color:var(--green);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.apv-box__icon--reject{background:var(--red-light);color:var(--red)}
.apv-box__eyebrow{font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400);margin:0 0 2px}
.apv-box__title{font-size:15px;font-weight:600;color:var(--gray-900);margin:0}
.apv-box__close{margin-left:auto;background:var(--gray-100);border:0.5px solid var(--gray-200);font-size:18px;color:var(--gray-500);cursor:pointer;width:30px;height:30px;border-radius:7px;display:flex;align-items:center;justify-content:center;transition:all .13s}
.apv-box__close:hover{background:var(--gray-200);color:var(--gray-900)}
.apv-box__body{padding:20px}
.apv-summary{background:var(--gray-50);border:0.5px solid var(--gray-200);border-radius:10px;overflow:hidden;margin-bottom:16px}
.apv-summary__row{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:0.5px solid var(--gray-200)}
.apv-summary__row:last-child{border-bottom:none}
.apv-summary__row--highlight{background:var(--blue-light)}
.apv-summary__label{font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400)}
.apv-summary__value{font-size:13px;font-weight:500;color:var(--gray-900)}
.apv-summary__amount{font-size:16px;font-weight:700;color:var(--blue)}
.apv-method-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px}
.apv-method-label{font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400)}
.apv-method-toggle{display:flex;gap:6px}
.apv-method-btn{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:7px;font-size:12px;font-weight:500;border:0.5px solid var(--gray-200);background:var(--white);color:var(--gray-500);cursor:pointer;transition:all .13s}
.apv-method-btn--active{background:var(--blue-light);color:var(--blue);border-color:var(--blue-border)}
.apv-warning{display:flex;align-items:flex-start;gap:8px;background:var(--amber-light);border:0.5px solid var(--amber-border);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--amber);margin-bottom:14px}
.apv-field{margin-bottom:16px}
.apv-field__label{display:block;font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400);margin-bottom:6px}
.apv-required{color:var(--red)}
.apv-field__textarea{width:100%;padding:9px 12px;font-size:13px;border:0.5px solid var(--gray-200);border-radius:7px;color:var(--gray-900);outline:none;resize:vertical;box-sizing:border-box;transition:border-color .15s}
.apv-field__textarea:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(24,95,165,.1)}
.apv-field__hint{font-size:11px;color:var(--gray-400);margin:4px 0 0}
.apv-box__footer{display:flex;gap:8px}
.apv-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:10px 16px;border-radius:7px;font-size:13px;font-weight:500;border:0.5px solid transparent;cursor:pointer;transition:all .13s}
.apv-btn--cancel{background:var(--gray-100);color:var(--gray-700);border-color:var(--gray-200)}
.apv-btn--cancel:hover{background:var(--gray-200)}
.apv-btn--confirm{background:var(--green);color:var(--white)}
.apv-btn--confirm:hover{background:var(--green-dark);transform:translateY(-1px)}
.apv-btn--confirm:disabled{background:#a7dfc9;cursor:not-allowed;transform:none}
.apv-btn--reject{background:var(--red);color:var(--white)}
.apv-btn--reject:hover{background:#7a2e14;transform:translateY(-1px)}
.apv-btn--reject:disabled{background:#f5c4b8;cursor:not-allowed;transform:none}


@media(max-width:600px){.apv-box{max-width:100% !important;border-radius:16px 16px 0 0 !important;margin-top:auto}}
/* Team program self-recruit signal */
.aw-team-flag{display:inline-block;margin-top:4px;font-size:11px;font-weight:700;color:#B42318;background:#FDECEA;border-radius:99px;padding:2px 8px;cursor:help}
.aw-team-flag--block{display:block;border-radius:8px;padding:8px 12px;margin:8px 0 0;font-size:12.5px;line-height:1.45;cursor:default}
.aw-team-flag--block[hidden]{display:none}
</style>
@endpush

@push('script')
<script>
(function() {
    'use strict';

    // ═══════════════════════════════════════════════════════
    // APPROVE / REJECT MODAL LOGIC
    // ═══════════════════════════════════════════════════════
    const approveModal = document.getElementById('approveModal');
    const rejectModal = document.getElementById('rejectModal');
    
    // Approve elements
    const confirmApproveBtn = document.getElementById('confirmApproveBtn');
    const cancelApproveBtn = document.getElementById('cancelApproveModal');
    const closeApproveBtn = document.getElementById('closeApproveModal');
    const notesEl = document.getElementById('apvNotes');
    const methodB2c = document.getElementById('methodB2c');
    const methodManual = document.getElementById('methodManual');
    const b2cWarning = document.getElementById('b2cWarning');
    const notesHint = document.getElementById('notesHint');
    
    // Reject elements
    const confirmRejectBtn = document.getElementById('confirmRejectBtn');
    const cancelRejectBtn = document.getElementById('cancelRejectModal');
    const closeRejectBtn = document.getElementById('closeRejectModal');
    const rjNotesEl = document.getElementById('rjNotes');
    
    // State
    const PAYOUT_MODE = @json($payoutMode);
    const DEFAULT_METHOD = PAYOUT_MODE === 'manual' ? 'manual' : 'b2c';
    let pendingUrl = null;
    let currentMethod = DEFAULT_METHOD;
    let currentId = null;
    
    // Status filter
    const statusFilter = document.getElementById('statusFilter');
    if (statusFilter) {
        statusFilter.addEventListener('change', function() {
            const val = this.value;
            document.querySelectorAll('#awTable tbody tr[data-status]').forEach(function(row) {
                row.style.display = (!val || row.dataset.status === val) ? '' : 'none';
            });
        });
    }
    
    // Modal open/close
    function openModal(modal) { 
        if (!modal) return;
        modal.removeAttribute('data-state'); 
        modal.style.setProperty('display', 'flex', 'important'); 
        document.body.style.overflow = 'hidden';
    }
    
    function closeModal(modal) {
        if (!modal) return;
        modal.setAttribute('data-state', 'closed');
        modal.style.setProperty('display', 'none', 'important');
        document.body.style.overflow = '';
    }
    
    function closeApprove() {
        closeModal(approveModal);
        if (confirmApproveBtn) {
            confirmApproveBtn.disabled = false;
            confirmApproveBtn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg> ' + @json(__('Confirm & Send'));
        }
        if (notesEl) notesEl.value = '';
        pendingUrl = null;
        currentId = null;
        setMethod(DEFAULT_METHOD);
    }
    
    function closeReject() {
        closeModal(rejectModal);
        if (confirmRejectBtn) {
            confirmRejectBtn.disabled = false;
            confirmRejectBtn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg> ' + @json(__('Confirm Rejection'));
        }
        if (rjNotesEl) rjNotesEl.value = '';
        pendingUrl = null;
        currentId = null;
    }
    
    function setMethod(method) {
        currentMethod = method;
        if (methodB2c && methodManual) {
            methodB2c.classList.toggle('apv-method-btn--active', method === 'b2c');
            methodManual.classList.toggle('apv-method-btn--active', method === 'manual');
        }
        if (b2cWarning) {
            b2cWarning.style.display = method === 'b2c' ? 'flex' : 'none';
        }
        if (notesHint) {
            notesHint.textContent = method === 'manual'
                ? @json(__('Required — document how the payment was made.'))
                : @json(__('Optional — add any notes about this transfer.'));
        }
    }
    
    function triggerApprove(id, name, amount, phone, teamFlag) {
        document.getElementById('apvName').textContent = name;
        document.getElementById('apvPhone').textContent = phone || '—';
        // Team program self-recruit signal: shown before the admin pays, never blocks.
        var tf = document.getElementById('apvTeamFlag');
        if (tf) { tf.textContent = teamFlag ? '⚠ ' + teamFlag : ''; tf.hidden = !teamFlag; }
        document.getElementById('apvAmount').textContent = 'KSh ' + amount;
        setMethod(DEFAULT_METHOD); // manual mode forces the manual leg; B2C hidden
        pendingUrl = '{{ route("admin.affiliate.withdrawal.approve", ":id") }}'.replace(':id', id);
        currentId = id;
        openModal(approveModal);
    }
    
    function triggerReject(id, name, amount) {
        document.getElementById('rjName').textContent = name;
        document.getElementById('rjAmount').textContent = 'KSh ' + amount;
        pendingUrl = '{{ route("admin.affiliate.withdrawal.reject", ":id") }}'.replace(':id', id);
        currentId = id;
        openModal(rejectModal);
    }
    
    function doPost(url, extra) {
        const fd = new FormData();
        fd.append('_token', document.querySelector('meta[name="csrf-token"]').content);
        Object.keys(extra).forEach(function(k) { 
            fd.append(k, extra[k]); 
        });
        
        return fetch(url, { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (d.success) {
                    if (typeof toastr !== 'undefined') {
                        toastr.success(d.message || @json(__('Done.')));
                    } else {
                        alert(d.message || @json(__('Done.')));
                    }
                    setTimeout(function() { location.reload(); }, 1500);
                } else {
                    if (typeof toastr !== 'undefined') {
                        toastr.error(d.error || @json(__('Failed.')));
                    } else {
                        alert(d.error || @json(__('Failed.')));
                    }
                    throw new Error(d.error || 'Failed');
                }
            });
    }
    
    // Action button listeners
    function initActionButtons() {
        document.querySelectorAll('.aw-btn--approve').forEach(function(btn) {
            btn.removeEventListener('click', handleApproveClick);
            btn.addEventListener('click', handleApproveClick);
        });
        
        document.querySelectorAll('.aw-btn--reject').forEach(function(btn) {
            btn.removeEventListener('click', handleRejectClick);
            btn.addEventListener('click', handleRejectClick);
        });
    }
    
    function handleApproveClick(e) {
        const btn = e.currentTarget;
        triggerApprove(
            btn.getAttribute('data-id'),
            btn.getAttribute('data-name'),
            btn.getAttribute('data-amount'),
            btn.getAttribute('data-phone'),
            btn.getAttribute('data-team-flag')
        );
    }
    
    function handleRejectClick(e) {
        const btn = e.currentTarget;
        triggerReject(
            btn.getAttribute('data-id'),
            btn.getAttribute('data-name'),
            btn.getAttribute('data-amount')
        );
    }
    
    // Confirm approve
    if (confirmApproveBtn) {
        confirmApproveBtn.addEventListener('click', function() {
            if (!pendingUrl) return;
            const notes = notesEl ? notesEl.value.trim() : '';
            if (currentMethod === 'manual' && !notes) {
                const msg = @json(__('Settlement notes are required for manual payouts.'));
                if (typeof toastr !== 'undefined') toastr.error(msg);
                else alert(msg);
                if (notesEl) notesEl.focus();
                return;
            }
            confirmApproveBtn.disabled = true;
            confirmApproveBtn.textContent = @json(__('Processing…'));
            
            doPost(pendingUrl, { method: currentMethod, notes: notes })
                .catch(function() {
                    confirmApproveBtn.disabled = false;
                    confirmApproveBtn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg> ' + @json(__('Confirm & Send'));
                });
        });
    }
    
    // Confirm reject
    if (confirmRejectBtn) {
        confirmRejectBtn.addEventListener('click', function() {
            if (!pendingUrl) return;
            const notes = rjNotesEl ? rjNotesEl.value.trim() : '';
            if (!notes) {
                const msg = @json(__('Please provide a reason for rejection.'));
                if (typeof toastr !== 'undefined') toastr.error(msg);
                else alert(msg);
                if (rjNotesEl) rjNotesEl.focus();
                return;
            }
            confirmRejectBtn.disabled = true;
            confirmRejectBtn.textContent = @json(__('Processing…'));
            
            doPost(pendingUrl, { notes: notes })
                .catch(function() {
                    confirmRejectBtn.disabled = false;
                    confirmRejectBtn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg> ' + @json(__('Confirm Rejection'));
                });
        });
    }
    
    // Modal close buttons
    if (cancelApproveBtn) cancelApproveBtn.addEventListener('click', closeApprove);
    if (closeApproveBtn) closeApproveBtn.addEventListener('click', closeApprove);
    if (cancelRejectBtn) cancelRejectBtn.addEventListener('click', closeReject);
    if (closeRejectBtn) closeRejectBtn.addEventListener('click', closeReject);
    
    if (approveModal) {
        approveModal.addEventListener('click', function(e) { 
            if (e.target === approveModal) closeApprove(); 
        });
    }
    if (rejectModal) {
        rejectModal.addEventListener('click', function(e) { 
            if (e.target === rejectModal) closeReject(); 
        });
    }
    
    document.addEventListener('keydown', function(e) { 
        if (e.key === 'Escape') { 
            closeApprove(); 
            closeReject(); 
        } 
    });
    
    // Method toggle
    if (methodB2c) methodB2c.addEventListener('click', function() { setMethod('b2c'); });
    if (methodManual) methodManual.addEventListener('click', function() { setMethod('manual'); });
    
    // Initialize
    function init() {
        closeApprove();
        closeReject();
        initActionButtons();
        setMethod('b2c');
    }
    
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
    
})();
</script>
@endpush