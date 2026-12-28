@extends('tenant.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container">

                    {{-- Page Header --}}
                    <div class="dash-header mb-4">
                        <div>
                            <h2 class="dash-title">{{ $pageTitle }}</h2>
                            <nav aria-label="breadcrumb">
                                <ol class="inv-breadcrumb">
                                    <li>
                                        <a href="{{ route('tenant.dashboard') }}">{{ __('Dashboard') }}</a>
                                    </li>
                                    <li aria-current="page">
                                        <svg width="8" height="8" viewBox="0 0 16 16" fill="none">
                                            <path d="M6 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                        {{ $pageTitle }}
                                    </li>
                                </ol>
                            </nav>
                        </div>
                        <div class="inv-header-actions">
                            @if (empty($tenancyEnded) && !empty($activeNotice))
                                @php
                                    $vnStatus = $activeNotice->status;
                                    $vnDone   = $vnStatus === \App\Models\VacationNotice::STATUS_COMPLETED;
                                    // Green styling once the landlord has acknowledged (and through completion).
                                    $vnAck    = in_array($vnStatus, [\App\Models\VacationNotice::STATUS_ACKNOWLEDGED, \App\Models\VacationNotice::STATUS_COMPLETED], true);
                                    $vnLabel  = $vnDone
                                        ? __('Moving out')
                                        : ($vnAck ? __('Vacation notice acknowledged') : __('Vacation notice given'));
                                    $vnTitle  = $vnDone
                                        ? __('Your move-out is being finalized')
                                        : ($vnAck ? __('Your landlord has acknowledged your notice to vacate') : __('You have given notice to vacate'));
                                @endphp
                                <span class="inv-notice-pill {{ $vnAck ? 'inv-notice-pill--ack' : '' }}"
                                      title="{{ $vnTitle }}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M9 12l2 2 4-4M12 3l7 4v5c0 4-3 7-7 8-4-1-7-4-7-8V7l7-4z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ $vnLabel }} · {{ \Carbon\Carbon::parse($activeNotice->intended_move_out_date)->format('d M Y') }}
                                </span>
                                @if (!empty($canRemindClose))
                                    <button type="button" class="inv-btn inv-btn--ghost" id="remindCloseBtn"
                                            title="{{ __('Your move-out date has passed — nudge your landlord to finalize your account') }}">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 01-3.4 0" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                        {{ __('Remind landlord to finalize') }}
                                    </button>
                                @endif
                            @elseif (empty($tenancyEnded) && !empty($canGiveNotice))
                                <button type="button" class="inv-btn inv-btn--notice" data-bs-toggle="modal" data-bs-target="#vacateModal">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ __('Give notice to vacate') }}
                                </button>
                            @endif
                            {{-- Paying ahead only makes sense with an active landlord and no pending
                                 move-out — an ownerless/Helper tenant has no upcoming rent, and a tenant
                                 who's given notice shouldn't pre-pay months they won't be here for
                                 (mirrors the dashboard gating). --}}
                            @if (empty($tenancyEnded) && empty($ownerless) && empty($activeNotice))
                                <button type="button" class="inv-btn inv-btn--pay" data-bs-toggle="modal" data-bs-target="#payUpcomingModal">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none">
                                        <rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/>
                                        <path d="M3 9h18M8 3v4M16 3v4M12 13v4M10 15h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                    {{ __('Pay Upcoming Rent') }}
                                </button>
                            @endif
                        </div>
                    </div>

                    {{-- ── Notice-to-vacate modal ── --}}
                    @if (!empty($canGiveNotice) && empty($activeNotice))
                        <div class="modal fade" id="vacateModal" tabindex="-1" aria-labelledby="vacateModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                                    <div class="modal-header" style="border-bottom:0.5px solid #e5e7eb;padding:18px 22px;">
                                        <div>
                                            <p style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.08em;color:#185FA5;margin:0 0 3px;">{{ __('Move out') }}</p>
                                            <h4 id="vacateModalLabel" style="font-size:16px;font-weight:600;color:#111827;margin:0;">{{ __('Give notice to vacate') }}</h4>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                                    </div>
                                    <div class="modal-body" style="padding:20px 22px;">
                                        <p class="vac-lead">
                                            {{ __('Your tenancy requires') }} <strong>{{ $noticeDays }} {{ __('days') }}</strong> {{ __('notice.') }}
                                            {{ __('The earliest move-out date is') }}
                                            <strong>{{ \Carbon\Carbon::parse($noticeEarliest)->format('d M Y') }}</strong>.
                                        </p>
                                        <label class="vac-label">{{ __('Intended move-out date') }}</label>
                                        <input type="date" id="vacateDate" class="vac-input"
                                               min="{{ \Carbon\Carbon::today()->toDateString() }}"
                                               value="{{ $noticeEarliest }}"
                                               data-earliest="{{ $noticeEarliest }}">
                                        <div id="vacateWarn" class="vac-warn" style="display:none;">
                                            {{ __('This is earlier than the required') }} {{ $noticeDays }} {{ __('days\' notice — your landlord may need to approve it, or charge rent through the notice period.') }}
                                        </div>
                                        <label class="vac-label" style="margin-top:14px;">{{ __('Message to your landlord (optional)') }}</label>
                                        <textarea id="vacateMsg" class="vac-input" rows="3" maxlength="1000" placeholder="{{ __('e.g. reason for moving, preferred inspection time…') }}"></textarea>
                                    </div>
                                    <div class="modal-footer" style="border-top:0.5px solid #e5e7eb;padding:14px 22px;gap:8px;">
                                        <button type="button" class="inv-btn inv-btn--ghost" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                                        <button type="button" class="inv-btn inv-btn--pay" id="vacateSubmit">{{ __('Send notice') }}</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- Deposit settlement — confirm receipt / dispute --}}
                    @if (!empty($depositSettlement))
                        @php $ds = $depositSettlement; @endphp
                        <div class="inv-settle mb-4 {{ $ds->status === 'disputed' ? 'inv-settle--disputed' : ($ds->status === 'confirmed' ? 'inv-settle--confirmed' : '') }}">
                            <div class="inv-settle__head">
                                <span class="inv-settle__title">{{ __('Deposit settlement') }}</span>
                                @if ($ds->status === 'confirmed')
                                    <span class="inv-settle__badge inv-settle__badge--ok">{{ __('You confirmed receipt') }}</span>
                                @elseif ($ds->status === 'disputed')
                                    <span class="inv-settle__badge inv-settle__badge--warn">{{ $ds->owner_responded_at ? __('Landlord responded') : __('Issue reported') }}</span>
                                @endif
                            </div>
                            @if (!empty($settlementProperty) || !empty($settlementLandlord))
                                <p class="inv-settle__context">
                                    @if (!empty($settlementProperty)){{ $settlementProperty }}@endif
                                    @if (!empty($settlementProperty) && !empty($settlementLandlord)) · @endif
                                    @if (!empty($settlementLandlord)){{ __('Landlord') }}: {{ $settlementLandlord }}@endif
                                </p>
                            @endif
                            <div class="inv-settle__rows">
                                <div><span>{{ __('Deposit held') }}</span><span>{{ currencyPrice($ds->deposit_held) }}</span></div>
                                @if ((float) $ds->total_deductions > 0)
                                    <div><span>{{ __('Deductions') }}</span><span>− {{ currencyPrice($ds->total_deductions) }}</span></div>
                                    @foreach ($ds->items as $it)
                                        <div class="inv-settle__ded"><span>· {{ $it->description }}</span><span>{{ currencyPrice($it->amount) }}</span></div>
                                    @endforeach
                                @endif
                                <div class="inv-settle__refund"><span>{{ __('Refunded to you') }}</span><strong>{{ currencyPrice($ds->refund_amount) }}</strong></div>
                                @if ($ds->refund_method)
                                    <div class="inv-settle__meta"><span>{{ __('Method') }}</span><span>{{ ucfirst($ds->refund_method) }}{{ $ds->refund_reference ? ' · ' . $ds->refund_reference : '' }}{{ $ds->refund_date ? ' · ' . \Carbon\Carbon::parse($ds->refund_date)->format('d M Y') : '' }}</span></div>
                                @endif
                            </div>
                            @if (in_array($ds->status, ['recorded', 'disputed']))
                                @if ($ds->status === 'disputed')
                                    @if ($ds->tenant_response_note)
                                        <p class="inv-settle__note">{{ __('You reported:') }} “{{ $ds->tenant_response_note }}”</p>
                                    @endif
                                    @if ($ds->owner_responded_at)
                                        <p class="inv-settle__ownerresp">{{ __('Your landlord responded:') }} “{{ $ds->owner_response_note ?: __('(no message)') }}”</p>
                                    @endif
                                @endif
                                <div class="inv-settle__actions" data-respond-url="{{ route('tenant.deposit-settlement.respond', $ds->id) }}">
                                    <p class="inv-settle__prompt">
                                        {{ $ds->status === 'recorded' ? __('Have you received this refund?') : __('Received it now? Confirm to close this.') }}
                                    </p>
                                    <button type="button" class="inv-btn inv-btn--pay" id="dsConfirm">{{ __('Confirm receipt') }}</button>
                                    @if ($ds->status === 'recorded')
                                        <button type="button" class="inv-btn inv-btn--ghost" data-bs-toggle="modal" data-bs-target="#disputeModal">{{ __('Report an issue') }}</button>
                                    @endif
                                </div>

                                @if ($ds->status === 'recorded')
                                    {{-- Report-an-issue modal (cs modal, no native prompt) --}}
                                    <div class="modal fade" id="disputeModal" tabindex="-1" aria-labelledby="disputeModalLabel" aria-hidden="true">
                                        <div class="modal-dialog modal-dialog-centered">
                                            <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                                                <div class="modal-header" style="border-bottom:0.5px solid #e5e7eb;padding:18px 22px;">
                                                    <h4 id="disputeModalLabel" style="font-size:16px;font-weight:600;color:#111827;margin:0;">{{ __('Report an issue') }}</h4>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                                                </div>
                                                <div class="modal-body" style="padding:20px 22px;">
                                                    <p style="font-size:13px;color:#4b5563;line-height:1.55;margin:0 0 12px;">{{ __('What\'s wrong? For example: you haven\'t received the refund yet, or the amount looks off. Your landlord will get this and can put it right.') }}</p>
                                                    <textarea id="disputeNote" rows="4" maxlength="1000" class="vac-input" placeholder="{{ __('Describe the issue…') }}"></textarea>
                                                </div>
                                                <div class="modal-footer" style="border-top:0.5px solid #e5e7eb;padding:14px 22px;gap:8px;">
                                                    <button type="button" class="inv-btn inv-btn--ghost" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                                                    <button type="button" class="inv-btn inv-btn--pay" id="disputeSubmit">{{ __('Send report') }}</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            @endif
                        </div>
                    @endif

                    {{-- Tenant-facing deposit reassurance (Model A: landlord holds it, we keep the record) --}}
                    @if (($depositHeld ?? 0) > 0)
                        <div class="inv-deposit-note mb-4">
                            <span class="inv-deposit-note__ic">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="12" r="2.5" stroke="currentColor" stroke-width="1.8"/><path d="M7 4v16M17 4v16" stroke="currentColor" stroke-width="1.4"/></svg>
                            </span>
                            <span class="inv-deposit-note__text">
                                {{ __('Your landlord is holding a refundable security deposit of') }}
                                <strong>{{ currencyPrice($depositHeld) }}</strong>
                                @if (!empty($tenancyEnded))
                                    {{ __('for you. Now that you\'ve moved out, it should be returned to you less any agreed deductions — your landlord will settle it. Centresidence keeps the record.') }}
                                @else
                                    {{ __('for you — returned when you move out, less any agreed deductions. Centresidence keeps the record.') }}
                                @endif
                            </span>
                        </div>
                    @endif

                    {{-- Invoice Summary Strip --}}
                    @php
                        // One-PIN bundle: the invoices that get a tick box (unpaid, payable, the tenant's own).
                        $payIds  = isset($bundleRows) ? $bundleRows->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
                        $canPick = count($payIds) > 0;
                        // Money surface: nothing starts ticked (no pre-filled totals). Arriving from "Pay rent ahead",
                        // only the months the tenant just prepared are ticked, because they chose them.
                        $preselect = array_map('intval', (array) session('bundle_preselect', []));
                        $paidCount    = $invoices->where('status', INVOICE_STATUS_PAID)->count();
                        $pendingCount = $invoices->where('status', INVOICE_STATUS_PENDING)->count();
                        $overdueCount = $invoices->filter(fn($i) => $i->status != INVOICE_STATUS_PAID && $i->due_date < date('Y-m-d'))->count();
                        $totalOwed    = $invoices->where('status', INVOICE_STATUS_PENDING)->sum('amount');
                        // M-Pesa charges each invoice in whole shillings (cents rounded up), so paying them by
                        // M-Pesa can come to a little more than the exact amount owed; say so beside it.
                        $totalOwedMpesa = $invoices->where('status', INVOICE_STATUS_PENDING)->sum(fn ($i) => mpesaWholeShillings($i->amount));
                    @endphp

                    <div class="inv-strip mb-4">

                        <div class="inv-strip__item">
                            <span class="inv-strip__dot inv-strip__dot--green"></span>
                            <div>
                                <p class="inv-strip__label">Paid</p>
                                <p class="inv-strip__val inv-strip__val--green">{{ $paidCount }}</p>
                            </div>
                        </div>

                        <div class="inv-strip__divider"></div>

                        <div class="inv-strip__item">
                            <span class="inv-strip__dot inv-strip__dot--amber"></span>
                            <div>
                                <p class="inv-strip__label">Pending</p>
                                <p class="inv-strip__val inv-strip__val--amber">{{ $pendingCount }}</p>
                            </div>
                        </div>

                        <div class="inv-strip__divider"></div>

                        <div class="inv-strip__item">
                            <span class="inv-strip__dot inv-strip__dot--coral"></span>
                            <div>
                                <p class="inv-strip__label">Overdue</p>
                                <p class="inv-strip__val inv-strip__val--coral">{{ $overdueCount }}</p>
                            </div>
                        </div>

                        @if ($totalOwed > 0)
                            <div class="inv-strip__divider inv-strip__divider--hide-sm"></div>
                            <div class="inv-strip__item inv-strip__item--hide-sm {{ $canPick ? 'inv-strip__item--action' : '' }}"
                                 @if ($canPick) role="button" tabindex="0" data-cs-bundle-select-all title="{{ __('Select every unpaid invoice to pay together') }}" @endif>
                                <div>
                                    <p class="inv-strip__label">Outstanding</p>
                                    <p class="inv-strip__val inv-strip__val--coral">{{ currencyPrice($totalOwed) }}</p>
                                    @if (round($totalOwedMpesa, 2) != round((float) $totalOwed, 2))
                                        <p class="inv-strip__sub">{{ __('By M-Pesa: KES :amount', ['amount' => number_format($totalOwedMpesa)]) }}</p>
                                    @endif
                                </div>
                            </div>
                        @endif

                    </div>

                    {{-- One-PIN bundle in the table (user mockup, 2026-12-10): tick unpaid invoices, pay them
                         with one M-Pesa prompt from the panel; every unpaid invoice starts ticked. "Pay Now"
                         on a row still pays that invoice alone (and offers bank / cash / M-Pesa code). --}}
                    @if ($canPick)
                        <div class="inv-paynote mb-3">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M12 11v5M12 8v.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                            <span>{{ __('Tick the invoices you want to pay, then pay them together with one M-Pesa prompt. Or use Pay Now on any invoice to pay it on its own.') }}</span>
                        </div>
                    @endif
                    <div class="{{ $canPick ? 'inv-paygrid' : '' }}">
                    {{-- Table Card --}}
                    <div class="dash-card">
                        <div class="dash-card__head d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <span style="font-weight:500;font-size:14px;">All Invoices</span>
                                <span class="inv-count-pill">{{ $invoices->count() }} total</span>
                            </div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                {{-- Status filter tabs --}}
                                <div class="inv-filter-tabs" id="statusFilter">
                                    <button class="inv-filter-tab inv-filter-tab--active" data-filter="all">All</button>
                                    <button class="inv-filter-tab" data-filter="paid">
                                        <span class="inv-filter-tab__dot inv-filter-tab__dot--paid"></span>Paid
                                    </button>
                                    <button class="inv-filter-tab" data-filter="unpaid">
                                        <span class="inv-filter-tab__dot inv-filter-tab__dot--unpaid"></span>Unpaid
                                    </button>
                                </div>
                                {{-- Search --}}
                                <div class="inv-search-wrap">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none">
                                        <circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.8"/>
                                        <path d="M16.5 16.5l4 4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                    <input type="text" id="invoiceSearch" placeholder="{{ __('Search invoices…') }}">
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table id="allDataTable" class="table inv-table dt-responsive align-middle mb-0">
                                <thead>
                                    <tr class="inv-table__head">
                                        <th class="inv-th all" style="width:58px;">
                                            @if ($canPick)<input type="checkbox" class="inv-pick inv-pick--all" data-cs-bundle-all aria-label="{{ __('Select all unpaid invoices') }}">@else#@endif
                                        </th>
                                        <th class="inv-th all">{{ __('Invoice No.') }}</th>
                                        <th class="inv-th all">{{ __('Name') }}</th>
                                        <th class="inv-th desktop">{{ __('Month') }}</th>
                                        <th class="inv-th desktop">{{ __('Due Date') }}</th>
                                        <th class="inv-th desktop">{{ __('Amount') }}</th>
                                        <th class="inv-th all">{{ __('Status') }}</th>
                                        <th class="inv-th desktop" style="text-align:right;">{{ __('Actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($invoices as $invoice)
                                        @php
                                            $isPaid    = $invoice->status == INVOICE_STATUS_PAID;
                                            $isPending = $invoice->status == INVOICE_STATUS_PENDING;
                                            $isOverdue = invoiceIsOverdue($invoice);
                                        @endphp
                                        <tr class="inv-table__row {{ $isOverdue ? 'inv-table__row--overdue' : '' }}">

                                            {{-- SL + pick (unpaid, payable invoices only) --}}
                                            <td class="inv-td" style="color:#9ca3af;font-size:11px;white-space:nowrap;">
                                                @if (in_array((int) $invoice->id, $payIds, true))
                                                    <input type="checkbox" class="inv-pick cs-bundle__pick" value="{{ $invoice->id }}" data-amount="{{ mpesaWholeShillings($invoice->amount) }}" @checked(in_array((int) $invoice->id, $preselect, true))
                                                           aria-label="{{ __('Pay :no', ['no' => $invoice->invoice_no]) }}">
                                                @endif
                                                {{ $loop->iteration }}
                                            </td>

                                            {{-- Invoice No --}}
                                            <td class="inv-td">
                                                <span class="inv-no">{{ $invoice->invoice_no }}</span>
                                            </td>

                                            {{-- Name --}}
                                            <td class="inv-td">
                                                <span style="font-size:13px;font-weight:500;color:#111827;">
                                                    {{ $invoice->name }}
                                                </span>
                                                @if($invoice->item_types_label)
                                                    <span class="inv-item-types">{{ $invoice->item_types_label }}</span>
                                                @endif
                                            </td>

                                            {{-- Month --}}
                                            <td class="inv-td desktop">
                                                <span class="inv-secondary-text">
                                                    {{-- The year of the month BILLED (a paid-ahead Feb 2027 invoice is created in 2026). --}}
                                                    {{ $invoice->month }} {{ $invoice->billing_period ? \Carbon\Carbon::parse($invoice->billing_period)->format('Y') : $invoice->created_at->format('Y') }}
                                                </span>
                                            </td>

                                            {{-- Due Date --}}
                                            <td class="inv-td desktop">
                                                <span class="{{ $isOverdue ? 'inv-due--overdue' : 'inv-due' }}">
                                                    {{ \Carbon\Carbon::parse($invoice->due_date)->format('d M Y') }}
                                                </span>
                                            </td>

                                            {{-- Amount --}}
                                            <td class="inv-td desktop">
                                                <span class="inv-amount {{ $isPaid ? 'inv-amount--paid' : ($isOverdue ? 'inv-amount--overdue' : 'inv-amount--pending') }}">
                                                    {{ currencyPrice($invoice->amount) }}
                                                </span>
                                            </td>

                                            {{-- Status --}}
                                            <td class="inv-td all">
                                                @if ($isPaid)
                                                <span class="inv-badge inv-badge--paid">
                                                    <svg 
                                                        width="10" 
                                                        height="10" 
                                                        viewBox="0 0 16 16" 
                                                        fill="none"
                                                    >
                                                        <path 
                                                        d="M3 8l4 4 6-6" 
                                                        stroke="currentColor" 
                                                        stroke-width="2" 
                                                        stroke-linecap="round" 
                                                        stroke-linejoin="round"
                                                        />
                                                    </svg>
                                                    <span class="inv-badge__text">
                                                        Paid . {{ $invoice->paid_date_label }}
                                                    </span>
                                                </span>

                                                @elseif ($isOverdue)
                                                    <span class="inv-badge inv-badge--overdue">
                                                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                                            <path d="M8 5v4M8 11v.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                                        </svg>
                                                        Overdue
                                                    </span>
                                                @else
                                                    <span class="inv-badge inv-badge--pending">
                                                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                                            <circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.6"/>
                                                            <path d="M8 5v3.5l2 1.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                                                        </svg>
                                                        Pending
                                                    </span>
                                                @endif
                                            </td>

                                            {{-- Actions --}}
                                            <td class="inv-td desktop">
                                                <div class="inv-actions">

                                                    {{-- Print --}}
                                                    <a href="{{ route('tenant.invoice.print', $invoice->id) }}"
                                                       target="_blank"
                                                       class="inv-btn inv-btn--ghost"
                                                       title="{{ __('Print Invoice') }}">
                                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none">
                                                            <path d="M6 9V3h12v6M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
                                                            <rect x="6" y="14" width="12" height="7" rx="1" stroke="currentColor" stroke-width="1.8"/>
                                                        </svg>
                                                        Print
                                                    </a>

                                                    {{-- Pay Now only on an unpaid invoice with an ACTIVE landlord relationship.
                                                         A released (ownerless/ended) tenancy keeps the invoice on record but can't
                                                         pay it — there's no active landlord to receive it. --}}
                                                    @if ($isPaid)
                                                        <a href="{{ route('tenant.invoice.receipt', $invoice->id) }}"
                                                           class="inv-btn inv-btn--receipt"
                                                           title="{{ __('View payment receipt') }}">
                                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none">
                                                                <path d="M9 11l3 3L22 4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                                                <path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                                            </svg>
                                                            Receipt
                                                        </a>
                                                    @elseif (empty($ownerless) && empty($tenancyEnded))
                                                        <a href="{{ route('tenant.invoice.pay', $invoice->id) }}"
                                                           class="inv-btn inv-btn--pay {{ $isOverdue ? 'inv-btn--pay-overdue' : '' }}"
                                                           title="{{ __('Pay Now') }}">
                                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none">
                                                                <rect x="2" y="6" width="20" height="14" rx="2" stroke="currentColor" stroke-width="1.8"/>
                                                                <path d="M2 10h20" stroke="currentColor" stroke-width="1.8"/>
                                                                <path d="M6 15h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                                            </svg>
                                                            Pay Now
                                                        </a>
                                                    @endif

                                                </div>
                                            </td>

                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="8" class="inv-empty">
                                                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" style="color:#d1d5db">
                                                    <rect x="3" y="4" width="18" height="17" rx="2" stroke="currentColor" stroke-width="1.5"/>
                                                    <path d="M8 2v4M16 2v4M3 10h18" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                                                </svg>
                                                <p style="margin:8px 0 4px;font-weight:500;color:#374151;font-size:14px;">No invoices yet</p>
                                                <p style="font-size:13px;color:#9ca3af;">Your invoices will appear here once they are issued.</p>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    {{-- End Table Card --}}
                    @if ($canPick)
                        <aside class="inv-paypanel {{ session('bundle_focus') ? 'inv-paypanel--focus' : '' }}" id="payBundle"
                               data-cs-bundle data-source="#allDataTable"
                               data-url="{{ route('tenant.invoice.pay.bundle') }}" data-csrf="{{ csrf_token() }}"
                               data-phone="#bundle_mpesa_number" data-account="{{ $bundleAccounts->count() > 1 ? '#bundle_mpesa_account_id' : '' }}"
                               data-button="#portalBundleBtn">
                            @php
                                // The facts under the live total: what's unpaid altogether, how late, since when.
                                $bundleOverdue = $bundleRows->filter(fn ($r) => $r->due_date && $r->due_date < date('Y-m-d'))->count();
                                $bundleOldest  = $bundleRows->min('due_date');
                            @endphp
                            <div class="inv-paypanel__head">
                                <div>
                                    <p class="inv-paypanel__eyebrow">{{ __('Pay selected invoices') }}</p>
                                    <p class="inv-paypanel__total" data-cs-bundle-total></p>
                                    <p class="inv-paypanel__count" data-cs-bundle-count></p>
                                </div>
                                <dl class="inv-paypanel__facts">
                                    <div>
                                        <dt>{{ __('All unpaid') }}</dt>
                                        <dd>KES {{ number_format(\App\Services\Payment\RentBundleService::charge($bundleRows)) }}</dd>
                                        <dd class="inv-paypanel__factsub">{{ trans_choice(':count invoice|:count invoices', $bundleRows->count(), ['count' => $bundleRows->count()]) }}</dd>
                                    </div>
                                    <div>
                                        <dt>{{ __('Overdue') }}</dt>
                                        <dd class="{{ $bundleOverdue ? 'is-late' : '' }}">{{ $bundleOverdue ?: __('None') }}</dd>
                                        <dd class="inv-paypanel__factsub">{{ $bundleOverdue ? trans_choice('invoice past due|invoices past due', $bundleOverdue) : __('all on time') }}</dd>
                                    </div>
                                    <div>
                                        <dt>{{ __('Oldest due') }}</dt>
                                        <dd>{{ $bundleOldest ? \Carbon\Carbon::parse($bundleOldest)->format('d M') : '-' }}</dd>
                                        <dd class="inv-paypanel__factsub">{{ $bundleOldest ? \Carbon\Carbon::parse($bundleOldest)->format('Y') : '' }}</dd>
                                    </div>
                                </dl>
                            </div>
                            <div class="inv-paypanel__body">
                                <label for="bundle_mpesa_number">{{ __('M-Pesa number') }}</label>
                                <input type="tel" id="bundle_mpesa_number" value="{{ auth()->user()->contact_number }}" placeholder="07XXXXXXXX" autocomplete="tel">
                                @if ($bundleAccounts->count() === 1)
                                    <p class="inv-paypanel__to">{{ __('Paying to') }}: <b>{{ $bundleAccounts->first()->payingToLabel() }}</b></p>
                                @elseif ($bundleAccounts->count() > 1)
                                    <label for="bundle_mpesa_account_id">{{ __('Paying to') }}</label>
                                    <select id="bundle_mpesa_account_id">
                                        <option value="">{{ __('Choose the account') }}</option>
                                        @foreach ($bundleAccounts as $acc)<option value="{{ $acc->id }}">{{ $acc->payingToLabel() }}</option>@endforeach
                                    </select>
                                @endif
                                <button type="button" id="portalBundleBtn" class="inv-paypanel__btn"
                                        data-label="{{ __('Pay :count invoices · KES :total') }}"
                                        data-label-one="{{ __('Pay 1 invoice · KES :total') }}"
                                        data-none="{{ __('Tick invoices to pay') }}"
                                        data-unit-none="{{ __('Nothing selected yet') }}"
                                        data-unit-one="{{ __('1 invoice selected') }}" data-unit="{{ __(':count invoices selected') }}"></button>
                                <button type="button" class="inv-paypanel__all" data-cs-bundle-select-all>{{ __('Select all unpaid (:amount)', ['amount' => 'KES ' . number_format(\App\Services\Payment\RentBundleService::charge($bundleRows))]) }}</button>
                                <p class="inv-paypanel__hint">{{ __('One M-Pesa prompt goes to this phone. Enter your PIN once; each invoice gets its own receipt.') }}</p>
                                @if ($bundleRows->contains(fn ($r) => mpesaWholeShillings($r->amount) != round((float) $r->amount, 2)))
                                    <p class="inv-paypanel__hint">{{ __('M-Pesa charges whole shillings, so amounts with cents are rounded up to the next shilling.') }}</p>
                                @endif
                            </div>
                        </aside>
                    @endif
                    </div>
                    @if ($canPick)
                        {{-- Phones: a bar that stays in reach while scrolling the table. --}}
                        <div class="inv-paybar" data-cs-bundle-bar>
                            <div class="inv-paybar__sum"><b data-cs-bundle-total></b><span data-cs-bundle-count></span></div>
                            <button type="button" class="inv-paybar__btn" data-cs-bundle-proxy>{{ __('Pay') }}</button>
                        </div>
                    @endif

                </div>
            </div>
        </div>
    </div>
</div>

<style>
    /* ── One-PIN bundle in the table ─────────────────────────── */
    .inv-paynote { display: flex; gap: 9px; align-items: flex-start; background: #EEF4FB; border: 0.5px solid #D5E4F5; color: #1E3A5F; border-radius: 12px; padding: 10px 14px; font-size: 13px; }
    .inv-paynote svg { flex: none; margin-top: 1px; color: #185FA5; }
    .inv-paygrid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
    .inv-paygrid > .inv-paypanel { order: -1; }
    .inv-pick { width: 16px; height: 16px; accent-color: #0F6E56; vertical-align: -3px; margin-right: 6px; cursor: pointer; }
    /* Phones: keep the tick box clear of the responsive "+" control and easy to hit with a thumb. */
    table.dataTable.dtr-inline.collapsed > tbody > tr > td:first-child .inv-pick { width: 20px; height: 20px; margin-left: 10px; vertical-align: -5px; }
    .inv-table__row.is-picked { background: #F3FAF6; }
    .inv-paypanel { background: #fff; border: 0.5px solid #e5e7eb; border-radius: 14px; overflow: hidden; box-shadow: 0 10px 26px -22px rgba(20,23,28,.35); scroll-margin-top: 90px; }
    .inv-paypanel--focus { box-shadow: 0 0 0 3px rgba(24,95,165,.28); }
    .inv-paypanel__head { background: radial-gradient(260px 120px at 100% 0, rgba(231,163,57,.22), transparent 65%), linear-gradient(140deg, #0E3F73, #185FA5); color: #fff; padding: 16px 18px; }
    .inv-paypanel .inv-paypanel__eyebrow { font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #BFD8F2; margin: 0 0 6px; }
    .inv-paypanel .inv-paypanel__total { font-size: 26px; font-weight: 800; margin: 0; line-height: 1.15; color: #fff; }
    .inv-paypanel .inv-paypanel__count { font-size: 13px; color: #D6E6F7; margin: 4px 0 0; }
    .inv-paypanel__facts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0; margin: 16px 0 0; padding-top: 14px; border-top: 1px solid rgba(255,255,255,.16); }
    .inv-paypanel__facts > div { padding: 0 10px; border-left: 1px solid rgba(255,255,255,.12); min-width: 0; }
    .inv-paypanel__facts > div:first-child { padding-left: 0; border-left: 0; }
    .inv-paypanel__facts dt { font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #9FC2E6; margin: 0 0 4px; }
    .inv-paypanel__facts dd { font-size: 15px; font-weight: 700; color: #fff; margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .inv-paypanel__facts dd.is-late { color: #F6C77E; }
    .inv-paypanel .inv-paypanel__factsub { font-size: 11.5px; font-weight: 500; color: #C9DCF0; margin-top: 2px; }
    .inv-paypanel__body { padding: 14px 18px 16px; }
    .inv-paypanel__body label { display: block; font-size: 12.5px; font-weight: 600; color: #374151; margin: 0 0 4px; }
    .inv-paypanel__body input, .inv-paypanel__body select { width: 100%; border: 1px solid #D1D5DB; border-radius: 10px; padding: 9px 12px; font-size: 15px; margin-bottom: 10px; }
    .inv-paypanel__to { font-size: 13px; color: #374151; background: #F4F6F9; border-radius: 10px; padding: 8px 12px; margin: 0 0 10px; }
    .inv-paypanel__btn { width: 100%; border: 0; border-radius: 10px; background: #1F8F4E; color: #fff; font-weight: 700; font-size: 15px; padding: 12px 14px; }
    .inv-paypanel__btn:hover { background: #18773F; }
    .inv-paypanel__btn:disabled { background: #9CC9AE; cursor: not-allowed; }
    .inv-paypanel__hint { font-size: 12px; color: #6B7280; margin: 10px 0 0; }
    .inv-paypanel__all { width: 100%; margin-top: 8px; border: 1px solid #C9DAEE; background: #fff; color: #185FA5; border-radius: 10px; padding: 9px 12px; font-size: 13.5px; font-weight: 700; }
    .inv-paypanel__all:hover { background: #EEF4FB; }
    .inv-strip__item--action { cursor: pointer; border-radius: 10px; transition: background .15s; }
    .inv-strip__item--action:hover, .inv-strip__item--action:focus { background: #F3FAF6; outline: none; }
    .inv-paybar { display: none; }
    @media (min-width: 768px) and (max-width: 1699.98px) {
        /* Tablet / small laptop: the panel is a compact strip above the table. */
        .inv-paypanel { display: grid; grid-template-columns: minmax(0, 0.8fr) minmax(0, 1.2fr); }
        .inv-paypanel__head { display: flex; flex-direction: column; justify-content: space-between; padding: 22px 22px 20px; }
    }
    @media (min-width: 1700px) {
        /* Wide screens: the panel sits beside the table (the sidebar takes ~240px, so not before this). */
        .inv-paygrid { grid-template-columns: minmax(0, 1fr) 300px; gap: 14px; align-items: start; }
        .inv-paygrid > .inv-paypanel { order: 0; position: sticky; top: 90px; }
    }
    @media (max-width: 767.98px) {
        /* A floating, rounded bar inset from every edge: phones with rounded or curved screen corners
           (and the home-indicator area) would otherwise clip the amount and the Pay button. */
        .inv-paybar { display: flex; position: fixed; z-index: 1030; align-items: center; gap: 12px;
            left: max(12px, env(safe-area-inset-left, 0px)); right: max(12px, env(safe-area-inset-right, 0px));
            bottom: calc(12px + env(safe-area-inset-bottom, 0px));
            border-radius: 18px; padding: 10px 10px 10px 18px;
            background: linear-gradient(140deg, #0E3F73, #185FA5); color: #fff; box-shadow: 0 10px 28px -8px rgba(8,30,60,.55); }
        .inv-paybar.is-empty { display: none; }
        .inv-paybar__sum { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .inv-paybar__sum b { font-size: 17px; }
        .inv-paybar__sum span { font-size: 12px; color: #D6E6F7; }
        .inv-paybar__btn { flex: none; border: 0; border-radius: 12px; background: #1F8F4E; color: #fff; font-weight: 800; padding: 11px 22px; font-size: 15px; }
        /* Room under the table for the floating bar (bar ~66px + 12px gap + breathing space), so the
           last invoice row and the pager scroll clear of it. On our own element: the theme resets
           .page-content padding. */
        .inv-paygrid { margin-bottom: calc(104px + env(safe-area-inset-bottom, 0px)); }
    }

    /* ── Page header ─────────────────────────────────────────── */
    .dash-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 1rem;
    }
    .dash-title { font-size: 22px; font-weight: 500; color: #111827; margin: 0 0 6px; }

    /* ── Breadcrumb ──────────────────────────────────────────── */
    .inv-breadcrumb {
        list-style: none;
        display: flex;
        align-items: center;
        gap: 6px;
        margin: 0;
        padding: 0;
        font-size: 12px;
        color: #9ca3af;
    }
    .inv-breadcrumb a { color: #185FA5; text-decoration: none; font-weight: 500; }
    .inv-breadcrumb a:hover { color: #0F4A84; }
    .inv-breadcrumb li { display: flex; align-items: center; gap: 6px; }

    /* ── Summary strip ───────────────────────────────────────── */
    .inv-header-actions { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
    .inv-btn--ghost { background:#fff; color:#374151; border:0.5px solid #e5e7eb; }
    .inv-btn--notice { background:#FFF4E8; color:#9A4A0B; border:0.5px solid #F2C48F; }
    .inv-btn--notice:hover { background:#FDE7CF; color:#7A3A08; }
    .inv-btn--ghost:hover { background:#f3f4f6; color:#111827 !important; border-color:#d1d5db; }
    .inv-notice-pill { display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; padding:8px 14px; border-radius:99px;
        background:#FAEEDA; color:#854F0B; border:0.5px solid #F5D9A8; white-space:nowrap; }
    .inv-notice-pill--ack { background:#E1F5EE; color:#0F6E56; border-color:#B6E3D3; }
    .vac-lead { font-size:13px; color:#374151; line-height:1.6; margin:0 0 16px; }
    .vac-lead strong { color:#111827; }
    .vac-label { display:block; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.05em; color:#6b7280; margin-bottom:6px; }
    .vac-input { width:100%; border:0.5px solid #d1d5db; border-radius:8px; padding:10px 12px; font-size:14px; color:#111827; outline:none; }
    .vac-input:focus { border-color:#185FA5; box-shadow:0 0 0 3px rgba(24,95,165,.1); }
    .vac-warn { margin-top:8px; font-size:12px; line-height:1.5; color:#854F0B; background:#FAEEDA; border:0.5px solid #F5D9A8; border-radius:8px; padding:9px 12px; }
    .inv-settle { background:#fff; border:0.5px solid #e5e7eb; border-radius:12px; padding:16px 18px; }
    .inv-settle--confirmed { border-color:#B6E3D3; background:#F3FBF8; }
    .inv-settle--disputed { border-color:#F3C4BC; background:#FDF6F4; }
    .inv-settle__head { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:6px; }
    .inv-settle__context { font-size:12px; color:#6b7280; margin:0 0 12px; }
    .inv-settle__title { font-size:14px; font-weight:600; color:#111827; }
    .inv-settle__badge { font-size:11px; font-weight:600; padding:3px 10px; border-radius:99px; }
    .inv-settle__badge--ok { background:#E1F5EE; color:#0F6E56; }
    .inv-settle__badge--warn { background:#FAECE7; color:#993C1D; }
    .inv-settle__rows { display:flex; flex-direction:column; gap:5px; }
    .inv-settle__rows > div { display:flex; justify-content:space-between; font-size:13px; color:#4b5563; }
    .inv-settle__ded { font-size:12px !important; color:#9ca3af !important; padding-left:6px; }
    .inv-settle__refund { border-top:0.5px solid #eef2f6; margin-top:6px; padding-top:8px; font-size:15px !important; color:#111827 !important; }
    .inv-settle__refund strong { color:#0F6E56; }
    .inv-settle__meta { font-size:12px !important; color:#9ca3af !important; }
    .inv-settle__actions { margin-top:14px; padding-top:12px; border-top:0.5px solid #eef2f6; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
    .inv-settle__prompt { font-size:13px; color:#374151; margin:0 auto 0 0; font-weight:500; }
    .inv-settle__note { font-size:12.5px; color:#993C1D; font-style:italic; margin:12px 0 0; }
    .inv-settle__ownerresp { font-size:12.5px; color:#0C447C; margin:6px 0 0; background:#E6F1FB; border:0.5px solid #B5D4F4; border-radius:8px; padding:8px 11px; }
    .inv-deposit-note {
        display: flex; align-items: flex-start; gap: 10px;
        background: #E1F5EE; border: 0.5px solid #B6E3D3; border-radius: 12px; padding: 13px 16px;
    }
    .inv-deposit-note__ic { color: #0F6E56; flex: none; margin-top: 1px; }
    .inv-deposit-note__text { font-size: 12.5px; color: #0F6E56; line-height: 1.55; }
    .inv-deposit-note__text strong { font-weight: 700; }
    .inv-strip {
        display: flex;
        align-items: center;
        background: #fff;
        border: 0.5px solid #e5e7eb;
        border-radius: 12px;
        overflow: hidden;
        flex-wrap: wrap;
    }
    .inv-strip__item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: .9rem 1.35rem;
        flex: 1;
        min-width: 100px;
        max-width: 220px;
    }
    .inv-strip__item--hide-sm { display: flex; }
    .inv-strip__divider {
        width: 0.5px;
        align-self: stretch;
        background: #e5e7eb;
        flex-shrink: 0;
    }
    .inv-strip__divider--hide-sm { display: block; }

    .inv-strip__dot {
        width: 8px; height: 8px;
        border-radius: 50%;
        flex-shrink: 0;
    }
    .inv-strip__dot--green { background: #1D9E75; }
    .inv-strip__dot--amber { background: #854F0B; }
    .inv-strip__dot--coral { background: #993C1D; }

    .inv-strip__label {
        font-size: 10px;
        font-weight: 500;
        text-transform: uppercase;
        letter-spacing: .07em;
        color: #9ca3af;
        margin: 0 0 3px;
    }
    .inv-strip__val {
        font-size: 18px;
        font-weight: 500;
        margin: 0;
        line-height: 1;
    }
    .inv-strip__val--green { color: #0F6E56; }
    .inv-strip__val--amber { color: #854F0B; }
    .inv-strip__val--coral { color: #993C1D; }
    .inv-strip__sub { font-size: 12px; color: #6b7280; margin: 4px 0 0; }

    /* ── Shared dash card ────────────────────────────────────── */
    .dash-card {
        background: #fff;
        border: 0.5px solid #e5e7eb;
        border-radius: 12px;
        overflow: hidden;
    }
    .dash-card__head {
        padding: .75rem 1.1rem;
        border-bottom: 0.5px solid #e5e7eb;
        background: #fafafa;
    }

    .inv-count-pill {
        display: inline-block;
        background: #f3f4f6;
        color: #6b7280;
        font-size: 11px;
        font-weight: 500;
        padding: 3px 10px;
        border-radius: 99px;
    }

    /* ── Inline search ───────────────────────────────────────── */
    .inv-search-wrap {
        position: relative;
        display: flex;
        align-items: center;
    }
    .inv-search-wrap svg {
        position: absolute;
        left: 8px;
        color: #9ca3af;
        pointer-events: none;
    }
    .inv-search-wrap input {
        border: 0.5px solid #e5e7eb;
        border-radius: 7px;
        padding: 5px 10px 5px 28px;
        font-size: 12px;
        color: #374151;
        background: #fff;
        outline: none;
        width: 180px;
        transition: border-color .15s, box-shadow .15s;
    }
    .inv-search-wrap input:focus {
        border-color: #185FA5;
        box-shadow: 0 0 0 3px rgba(24,95,165,.1);
    }
    .inv-search-wrap input::placeholder { color: #c4c4c4; }

    @media (max-width: 540px) {
        .dash-card__head { flex-wrap: wrap; gap: 8px; }
        .inv-search-wrap { width: 100%; }
        .inv-search-wrap input { width: 100%; }
    }

    /* ── Table ───────────────────────────────────────────────── */
    .inv-table { width: 100%; border-collapse: collapse; }

    .inv-table__head { background: #fafafa; border-bottom: 0.5px solid #e5e7eb; }
    .inv-th {
        padding: .65rem 1rem;
        font-size: 10px;
        font-weight: 500;
        color: #6b7280;
        text-transform: uppercase;
        letter-spacing: .07em;
        border: none;
        white-space: nowrap;
    }
    .inv-td {
        padding: .8rem 1rem;
        border: none;
        vertical-align: middle;
    }

    .inv-table__row { border-bottom: 0.5px solid #f3f4f6; transition: background .12s; }
    .inv-table__row:last-child { border-bottom: none; }

    /* Zebra stripe — even rows only, skip overdue rows */
    .inv-table__row:nth-child(even):not(.inv-table__row--overdue) { background: #fafafa; }
    .inv-table__row:hover:not(.inv-table__row--overdue) { background: #f3f4f6; }

    .inv-table__row--overdue { background: #FDF3F0; }
    .inv-table__row--overdue:hover { background: #FAECE7; }

    /* ── Invoice number chip ─────────────────────────────────── */
    .inv-no {
        display: inline-block;
        font-size: 11px;
        font-weight: 500;
        font-family: monospace;
        letter-spacing: .04em;
        background: #E6F1FB;
        color: #0C447C;
        padding: 3px 9px;
        border-radius: 6px;
    }

    /* ── Secondary text (month, etc.) ───────────────────────── */
    .inv-secondary-text {
        font-size: 12px;
        color: #6b7280;
    }

    /* ── Due date ────────────────────────────────────────────── */
    .inv-due         { font-size: 12px; color: #6b7280; }
    .inv-due--overdue { font-size: 12px; color: #993C1D; font-weight: 500; }

    /* ── Amount ──────────────────────────────────────────────── */
    .inv-amount {
        font-size: 13px;
        font-weight: 500;
        padding: 3px 10px;
        border-radius: 99px;
        white-space: nowrap;
        display: inline-block;
    }
    .inv-amount--paid    { background: #E1F5EE; color: #0F6E56; }
    .inv-amount--pending { background: #FAEEDA; color: #854F0B; }
    .inv-amount--overdue { background: #FAECE7; color: #993C1D; }

    /* ── Status badges ───────────────────────────────────────── */
    .inv-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11px;
        font-weight: 500;
        padding: 3px 9px;
        border-radius: 99px;
        white-space: nowrap;
    }
    .inv-badge--paid    { background: #E1F5EE; color: #0F6E56; }
    .inv-badge--pending { background: #FAEEDA; color: #854F0B; border: 0.5px solid #F5D9A8; }
    .inv-badge--overdue { background: #FAECE7; color: #993C1D; border: 0.5px solid #F5C4B3; }

    /* ── Action buttons ──────────────────────────────────────── */
    .inv-actions {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        flex-wrap: nowrap;
    }

    .inv-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        font-size: 12px;
        font-weight: 500;
        padding: 5px 12px;
        border-radius: 7px;
        text-decoration: none;
        white-space: nowrap;
        transition: background .15s, transform .12s, box-shadow .12s;
        cursor: pointer;
        border: none;
    }

    /* Ghost — Print */
    .inv-btn--ghost {
        background: #f3f4f6;
        color: #374151;
        border: 0.5px solid #e5e7eb;
    }
    .inv-btn--ghost:hover {
        background: #e5e7eb;
        color: #111827;
        text-decoration: none;
    }

    /* Receipt — proof of payment (paid rows) */
    .inv-btn--receipt {
        background: #E1F5EE;
        color: #0F6E56;
        border: 0.5px solid #A7DFC9;
    }
    .inv-btn--receipt:hover {
        background: #CFEEE1;
        color: #0B5A46 !important;
        text-decoration: none;
    }

    /* Pay Now — strong CTA */
    .inv-btn--pay {
        background: #185FA5;
        color: #fff;
        min-width: 84px;
        box-shadow: 0 2px 8px rgba(24,95,165,.2);
    }
    .inv-btn--pay:hover {
        background: #0F4A84;
        color: #fff !important;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(24,95,165,.3);
        text-decoration: none;
    }

    /* Pay Now — overdue variant (coral) */
    .inv-btn--pay-overdue {
        background: #993C1D;
        box-shadow: 0 2px 8px rgba(153,60,29,.2);
    }
    .inv-btn--pay-overdue:hover {
        background: #7A2C10;
        box-shadow: 0 4px 12px rgba(153,60,29,.3);
    }

    /* Paid label */
    .inv-paid-label {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 12px;
        font-weight: 500;
        color: #0F6E56;
        min-width: 84px;
        justify-content: flex-end;
    }

    /* ── Invoice item types label ───────────────────────────── */
    .inv-item-types {
        display: block;
        font-size: 11px;
        color: #9ca3af;
        margin-top: 2px;
        font-weight: 400;
    }
    /* ── Status filter tabs ─────────────────────────────────── */
    .inv-filter-tabs {
        display: flex;
        background: #f3f4f6;
        border-radius: 8px;
        padding: 3px;
        gap: 2px;
    }
    .inv-filter-tab {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        background: transparent;
        border: none;
        font-size: 12px;
        font-weight: 500;
        color: #6b7280;
        padding: 4px 12px;
        border-radius: 6px;
        cursor: pointer;
        transition: background .15s, color .15s;
        white-space: nowrap;
    }
    .inv-filter-tab--active {
        background: #fff;
        color: #111827;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
    }
    .inv-filter-tab__dot {
        width: 6px; height: 6px;
        border-radius: 50%;
        flex-shrink: 0;
    }
    .inv-filter-tab__dot--paid   { background: #1D9E75; }
    .inv-filter-tab__dot--unpaid { background: #854F0B; }

    /* ── Empty state ─────────────────────────────────────────── */
    .inv-empty {
        text-align: center;
        padding: 3rem 1rem;
        color: #9ca3af;
    }

    /* ── DataTables overrides ────────────────────────────────── */
    div.dataTables_wrapper { padding: 0; }

    /* Hide the default DT search — we use our own */
    div.dataTables_wrapper div.dataTables_filter { display: none; }

    div.dataTables_wrapper div.dataTables_length {
        padding: .75rem 1.25rem;
    }
    div.dataTables_wrapper div.dataTables_length select {
        border: 0.5px solid #e5e7eb;
        border-radius: 7px;
        padding: 5px 10px;
        font-size: 13px;
        color: #374151;
        outline: none;
        background: #fff;
        transition: border-color .15s, box-shadow .15s;
    }
    div.dataTables_wrapper div.dataTables_length select:focus {
        border-color: #185FA5;
        box-shadow: 0 0 0 3px rgba(24,95,165,.1);
    }

    /* Pagination */
    div.dataTables_wrapper div.dataTables_paginate { padding: .75rem 1.25rem; }
    /* Page buttons: the shared one-pill pager (common.layouts.datatable-style) styles them. A second set
       of rules here painted a grey box on the list item too, which flickered against the link's hover. */

    /* Info text */
    div.dataTables_wrapper div.dataTables_info {
        padding: .75rem 1.25rem;
        font-size: 12px;
        color: #9ca3af;
    }

    /* Sort icons */
    table.dataTable thead th.sorting::before,
    table.dataTable thead th.sorting::after,
    table.dataTable thead th.sorting_asc::after,
    table.dataTable thead th.sorting_desc::after {
        opacity: .35;
    }

    /* ── Responsive tweaks ───────────────────────────────────── */
    @media (max-width: 768px) {
        .inv-strip__divider--hide-sm   { display: none; }
        .inv-strip__item               { padding: .75rem 1rem; }
        .inv-strip__val                { font-size: 16px; }
        .inv-search-wrap input         { width: 130px; }
 
        /* Outstanding amount: show full-width below the three stats */
        .inv-strip__item--hide-sm {
            display: flex;
            flex-basis: 100%;
            max-width: 100%;
            border-top: 0.5px solid #e5e7eb;
        }
    }
</style>

{{-- Pay Upcoming / Advance Rent --}}
<style>
    .pur-modal .modal-content { border:none; border-radius:18px; overflow:hidden; box-shadow:0 24px 60px rgba(11,30,58,.28); }
    .pur-modal .modal-content { padding:0 !important; overflow:hidden; }
    .pur-head { display:flex; align-items:center; gap:12px; padding:18px 20px; color:#fff;
        background:linear-gradient(120deg,#0B1E3A 0%,#10294D 55%,#185FA5 100%); }
    .pur-head__ic { flex:none; width:40px; height:40px; border-radius:12px; display:grid; place-items:center; font-size:20px;
        background:rgba(255,255,255,.1); color:#FFD08A; }
    .pur-head__t { font-size:16px; font-weight:700; margin:0; color:#fff; line-height:1.25; }
    .pur-head__s { font-size:12.5px; color:#C9DAEE; margin:2px 0 0; }
    .pur-close { margin-left:auto; flex:none; width:36px; height:36px; border-radius:50%; border:1px solid rgba(255,255,255,.28);
        background:rgba(255,255,255,.12); color:#fff; display:grid; place-items:center; font-size:20px; line-height:1; padding:0; }
    .pur-close:hover, .pur-close:focus { background:rgba(255,255,255,.22); color:#fff; outline:none; }
    .pur-body { padding:18px 20px 6px; background:#fff; }
    .pur-quick { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:14px; }
    .pur-quick__l { font-size:12px; font-weight:600; color:#6b7280; margin-right:2px; }
    .pur-qbtn { border:1px solid #cfe0f3; background:#EAF3FC; color:#185FA5; font-size:12.5px; font-weight:600; padding:6px 13px;
        border-radius:999px; cursor:pointer; transition:background .13s, color .13s; }
    .pur-qbtn:hover { background:#185FA5; color:#fff; }
    .pur-qbtn--clear { background:#F4F6F9; border-color:#E2E6EC; color:#374151; }
    .pur-qbtn--clear:hover { background:#E9EDF2; color:#111827; }
    .pur-list { display:flex; flex-direction:column; gap:8px; }
    .pur-row { display:flex; align-items:center; justify-content:space-between; gap:12px; margin:0; padding:12px 14px;
        border:1.5px solid #e5e7eb; border-radius:12px; background:#fff; transition:border-color .13s, background .13s, box-shadow .13s; }
    .pur-row--available { cursor:pointer; }
    .pur-row--available:hover { border-color:#9CC3EE; background:#F7FAFE; }
    .pur-row.is-selected { border-color:#185FA5; background:#EAF3FC; box-shadow:0 0 0 3px rgba(24,95,165,.10); }
    .pur-row--paid, .pur-row--invoiced { background:#fafafa; cursor:default; }
    .pur-row__left { display:flex; align-items:center; gap:12px; min-width:0; flex:1 1 auto; }
    .pur-row__name { min-width:0; }
    .pur-check { position:absolute; opacity:0; pointer-events:none; }
    .pur-tick { flex:none; width:22px; height:22px; border-radius:7px; border:1.5px solid #cbd5e1; background:#fff; display:grid; place-items:center;
        color:transparent; font-size:14px; transition:all .13s; }
    .pur-row.is-selected .pur-tick { background:#185FA5; border-color:#185FA5; color:#fff; }
    .pur-tick--static { border-color:transparent; background:transparent; }
    .pur-row__month { font-size:14.5px; font-weight:650; color:#111827; line-height:1.2; }
    .pur-row__year { font-size:11.5px; color:#9ca3af; font-weight:500; margin-left:5px; }
    .pur-row--paid .pur-row__month, .pur-row--invoiced .pur-row__month { color:#6b7280; }
    .pur-row__right { display:flex; align-items:center; gap:10px; flex:none; }
    .pur-row__amt { font-variant-numeric:tabular-nums; font-size:13.5px; font-weight:600; color:#374151; }
    .pur-badge { font-size:11px; font-weight:650; padding:3px 10px; border-radius:99px; white-space:nowrap; display:inline-flex; align-items:center; gap:4px; }
    .pur-badge--paid { background:#E1F5EE; color:#0F6E56; }
    .pur-badge--ready { background:#FAEEDA; color:#854F0B; }
    .pur-btn-pay { font-size:11.5px; font-weight:650; padding:4px 12px; border-radius:99px; text-decoration:none; white-space:nowrap;
        background:#185FA5; color:#fff; }
    .pur-btn-pay:hover { background:#0F4A84; color:#fff !important; }
    .pur-how { display:flex; gap:10px; margin:14px 0 6px; padding:12px 14px; border-radius:12px; background:#f8fafc; border:1px solid #eef2f6;
        font-size:12px; color:#4b5563; line-height:1.5; }
    .pur-how i { flex:none; font-size:18px; color:#185FA5; margin-top:1px; }
    .pur-foot { position:sticky; bottom:0; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;
        padding:14px 20px; background:#fff; border-top:1px solid #e5e7eb; }
    .pur-sum { display:flex; flex-direction:column; line-height:1.2; }
    .pur-sum__n { font-size:11.5px; color:#6b7280; font-weight:600; }
    .pur-sum strong { font-size:18px; color:#0B1E3A; font-variant-numeric:tabular-nums; }
    .pur-sum__due { font-size:11.5px; color:#854F0B; font-weight:600; margin-top:2px; }
    .pur-actions { display:flex; gap:8px; }
    .pur-go[disabled] { opacity:.45; cursor:not-allowed; }
    @media (max-width:575.98px) {
        .pur-modal .modal-dialog { margin:0; max-width:none; min-height:100%; align-items:flex-end; }
        .pur-modal .modal-content { border-radius:20px 20px 0 0; }
        .pur-actions { width:100%; } .pur-actions > * { flex:1; justify-content:center; }
        /* Phones: the year sits under the month so a row never squeezes the name into the amount. */
        .pur-row__year { display:block; margin-left:0; margin-top:2px; }
        .pur-row__right { gap:8px; }
    }
</style>
<div class="modal fade pur-modal" id="payUpcomingModal" tabindex="-1" aria-labelledby="payUpcomingLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form action="{{ route('tenant.invoice.pay.upcoming') }}" method="POST" id="purForm" style="display:contents;">
                @csrf
                <div class="pur-head">
                    <span class="pur-head__ic"><i class="ri-calendar-check-line"></i></span>
                    <div>
                        <h5 class="pur-head__t" id="payUpcomingLabel">{{ __('Pay rent ahead') }}</h5>
                        <p class="pur-head__s">{{ __('Choose the months you\'d like to cover') }}</p>
                    </div>
                    <button type="button" class="pur-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"><i class="ri-close-line"></i></button>
                </div>
                <div class="modal-body pur-body">
                    @if (empty($upcomingRentMonths))
                        <p style="font-size:13px;color:#6b7280;line-height:1.6;margin:0 0 12px;">
                            {{ __('Advance rent payment isn\'t available for your unit — it applies to monthly-rent units. Please contact your landlord.') }}
                        </p>
                    @else
                        @php $purAvail = collect($upcomingRentMonths)->where('state', 'available')->count(); @endphp
                        @if ($purAvail > 0)
                        <div class="pur-quick">
                            <span class="pur-quick__l">{{ __('Quick pick') }}</span>
                            @foreach ([1, 2, 3, 6] as $q)
                                @if ($purAvail >= $q)
                                    <button type="button" class="pur-qbtn" data-pick="{{ $q }}">{{ $q }} {{ \Illuminate\Support\Str::plural(__('month'), $q) }}</button>
                                @endif
                            @endforeach
                            <button type="button" class="pur-qbtn pur-qbtn--clear" data-pick="0">{{ __('Clear') }}</button>
                        </div>
                        @endif
                        <div class="pur-list">
                            @foreach ($upcomingRentMonths as $month)
                                @php $mDate = \Carbon\Carbon::parse($month['period']); @endphp
                                <label class="pur-row pur-row--{{ $month['state'] }}">
                                    <span class="pur-row__left">
                                        @if ($month['state'] === 'available')
                                            <input type="checkbox" name="periods[]" value="{{ $month['period'] }}" class="pur-check" data-amount="{{ $month['amount'] }}">
                                            <span class="pur-tick"><i class="ri-check-line"></i></span>
                                        @elseif ($month['state'] === 'paid')
                                            <span class="pur-tick pur-tick--static" style="color:#0F6E56"><i class="ri-checkbox-circle-fill"></i></span>
                                        @else
                                            <span class="pur-tick pur-tick--static" style="color:#854F0B"><i class="ri-file-list-3-line"></i></span>
                                        @endif
                                        <span class="pur-row__name">
                                            <span class="pur-row__month">{{ $mDate->format('F') }}</span><span class="pur-row__year">{{ $mDate->format('Y') }}</span>
                                        </span>
                                    </span>
                                    <span class="pur-row__right">
                                        <span class="pur-row__amt">{{ currencyPrice($month['amount']) }}</span>
                                        @if ($month['state'] === 'paid')
                                            <span class="pur-badge pur-badge--paid">{{ __('Paid') }}</span>
                                        @elseif ($month['state'] === 'waived')
                                            {{-- The landlord deleted this month's invoice: waived, nothing to pay. --}}
                                            <span class="pur-badge pur-badge--ready">{{ __('Waived') }}</span>
                                        @elseif ($month['state'] === 'invoiced')
                                            {{-- Already invoiced and unpaid: shown for the full picture; paying it is the tenant's separate choice. --}}
                                            <span class="pur-badge pur-badge--ready" title="{{ __('Already invoiced. Pay it from your invoice list if you want to.') }}">{{ __('Due') }}</span>
                                        @endif
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        <div class="pur-how">
                            <i class="ri-information-line"></i>
                            <span>{{ __('We prepare one invoice for each month you pick, then you pay exactly those in one M-Pesa prompt. Nothing is charged until you confirm on your phone.') }}</span>
                        </div>
                    @endif
                </div>
                <div class="pur-foot">
                    @php $purDue = isset($bundleRows) ? \App\Services\Payment\RentBundleService::charge($bundleRows) : 0; @endphp
                    @if (!empty($upcomingRentMonths))
                        <div class="pur-sum">
                            <span class="pur-sum__n" id="purCount">{{ __('No months selected') }}</span>
                            <strong id="purTotal"
                                    data-symbol="{{ getCurrencySymbol() }}"
                                    data-placement="{{ getCurrencyPlacement() }}"
                                    data-one="{{ __('1 month selected') }}"
                                    data-many="{{ __(':n months selected') }}"
                                    data-none="{{ __('No months selected') }}">{{ currencyPrice(0) }}</strong>
                            @if ($purDue > 0)
                                <span class="pur-sum__due">{{ __('You also have :amount due. It isn\'t added here.', ['amount' => currencyPrice($purDue)]) }}</span>
                            @endif
                        </div>
                    @endif
                    <div class="pur-actions">
                        @if ($purDue > 0)
                            {{-- Nothing new to prepare? Pay what's already due straight from the table. --}}
                            <button type="button" class="inv-btn inv-btn--ghost" data-bs-dismiss="modal"
                                    onclick="setTimeout(function () { var c = document.getElementById('payBundle'); if (c) c.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 350)">{{ __('Pay what\'s due') }}</button>
                        @else
                            <button type="button" class="inv-btn inv-btn--ghost" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        @endif
                        @if (!empty($upcomingRentMonths))
                            <button type="submit" class="inv-btn inv-btn--pay pur-go" id="purGo" disabled>{{ __('Prepare & pay') }}</button>
                        @endif
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

@endsection

@push('style')
    @include('common.layouts.datatable-style')
@endpush

@push('script')
    @include('common.layouts.datatable-script')
    <script src="{{ asset('/') }}assets/js/pages/alldatatables.init.js"></script>
    @if (isset($bundleRows) && $bundleRows->isNotEmpty())
        <script src="{{ asset('assets/js/custom/pay-bundle.js') }}?v={{ @filemtime(public_path('assets/js/custom/pay-bundle.js')) }}"></script>
        @if (session('bundle_focus'))
            <script>document.addEventListener('DOMContentLoaded', function () { var c = document.getElementById('payBundle'); if (c) setTimeout(function () { c.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 300); });</script>
        @endif
    @endif
    <script>
        (function () {
            // Pay-ahead modal: live selection summary, quick-picks ("first N available months"), and a
            // preselect handed over by the dashboard tile (?months=N).
            var totalEl = document.getElementById('purTotal');
            if (!totalEl) return;
            var symbol    = totalEl.getAttribute('data-symbol') || '';
            var placement = totalEl.getAttribute('data-placement') || 'before';
            var countEl   = document.getElementById('purCount');
            var goBtn     = document.getElementById('purGo');
            var checks    = Array.prototype.slice.call(document.querySelectorAll('.pur-check'));
            function fmt(n) {
                var s = Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                return placement === 'after' ? (s + ' ' + symbol) : (symbol + s);
            }
            function recalc() {
                var total = 0, n = 0;
                checks.forEach(function (c) {
                    var on = c.checked;
                    c.closest('.pur-row').classList.toggle('is-selected', on);
                    if (on) { n++; total += parseFloat(c.getAttribute('data-amount')) || 0; }
                });
                totalEl.textContent = fmt(total);
                countEl.textContent = n === 0 ? totalEl.getAttribute('data-none')
                    : (n === 1 ? totalEl.getAttribute('data-one') : totalEl.getAttribute('data-many').replace(':n', n));
                if (goBtn) goBtn.disabled = n === 0;
            }
            function pickFirst(n) {
                checks.forEach(function (c, i) { c.checked = i < n; });
                recalc();
            }
            checks.forEach(function (c) { c.addEventListener('change', recalc); });
            document.querySelectorAll('.pur-qbtn').forEach(function (b) {
                b.addEventListener('click', function () { pickFirst(parseInt(b.getAttribute('data-pick'), 10) || 0); });
            });
            window.purPickFirst = pickFirst;
            if (window.__purPreselect) pickFirst(window.__purPreselect);
            else recalc();
        })();
    </script>

    @if (empty($tenancyEnded))
    {{-- Deep-link from the dashboard "Pay your rent ahead" pointer opens the modal straight away —
         but only when paying ahead is actually available (not ownerless, not moving out). --}}
    @if (empty($tenancyEnded) && empty($ownerless) && empty($activeNotice))
    <script>
        (function () {
            try {
                var params = new URLSearchParams(window.location.search);
                if (params.get('pay_ahead') !== '1') return;
                // ?months=N (from a dashboard quick-pick) → that many months arrive already ticked.
                var m = parseInt(params.get('months'), 10);
                // The modal's own script (above) has already run, so call its picker directly; the
                // variable is only a fallback for a different script order.
                if (m > 0) {
                    window.__purPreselect = m;
                    if (typeof window.purPickFirst === 'function') window.purPickFirst(m);
                }
                var el = document.getElementById('payUpcomingModal');
                if (el && window.bootstrap && bootstrap.Modal) {
                    new bootstrap.Modal(el).show();
                }
            } catch (e) {}
        })();
    </script>
    @endif
    @endif

    {{-- Notice-to-vacate: flag an early date + submit --}}
    <script>
        (function () {
            var dateEl = document.getElementById('vacateDate');
            if (!dateEl) return;
            var earliest = dateEl.getAttribute('data-earliest');
            var warnEl   = document.getElementById('vacateWarn');
            var submitEl = document.getElementById('vacateSubmit');
            var storeUrl = @json(route('tenant.vacation-notice.store'));

            function checkEarly() {
                warnEl.style.display = (dateEl.value && earliest && dateEl.value < earliest) ? 'block' : 'none';
            }
            dateEl.addEventListener('change', checkEarly);
            dateEl.addEventListener('input', checkEarly);

            submitEl.addEventListener('click', function () {
                var date = dateEl.value;
                if (!date) { if (window.toastr) toastr.error('{{ __('Choose a move-out date.') }}'); return; }
                submitEl.disabled = true;
                $.ajax({
                    url: storeUrl,
                    type: 'POST',
                    data: { intended_move_out_date: date, message: document.getElementById('vacateMsg').value || '' },
                    success: function (res) {
                        if (window.toastr) toastr.success(res.message || '{{ __('Notice sent.') }}');
                        setTimeout(function () { window.location.reload(); }, 900);
                    },
                    error: function (xhr) {
                        submitEl.disabled = false;
                        var msg = (xhr.responseJSON && (xhr.responseJSON.message || xhr.responseJSON.error)) || '{{ __('Could not send your notice.') }}';
                        if (window.toastr) toastr.error(msg);
                    }
                });
            });
        })();
    </script>

    {{-- Remind the landlord to finalize (Close Tenant) once the move-out date has passed --}}
    <script>
        (function () {
            var btn = document.getElementById('remindCloseBtn');
            if (!btn) return;
            var url = @json(route('tenant.vacation-notice.remind'));
            btn.addEventListener('click', function () {
                btn.disabled = true;
                $.ajax({
                    url: url, type: 'POST', data: {},
                    success: function (res) {
                        if (window.toastr) toastr.success(res.message || '{{ __('Your landlord has been reminded.') }}');
                        // Keep it disabled — throttled to once per 24h server-side.
                    },
                    error: function (xhr) {
                        btn.disabled = false;
                        var msg = (xhr.responseJSON && (xhr.responseJSON.message || xhr.responseJSON.error)) || '{{ __('Could not send the reminder.') }}';
                        if (window.toastr) toastr.error(msg);
                    }
                });
            });
        })();
    </script>

    {{-- Deposit settlement: confirm receipt / raise a concern --}}
    <script>
        (function () {
            var actions = document.querySelector('.inv-settle__actions');
            if (!actions) return;
            var url = actions.getAttribute('data-respond-url');

            function send(action, note) {
                $.ajax({
                    url: url, type: 'POST', data: { action: action, note: note || '' },
                    success: function (res) {
                        if (window.toastr) toastr.success(res.message || '{{ __('Done') }}');
                        setTimeout(function () { window.location.reload(); }, 900);
                    },
                    error: function (xhr) {
                        var m = (xhr.responseJSON && (xhr.responseJSON.message || xhr.responseJSON.error)) || '{{ __('Something went wrong.') }}';
                        if (window.toastr) toastr.error(m);
                    }
                });
            }

            document.getElementById('dsConfirm').addEventListener('click', function () {
                if (window.csConfirm) {
                    csConfirm({
                        title: '{{ __('Confirm receipt?') }}',
                        message: '{{ __('Confirm you have received this deposit refund from your landlord.') }}',
                        confirmText: '{{ __('Yes, I received it') }}', cancelText: '{{ __('Cancel') }}'
                    }).then(function (ok) { if (ok) send('confirm'); });
                } else if (confirm('{{ __('Confirm you received this refund?') }}')) { send('confirm'); }
            });

            var disputeSubmit = document.getElementById('disputeSubmit');
            if (disputeSubmit) {
                disputeSubmit.addEventListener('click', function () {
                    var note = (document.getElementById('disputeNote').value || '').trim();
                    if (!note) { if (window.toastr) toastr.error('{{ __('Please describe your concern.') }}'); return; }
                    disputeSubmit.disabled = true;
                    send('dispute', note);
                });
            }
        })();
    </script>
@endpush