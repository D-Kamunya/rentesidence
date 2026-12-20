@extends('admin.layouts.app')

@section('content')

<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container-fluid">

                    @include('admin.wallet.partials.header', ['active' => 'owners', 'sub' => __('Owner balances, payout requests and every wallet transaction')])

                    {{-- ── KPI Strip ── --}}
                    <div class="cm-kpi-grid">

                        <div class="cm-kpi cm-kpi--blue">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--blue">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <span class="cm-kpi__label">{{ __('Total GMV') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totalGmv, 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('All transactions') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--blue"></div>
                        </div>

                        <div class="cm-kpi cm-kpi--amber">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--amber">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/><path d="M15 9H9.5a2.5 2.5 0 000 5h5a2.5 2.5 0 010 5H8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                </div>
                                <span class="cm-kpi__label">{{ __('Platform Commission') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totalCommission, 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Earned across all owners') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--amber"></div>
                        </div>

                        <div class="cm-kpi cm-kpi--green">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--green">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="9" cy="7" r="4" stroke="currentColor" stroke-width="1.8"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                </div>
                                <span class="cm-kpi__label">{{ __('Owner Wallet Total') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totalOwnerBalance, 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Pending payout to owners') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--green"></div>
                        </div>

                        <div class="cm-kpi cm-kpi--purple">
                            <div class="cm-kpi__top">
                                <div class="cm-kpi__icon cm-kpi__icon--purple">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12l7 7 7-7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <span class="cm-kpi__label">{{ __('Total Withdrawn') }}</span>
                            </div>
                            <p class="cm-kpi__value">KSh {{ number_format($totalWithdrawn, 2) }}</p>
                            <p class="cm-kpi__sub">{{ __('Paid out to owners') }}</p>
                            <div class="cm-kpi__bar cm-kpi__bar--purple"></div>
                        </div>

                    </div>

                    @include('admin.wallet.partials.accounts-panel', [
                        'title'       => __('Owner balances'),
                        'accounts'    => $accounts,
                        'search'      => $accountSearch,
                        'action'      => route('admin.wallet.commissions'),
                        'placeholder' => __('Find an owner by name, email or phone'),
                        'drawer'      => fn ($w) => route('admin.wallet.owner.summary', $w->id),
                        'columns'     => [
                            __('Balance')    => fn ($w) => $w->balance,
                            __('Earned')     => fn ($w) => $w->earned,
                            __('Commission') => fn ($w) => $w->commission,
                            __('Withdrawn')  => fn ($w) => $w->withdrawn,
                        ],
                    ])

                        {{-- Pending withdrawals --}}
                        <div class="cm-panel">
                            <div class="cm-panel__head">
                                <div class="cm-panel__icon cm-panel__icon--amber">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/><polyline points="12 6 12 12 16 14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                </div>
                                <h4 class="cm-panel__title">{{ __('Pending Withdrawals') }}</h4>
                                @if($pendingWithdrawals->count())
                                <span class="cm-count-badge">{{ $pendingWithdrawals->count() }}</span>
                                @endif
                                @include('admin.partials.payout-mode-toggle')
                            </div>
                            <div class="table-responsive">
                                <table class="cm-table">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Owner') }}</th>
                                            <th>{{ __('Amount') }}</th>
                                            <th>{{ __('Phone') }}</th>
                                            <th>{{ __('Requested') }}</th>
                                            <th>{{ __('Actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($pendingWithdrawals as $wd)
                                        <tr>
                                            <td>
                                                <div class="cm-owner-cell">
                                                    <div class="cm-avatar cm-avatar--amber">{{ strtoupper(substr($wd->wallet->user->name ?? 'O', 0, 1)) }}</div>
                                                    <button type="button" class="wa-name" data-drawer="{{ route('admin.wallet.owner.summary', $wd->owner_wallet_id) }}" data-name="{{ $wd->wallet->user->name ?? '—' }}">{{ $wd->wallet->user->name ?? '—' }}</button>
                                                </div>
                                            </td>
                                            <td><span class="cm-badge cm-badge--amber">KSh {{ number_format($wd->amount, 2) }}</span></td>
                                            <td class="cm-muted">{{ $wd->phone }}</td>
                                            <td class="cm-date">{{ $wd->created_at->diffForHumans() }}</td>
                                            <td>
                                                <div class="cm-action-group">
                                                    @if($payoutMode === 'auto_b2c')
                                                    <button class="cm-btn cm-btn--approve"
                                                            onclick="triggerApprove({{ $wd->id }}, {{ \Illuminate\Support\Js::from($wd->wallet->user->name ?? 'Owner') }}, {{ \Illuminate\Support\Js::from(number_format($wd->amount, 2)) }}, {{ \Illuminate\Support\Js::from($wd->phone) }})">
                                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                        {{ __('Approve') }}
                                                    </button>
                                                    @else
                                                    <button class="cm-btn cm-btn--approve"
                                                            onclick="triggerMarkPaid({{ $wd->id }}, {{ \Illuminate\Support\Js::from($wd->wallet->user->name ?? 'Owner') }}, {{ \Illuminate\Support\Js::from(number_format($wd->amount, 2)) }}, {{ \Illuminate\Support\Js::from($wd->phone) }})">
                                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                        {{ __('Mark paid') }}
                                                    </button>
                                                    @endif
                                                    <button class="cm-btn cm-btn--reject" onclick="rejectWithdrawal({{ $wd->id }})">
                                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"><line x1="18" y1="6" x2="6" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><line x1="6" y1="6" x2="18" y2="18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                                                        {{ __('Reject') }}
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                        @empty
                                        <tr>
                                            <td colspan="5" class="cm-empty">
                                                <p>{{ __('No pending withdrawals.') }}</p>
                                            </td>
                                        </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>


                    {{-- ── All Transactions ── --}}
                    <div class="cm-panel">
                        <div class="cm-panel__head">
                            <div class="cm-panel__icon cm-panel__icon--green">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h4 class="cm-panel__title">{{ __('All Transactions') }}</h4>

                            {{-- Filters --}}
                            <div class="cm-filters">
                                <div class="cm-filter">
                                    <label class="cm-filter__label">{{ __('Type') }}</label>
                                    <div class="cm-filter__wrap">
                                        <select id="adminTypeFilter" class="cm-filter__select">
                                            <option value="">{{ __('All Types') }}</option>
                                            <option value="credit">{{ __('Credit') }}</option>
                                            <option value="debit">{{ __('Debit') }}</option>
                                            <option value="withdrawal">{{ __('Withdrawal') }}</option>
                                            <option value="refund">{{ __('Refund') }}</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="cm-filter">
                                    <label class="cm-filter__label">{{ __('Source') }}</label>
                                    <div class="cm-filter__wrap">
                                        <select id="adminSourceFilter" class="cm-filter__select">
                                            <option value="">{{ __('All Sources') }}</option>
                                            <option value="marketplace">{{ __('Marketplace') }}</option>
                                            <option value="rent">{{ __('Rent') }}</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="cm-table" id="adminTxnTable">
                                <thead>
                                    <tr>
                                        <th>{{ __('Date') }}</th>
                                        <th>{{ __('Owner') }}</th>
                                        <th>{{ __('Description') }}</th>
                                        <th>{{ __('Source') }}</th>
                                        <th>{{ __('Gross') }}</th>
                                        <th>{{ __('Rate') }}</th>
                                        <th>{{ __('Commission') }}</th>
                                        <th>{{ __('Net to Owner') }}</th>
                                        <th>{{ __('Type') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($allTransactions as $txn)
                                    <tr data-type="{{ $txn->type }}" data-source="{{ $txn->transaction_source }}">
                                        <td class="cm-date">{{ $txn->created_at->format('d M Y, H:i') }}</td>
                                        <td><button type="button" class="wa-name" data-drawer="{{ route('admin.wallet.owner.summary', $txn->owner_wallet_id) }}" data-name="{{ $txn->wallet->user->name ?? '—' }}">{{ $txn->wallet->user->name ?? '—' }}</button></td>
                                        <td class="cm-desc">{{ $txn->description }}</td>
                                        <td>
                                            @if($txn->transaction_source === 'rent')
                                                <span class="cm-source-badge cm-source-badge--rent">
                                                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                    {{ __('Rent') }}
                                                </span>
                                            @else
                                                <span class="cm-source-badge cm-source-badge--marketplace">
                                                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none"><path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4zM3 6h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                    {{ __('Marketplace') }}
                                                </span>
                                            @endif
                                        </td>
                                        <td class="cm-num">
                                            @if($txn->gross_amount) KSh {{ number_format($txn->gross_amount, 2) }}
                                            @else <span class="cm-na">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if($txn->commission_rate)
                                                <span class="cm-rate-pill">{{ number_format($txn->commission_rate, 1) }}%</span>
                                            @else <span class="cm-na">—</span>
                                            @endif
                                        </td>
                                        <td class="cm-num cm-num--commission">
                                            @if($txn->commission_amount) KSh {{ number_format($txn->commission_amount, 2) }}
                                            @else <span class="cm-na">—</span>
                                            @endif
                                        </td>
                                        <td class="cm-num cm-num--net">KSh {{ number_format($txn->net_amount, 2) }}</td>
                                        <td>
                                            <span class="cm-txn-badge cm-txn-badge--{{ $txn->type }}">
                                                <span class="cm-txn-badge__dot"></span>
                                                {{ ucfirst($txn->type) }}
                                            </span>
                                        </td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="9" class="cm-empty"><p>{{ __('No transactions found.') }}</p></td>
                                    </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @if($allTransactions->hasPages())
                        <div class="cm-pagination">{{ $allTransactions->links() }}</div>
                        @endif
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>

{{-- ── Approve Withdrawal Confirmation Modal ── --}}
<div id="approveModal" class="apv-overlay" data-state="closed" aria-modal="true" role="dialog">
    <div class="apv-box">
        <div class="apv-box__head">
            <div class="apv-box__icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12l7 7 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </div>
            <div>
                <p class="apv-box__eyebrow" id="apvEyebrow">{{ __('M-Pesa B2C Payout') }}</p>
                <h5 class="apv-box__title" id="apvTitle">{{ __('Approve Withdrawal') }}</h5>
            </div>
            <button type="button" class="apv-box__close" id="closeApproveModal">&times;</button>
        </div>
        <div class="apv-box__body">
            <div class="apv-summary">
                <div class="apv-summary__row">
                    <span class="apv-summary__label">{{ __('Owner') }}</span>
                    <span class="apv-summary__value" id="apvOwnerName">—</span>
                </div>
                <div class="apv-summary__row">
                    <span class="apv-summary__label">{{ __('Phone') }}</span>
                    <span class="apv-summary__value" id="apvPhone">—</span>
                </div>
                <div class="apv-summary__row apv-summary__row--highlight">
                    <span class="apv-summary__label">{{ __('Amount') }}</span>
                    <strong class="apv-summary__amount" id="apvAmount">—</strong>
                </div>
            </div>
            <div class="apv-field" id="apvRefField" style="display:none;margin-bottom:12px;">
                <label style="display:block;font-size:12px;color:#6b7280;margin-bottom:4px;">{{ __('M-Pesa reference (optional)') }}</label>
                <input type="text" id="apvRef" maxlength="50" placeholder="{{ __('e.g. SJK3X9P2Q1') }}"
                       style="width:100%;padding:8px 10px;border:1px solid #e5e7eb;border-radius:8px;font-size:13px;">
            </div>
            <div class="apv-warning">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;margin-top:1px"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><line x1="12" y1="9" x2="12" y2="13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><line x1="12" y1="17" x2="12.01" y2="17" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <span id="apvWarning">{{ __('This will trigger an M-Pesa B2C transfer. This action cannot be reversed once sent.') }}</span>
            </div>
            <div class="apv-box__footer">
                <button type="button" class="apv-btn apv-btn--cancel" id="cancelApproveModal">{{ __('Cancel') }}</button>
                <button type="button" class="apv-btn apv-btn--confirm" id="confirmApproveBtn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><polyline points="20 6 9 17 4 12" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    <span id="apvConfirmLabel">{{ __('Confirm & Send') }}</span>
                </button>
            </div>
        </div>
    </div>
</div>

@include('admin.wallet.partials.account-drawer')

@endsection

@push('style')
@include('admin.wallet.partials.styles')
<style>
/* Approve modal */
.apv-overlay{position:fixed !important;top:0 !important;left:0 !important;right:0 !important;bottom:0 !important;width:100vw !important;height:100vh !important;background:rgba(17,24,39,.45) !important;backdrop-filter:blur(2px) !important;z-index:99999 !important;display:flex !important;align-items:center !important;justify-content:center !important;visibility:visible !important;opacity:1 !important}
.apv-overlay[data-state="closed"]{display:none !important;visibility:hidden !important;pointer-events:none !important;opacity:0 !important}
.apv-box{background:var(--white) !important;border-radius:14px !important;width:100% !important;max-width:420px !important;box-shadow:0 20px 50px rgba(0,0,0,.18) !important;overflow:hidden !important;position:relative !important;z-index:100000 !important}
.apv-box__head{display:flex;align-items:center;gap:12px;padding:20px 20px 12px;border-bottom:0.5px solid var(--gray-200);background:var(--gray-50)}
.apv-box__icon{width:40px;height:40px;border-radius:10px;background:var(--green-light);color:var(--green);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.apv-box__eyebrow{font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400);margin:0 0 2px}
.apv-box__title{font-size:15px;font-weight:600;color:var(--gray-900);margin:0}
.apv-box__close{margin-left:auto;background:var(--gray-100);border:0.5px solid var(--gray-200);font-size:18px;color:var(--gray-500);cursor:pointer;width:30px;height:30px;border-radius:7px;display:flex;align-items:center;justify-content:center;line-height:1;transition:all .13s}
.apv-box__close:hover{background:var(--gray-200);color:var(--gray-900)}
.apv-box__body{padding:20px}
.apv-summary{background:var(--gray-50);border:0.5px solid var(--gray-200);border-radius:10px;overflow:hidden;margin-bottom:16px}
.apv-summary__row{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:0.5px solid var(--gray-200)}
.apv-summary__row:last-child{border-bottom:none}
.apv-summary__row--highlight{background:var(--blue-light)}
.apv-summary__label{font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400)}
.apv-summary__value{font-size:13px;font-weight:500;color:var(--gray-900)}
.apv-summary__amount{font-size:16px;font-weight:700;color:var(--blue)}
.apv-warning{display:flex;align-items:flex-start;gap:8px;background:var(--amber-light);border:0.5px solid var(--amber-border);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--amber);margin-bottom:20px}
.apv-box__footer{display:flex;gap:8px}
.apv-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:10px 16px;border-radius:7px;font-size:13px;font-weight:500;border:0.5px solid transparent;cursor:pointer;transition:all .13s}
.apv-btn--cancel{background:var(--gray-100);color:var(--gray-700);border-color:var(--gray-200)}
.apv-btn--cancel:hover{background:var(--gray-200)}
.apv-btn--confirm{background:var(--green);color:var(--white);border-color:var(--green)}
.apv-btn--confirm:hover{background:var(--green-dark);transform:translateY(-1px)}
.apv-btn--confirm:disabled{background:#a7dfc9;cursor:not-allowed;transform:none}
</style>
@endpush

@push('script')
<script>
(function () {
    'use strict';

    /* ── Type + Source filters ───────────────────────────────── */
    function applyFilters() {
        var typeVal   = document.getElementById('adminTypeFilter').value;
        var sourceVal = document.getElementById('adminSourceFilter').value;
        document.querySelectorAll('#adminTxnTable tbody tr[data-type]').forEach(function (row) {
            var typeMatch   = !typeVal   || row.dataset.type   === typeVal;
            var sourceMatch = !sourceVal || row.dataset.source === sourceVal;
            row.style.display = (typeMatch && sourceMatch) ? '' : 'none';
        });
    }
    document.getElementById('adminTypeFilter').addEventListener('change', applyFilters);
    document.getElementById('adminSourceFilter').addEventListener('change', applyFilters);

    /* ── Approve modal ───────────────────────────────────────── */
    var approveModal = document.getElementById('approveModal');
    var confirmBtn   = document.getElementById('confirmApproveBtn');
    var pendingUrl   = null;
    var refField     = document.getElementById('apvRefField');
    var confirmLabel = document.getElementById('apvConfirmLabel');
    var modeLabel    = '{{ __("Confirm & Send") }}';

    function openApprove()  { approveModal.removeAttribute('data-state'); approveModal.style.setProperty('display','flex','important'); }
    function closeApprove() {
        approveModal.setAttribute('data-state','closed');
        approveModal.style.setProperty('display','none','important');
        confirmBtn.disabled = false;
        confirmLabel.textContent = modeLabel; // never rewrite the button's HTML: it would delete this label
        pendingUrl = null;
    }
    closeApprove();

    function setApproveMode() {
        document.getElementById('apvEyebrow').textContent = '{{ __("M-Pesa B2C Payout") }}';
        document.getElementById('apvTitle').textContent   = '{{ __("Approve Withdrawal") }}';
        document.getElementById('apvWarning').textContent = '{{ __("This will trigger an M-Pesa B2C transfer. This action cannot be reversed once sent.") }}';
        modeLabel = '{{ __("Confirm & Send") }}';
        confirmLabel.textContent = modeLabel;
        refField.style.display = 'none';
    }
    function setMarkPaidMode() {
        document.getElementById('apvEyebrow').textContent = '{{ __("Manual payout") }}';
        document.getElementById('apvTitle').textContent   = '{{ __("Mark Withdrawal Paid") }}';
        document.getElementById('apvWarning').textContent = '{{ __("Confirm you have ALREADY sent this amount by M-Pesa. This records the request as paid — it does NOT send any money.") }}';
        modeLabel = '{{ __("Confirm paid") }}';
        confirmLabel.textContent = modeLabel;
        refField.style.display = '';
    }

    function fillModal(name, amount, phone) {
        document.getElementById('apvOwnerName').textContent = name;
        document.getElementById('apvPhone').textContent     = phone;
        document.getElementById('apvAmount').textContent    = 'KSh ' + amount;
        document.getElementById('apvRef').value = '';
        confirmBtn.disabled = false;
    }

    window.triggerApprove = function (id, name, amount, phone) {
        setApproveMode();
        fillModal(name, amount, phone);
        pendingUrl = '{{ route("admin.wallet.withdrawal.approve", ":id") }}'.replace(':id', id);
        openApprove();
    };

    window.triggerMarkPaid = function (id, name, amount, phone) {
        setMarkPaidMode();
        fillModal(name, amount, phone);
        pendingUrl = '{{ route("admin.wallet.withdrawal.mark-paid", ":id") }}'.replace(':id', id);
        openApprove();
    };

    confirmBtn.addEventListener('click', function () {
        if (!pendingUrl) return;
        confirmBtn.disabled      = true;
        confirmLabel.textContent = '{{ __("Processing…") }}';
        doAction(pendingUrl);
    });

    document.getElementById('closeApproveModal').addEventListener('click', closeApprove);
    document.getElementById('cancelApproveModal').addEventListener('click', closeApprove);
    approveModal.addEventListener('click', function (e) { if (e.target === approveModal) closeApprove(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeApprove(); });

    window.rejectWithdrawal = function (id) {
        csConfirm({ title: '{{ __("Reject this withdrawal?") }}', message: '{{ __("The amount will be returned to the owner\'s wallet.") }}', tone: 'danger', confirmText: '{{ __("Reject") }}' })
            .then(function (ok) { if (ok) doAction('{{ route("admin.wallet.withdrawal.reject", ":id") }}'.replace(':id', id)); });
    };

    function doAction(url) {
        var fd = new FormData();
        fd.append('_token', '{{ csrf_token() }}');
        // Attach the optional M-Pesa reference only on the manual mark-paid action.
        if (url.indexOf('mark-paid') !== -1) {
            var ref = document.getElementById('apvRef');
            if (ref && ref.value.trim()) fd.append('mpesa_reference', ref.value.trim());
        }
        fetch(url, { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) { closeApprove(); toastr.success(d.message || '{{ __("Done.") }}'); setTimeout(function () { location.reload(); }, 1500); }
                else { toastr.error(d.error || '{{ __("Failed.") }}'); confirmBtn.disabled = false; confirmLabel.textContent = modeLabel; }
            })
            .catch(function () { toastr.error('{{ __("Something went wrong.") }}'); confirmBtn.disabled = false; confirmLabel.textContent = modeLabel; });
    }
})();
</script>
@endpush