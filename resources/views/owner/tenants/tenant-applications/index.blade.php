@extends('owner.layouts.app')

@section('content')

<style>
/* ── Design Tokens ──────────────────────────────────────────────────── */
:root {
    --blue:         #185FA5;
    --blue-hover:   #0F4A84;
    --blue-light:   #E6F1FB;
    --blue-border:  #B5D4F4;
    --blue-faint:   #185ea56e;
    --blue-ghost:   #185ea51c;
    --green:        #1D9E75;
    --green-dark:   #0F6E56;
    --green-light:  #E1F5EE;
    --amber:        #854F0B;
    --amber-light:  #FAEEDA;
    --amber-border: #F5D9A8;
    --red:          #993C1D;
    --red-light:    #FAECE7;
    --red-border:   #f0b5a5;
    --gray-900:     #111827;
    --gray-800:     #1f2937;
    --gray-700:     #374151;
    --gray-500:     #6b7280;
    --gray-400:     #9ca3af;
    --gray-200:     #e5e7eb;
    --gray-100:     #f3f4f6;
    --gray-50:      #fafafa;
    --white:        #ffffff;
}

/* ── Buttons ────────────────────────────────────────────────────────── */
.ta-btn {
    display: inline-flex; align-items: center; justify-content: center;
    gap: 6px; font-size: 12px; font-weight: 500; padding: 8px 16px;
    border-radius: 7px; border: none; cursor: pointer;
    transition: all .13s; text-decoration: none; line-height: 1; width: 100%;
}
.ta-btn-primary { background: var(--blue); color: var(--white); }
.ta-btn-primary:hover { background: var(--blue-hover); transform: translateY(-1px); color: var(--white); }
.ta-btn-danger  { background: var(--red-light); color: var(--red); border: 0.5px solid var(--red-border); }
.ta-btn-danger:hover  { background: #fee2e2; color: #b91c1c; border-color: #b91c1c; }
.ta-btn-ghost   { background: var(--gray-100); color: var(--gray-700); border: 0.5px solid var(--gray-200); }
.ta-btn-ghost:hover   { background: var(--gray-200); }
.ta-btn-sm { padding: 6px 12px; font-size: 11px; }

/* ── Application Card ───────────────────────────────────────────────── */
.ta-card {
    background: var(--white);
    border: 0.5px solid var(--blue-faint);
    border-radius: 12px; overflow: hidden;
    box-shadow: 0 4px 12px rgba(0,0,0,.04), 0 0 0 1px rgba(24,95,165,.05), 0 6px 18px rgba(24,95,165,.06);
    transition: all .25s ease;
    display: flex; flex-direction: column; height: 100%;
}
.ta-card:hover {
    border-color: var(--blue); transform: translateY(-3px);
    box-shadow: 0 10px 25px rgba(0,0,0,.06), 0 0 0 1px rgba(24,95,165,.12), 0 12px 30px rgba(24,95,165,.18);
}
.ta-card-head {
    display: flex; align-items: center; gap: 12px;
    padding: 16px 20px 14px; border-bottom: 0.5px solid var(--gray-200);
    background: var(--gray-50);
}
.ta-avatar {
    width: 44px; height: 44px; min-width: 44px; border-radius: 10px;
    background: var(--blue-light); border: 2px solid var(--blue-border);
    display: flex; align-items: center; justify-content: center;
    font-size: 15px; font-weight: 600; color: var(--blue); text-transform: uppercase;
}
.ta-applicant-name {
    font-size: 15px; font-weight: 600; color: var(--blue); margin: 0 0 2px;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.ta-applicant-meta { font-size: 11px; color: var(--gray-400); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.ta-badge {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: 11px; font-weight: 500; padding: 3px 9px;
    border-radius: 99px; white-space: nowrap; margin-left: auto; flex-shrink: 0;
}
.ta-badge-pending  { background: var(--amber-light); color: var(--amber); border: 0.5px solid var(--amber-border); }
.ta-badge-accepted { background: var(--green-light); color: var(--green-dark); }
.ta-badge-rejected { background: var(--red-light);   color: var(--red); }

.ta-card-body { padding: 16px 20px; flex: 1; }

.ta-section-label {
    font-size: 10px; font-weight: 500; text-transform: uppercase;
    letter-spacing: .07em; color: var(--gray-400); margin-bottom: 10px; margin-top: 4px;
    display: flex; align-items: center; gap: 6px;
}
.ta-section-label::after { content: ''; flex: 1; height: 0.5px; background: var(--gray-200); }

.ta-info-row {
    display: flex; align-items: flex-start; gap: 8px;
    padding: 7px 0; border-bottom: 0.5px solid var(--gray-100); font-size: 12.5px;
}
.ta-info-row:last-child { border-bottom: none; }
.ta-info-label { font-size: 11px; font-weight: 500; color: var(--gray-400); min-width: 90px; flex-shrink: 0; }
.ta-info-value { font-size: 12.5px; font-weight: 500; color: var(--gray-700); word-break: break-word; }
.ta-info-value.mono {
    font-family: monospace; font-size: 11px; color: #0C447C;
    background: var(--blue-light); border: 0.5px solid var(--blue-border);
    padding: 2px 7px; border-radius: 5px;
}
.ta-rent-pill {
    display: inline-block; font-size: 13px; font-weight: 600; padding: 3px 10px;
    border-radius: 99px; background: var(--green-light); color: var(--green-dark); white-space: nowrap;
}
.ta-card.ta-card--locked { height: auto; }
.ta-card--locked .ta-blur { filter: blur(5px); user-select: none; pointer-events: none; }
.ta-locked-pill { font-size: 11px; font-weight: 600; color: #A32D2D; background: #FDF3F3; border: 0.5px solid #F2C6C6; border-radius: 99px; padding: 3px 10px; white-space: nowrap; }
.ta-locked-body { position: relative; margin-top: 2px; }
.ta-locked-overlay { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; }
.ta-locked-overlay span { display: inline-flex; align-items: center; gap: 8px; background: #fff; border: 1px solid #cfe0f2; border-radius: 99px; padding: 8px 14px; font-size: 12.5px; font-weight: 600; color: #134d86; box-shadow: 0 4px 14px rgba(15,23,42,.08); text-align: center; }
.ta-locked-view { justify-content: center; text-decoration: none; width: 100%; }
.ta-card-footer {
    padding: 14px 20px 18px; border-top: 0.5px solid var(--gray-200);
    background: var(--gray-50); display: flex; flex-direction: column; gap: 8px;
}

/* ── Summary Strip ──────────────────────────────────────────────────── */
.ta-summary-strip {
    display: flex; align-items: stretch; border: 0.5px solid var(--gray-200);
    border-radius: 12px; background: var(--white); overflow: hidden;
    margin-bottom: 24px; flex-wrap: wrap;
}
.ta-strip-item {
    flex: 1; min-width: 100px; padding: 14px 20px;
    display: flex; align-items: center; gap: 10px;
    border-right: 0.5px solid var(--gray-200);
}
.ta-strip-item:last-child { border-right: none; }
.ta-strip-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
.ta-strip-label { font-size: 10px; font-weight: 500; text-transform: uppercase; letter-spacing: .07em; color: var(--gray-400); margin-bottom: 2px; }
.ta-strip-value { font-size: 18px; font-weight: 600; color: var(--gray-900); line-height: 1; }

/* ── Filter Tabs ────────────────────────────────────────────────────── */
.ta-filter-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 24px; }
.ta-filter-tabs { display: flex; background: var(--gray-100); border-radius: 8px; padding: 3px; gap: 2px; }
.ta-tab {
    font-size: 12px; font-weight: 500; color: var(--gray-500);
    padding: 5px 14px; border-radius: 6px; cursor: pointer;
    border: none; background: transparent; transition: all .13s;
    display: flex; align-items: center; gap: 5px;
}
.ta-tab.active { background: var(--white); color: var(--gray-900); box-shadow: 0 1px 3px rgba(0,0,0,.08); }
.ta-tab-dot { width: 6px; height: 6px; border-radius: 50%; flex-shrink: 0; }

/* ── Empty State ────────────────────────────────────────────────────── */
.ta-empty { text-align: center; padding: 60px 20px; color: var(--gray-400); }
.ta-empty-icon {
    width: 64px; height: 64px; border-radius: 16px; background: var(--gray-100);
    display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;
}
.ta-empty h5 { font-size: 15px; font-weight: 600; color: var(--gray-700); margin-bottom: 6px; }
.ta-empty p  { font-size: 13px; color: var(--gray-400); }

/* ── Modals ─────────────────────────────────────────────────────────── */
.ta-modal .modal-content {
    border-radius: 14px; border: none;
    box-shadow: 0 20px 60px rgba(0,0,0,.18); overflow: hidden;
}
.ta-modal .modal-header {
    background: var(--gray-50); border-bottom: 0.5px solid var(--gray-200);
    padding: 16px 20px 14px; display: flex; align-items: flex-start; gap: 12px;
}
.ta-modal .modal-eyebrow {
    font-size: 10px; font-weight: 500; text-transform: uppercase;
    letter-spacing: .07em; color: var(--gray-400); margin-bottom: 3px;
}
.ta-modal .modal-title { font-size: 15px; font-weight: 600; color: var(--gray-900); margin: 0; }
.ta-modal .ta-modal-close {
    width: 30px; height: 30px; border-radius: 7px; background: var(--gray-100);
    border: 0.5px solid var(--gray-200); display: flex; align-items: center;
    justify-content: center; cursor: pointer; transition: all .13s; color: var(--gray-500);
    padding: 0; margin-left: auto; flex-shrink: 0;
}
.ta-modal .ta-modal-close:hover { background: var(--gray-200); }
.ta-modal .modal-body  { padding: 20px; }
.ta-modal .modal-footer {
    background: var(--gray-50); border-top: 0.5px solid var(--gray-200);
    padding: 14px 20px; display: flex; align-items: center; gap: 10px;
}

/* ── Form elements inside modals ────────────────────────────────────── */
.ta-form-label {
    display: block; font-size: 10px; font-weight: 500;
    text-transform: uppercase; letter-spacing: .07em; color: var(--gray-400); margin-bottom: 8px;
}
.ta-form-control {
    width: 100%; border: 0.5px solid var(--gray-200); border-radius: 7px;
    padding: 8px 12px; font-size: 13px; color: var(--gray-700); outline: none;
    background: var(--white); transition: all .15s; font-family: inherit;
    appearance: none; -webkit-appearance: none;
}
.ta-form-control:focus { border-color: var(--blue); box-shadow: 0 0 0 3px rgba(24,95,165,.1); }
.ta-form-control::placeholder { color: var(--gray-400); }
.ta-form-control:disabled { background: var(--gray-50); color: var(--gray-500); cursor: not-allowed; }
select.ta-form-control {
    background-image: url("data:image/svg+xml,%3Csvg width='12' height='12' viewBox='0 0 12 12' fill='none' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M2 4L6 8L10 4' stroke='%239ca3af' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center; padding-right: 30px;
}
.ta-form-group { margin-bottom: 16px; }
.ta-form-row   { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }

/* Info block inside assign modal */
.ta-assign-info {
    background: var(--blue-light); border: 0.5px solid var(--blue-border);
    border-radius: 8px; padding: 12px 14px; margin-bottom: 18px;
    font-size: 12.5px; color: var(--gray-800);
}
.ta-assign-info strong { color: var(--blue); }

/* Optional fields toggle */
.ta-optional-toggle {
    display: flex; align-items: center; gap: 6px; cursor: pointer;
    font-size: 11px; font-weight: 500; color: var(--blue);
    background: none; border: none; padding: 0; margin-bottom: 14px;
}
.ta-optional-section { display: none; }
.ta-optional-section.open { display: block; }

/* ── Screening + agreement pipeline blocks ──────────────────────────── */
.ta-badge-awaiting { background: var(--blue-light); color: var(--blue); border: 0.5px solid var(--blue-border); }
.ta-claim-note { width: 100%; font-size: 12.5px; line-height: 1.5; color: #0C447C; background: var(--blue-light); border: 0.5px solid var(--blue-border); border-radius: 10px; padding: 10px 12px; }
.ta-claim-note strong { display: block; margin-bottom: 2px; }
.ta-claim-note--warn { color: #993C1D; background: #FAECE7; border-color: #E8C4B8; }
.ta-claim-note--hold { color: #7C4A03; background: #FFFAEF; border-color: #F3D9A4; margin-bottom: 8px; }
.ta-claim-sent { display: block; margin-top: 4px; color: #5F6B7A; }
.ta-pipe {
    border: 0.5px solid var(--gray-200); border-radius: 9px; padding: 10px 12px;
    background: var(--gray-50); font-size: 12px; color: var(--gray-700); margin-top: 6px;
}
.ta-pipe-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ta-pipe .ta-btn { width: auto; }
.ta-score {
    display: inline-flex; align-items: center; justify-content: center; min-width: 38px; height: 26px;
    padding: 0 8px; border-radius: 7px; font-weight: 700; font-size: 13px;
    background: var(--blue-light); color: var(--blue); border: 0.5px solid var(--blue-border);
}
.ta-muted { color: var(--gray-500); font-size: 11.5px; }
.ta-pipe-warn { background: var(--amber-light); border-color: var(--amber-border); color: var(--amber); }
.ta-pipe-bad  { background: var(--red-light); border-color: var(--red-border); color: var(--red); }
/* Premium screening panel — brand "dusk" duotone: midnight navy + sunset amber + electric cyan */
.ta-scr {
    position: relative; overflow: hidden; margin-top: 14px; padding: 14px 14px 13px; border-radius: 12px;
    color: #E6EEF8; font-size: 12px;
    background:
        radial-gradient(120% 90% at 100% 120%, rgba(239, 140, 52, .38) 0%, rgba(239, 140, 52, 0) 55%),
        radial-gradient(90% 70% at 0% -10%, rgba(56, 189, 248, .16) 0%, rgba(56, 189, 248, 0) 60%),
        linear-gradient(155deg, #0B1E3A 0%, #10294D 55%, #1A2F52 100%);
    border: 1px solid rgba(231, 163, 57, .35);
    box-shadow: 0 6px 18px -8px rgba(11, 30, 58, .55), inset 0 1px 0 rgba(255, 255, 255, .06);
}
.ta-scr::before { /* diagonal LED light beam */
    content: ""; position: absolute; top: -40%; left: -30%; width: 60%; height: 180%;
    background: linear-gradient(90deg, rgba(56, 189, 248, 0), rgba(56, 189, 248, .10), rgba(56, 189, 248, 0));
    transform: rotate(25deg); pointer-events: none;
}
.ta-scr > * { position: relative; }
.ta-scr-head { display: flex; align-items: center; gap: 10px; }
.ta-scr-emblem {
    flex-shrink: 0; width: 32px; height: 32px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center;
    font-size: 18px; color: #1A1206; background: linear-gradient(135deg, #FFD08A 0%, #E7A339 45%, #EF7B2D 100%);
    box-shadow: 0 0 0 3px rgba(231, 163, 57, .18), 0 4px 12px -2px rgba(239, 123, 45, .55);
}
.ta-scr-title { font-weight: 700; font-size: 13px; letter-spacing: .2px; color: #fff; }
.ta-scr-sub { font-size: 10.5px; color: #7DD3FC; letter-spacing: .2px; }
.ta-scr-stamp {
    margin-left: auto; flex-shrink: 0; display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 99px;
    font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px;
    color: #FFD08A; background: rgba(231, 163, 57, .14); border: 1px solid rgba(231, 163, 57, .45);
}
.ta-scr-text { color: #C4D3E6; line-height: 1.5; }
.ta-scr-meta { color: #8CA3C0; font-size: 10.5px; margin-top: 5px; }
.ta-scr-headline { font-weight: 700; font-size: 13.5px; color: #fff; margin-bottom: 3px; }
.ta-scr-cta {
    width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 10px 14px;
    border: none; border-radius: 9px; cursor: pointer; font-weight: 700; font-size: 13px; letter-spacing: .2px; color: #1A1206;
    background: linear-gradient(100deg, #FFD08A 0%, #E7A339 40%, #EF7B2D 100%);
    box-shadow: 0 6px 16px -6px rgba(239, 123, 45, .75), inset 0 1px 0 rgba(255, 255, 255, .45);
    transition: transform .15s ease, box-shadow .15s ease, filter .15s ease;
}
.ta-scr-cta:hover { transform: translateY(-1px); filter: brightness(1.05); box-shadow: 0 10px 22px -8px rgba(239, 123, 45, .85), inset 0 1px 0 rgba(255,255,255,.5); }
.ta-scr-cta:disabled { opacity: .6; cursor: wait; transform: none; }
.ta-scr-cta .iconify { font-size: 16px; }
.ta-scr-result { display: flex; align-items: center; gap: 14px; margin-top: 12px; animation: taScrIn .5s ease both; }
@keyframes taScrIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }
/* score ring — colour by band */
.ta-scr-ring {
    --c: #38BDF8; flex-shrink: 0; width: 74px; height: 74px; border-radius: 50%; padding: 5px;
    background: conic-gradient(var(--c) calc(var(--pct) * 1%), rgba(255, 255, 255, .10) 0);
    box-shadow: 0 0 18px -4px var(--c);
}
.ta-scr-ring-inner {
    width: 100%; height: 100%; border-radius: 50%; background: #0D2244;
    display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1;
}
.ta-scr-num { font-size: 22px; font-weight: 800; color: #fff; }
.ta-scr-of { font-size: 9.5px; color: #8CA3C0; margin-top: 2px; }
.ta-scr-band {
    --c: #38BDF8; display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px 3px 4px; border-radius: 99px;
    font-weight: 700; font-size: 12px; color: var(--c); background: color-mix(in srgb, var(--c) 14%, transparent);
    border: 1px solid color-mix(in srgb, var(--c) 45%, transparent); margin-bottom: 6px;
}
.ta-scr-band b {
    display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%;
    background: var(--c); color: #0B1E3A; font-size: 11px;
}
.band-excellent { --c: #34D399; } .band-good { --c: #38BDF8; } .band-fair { --c: #FBBF24; }
.band-poor { --c: #FB923C; } .band-high_risk { --c: #F87171; } .band-unrated { --c: #94A3B8; }
.ta-scr-fresh {
    flex-shrink: 0; width: 56px; height: 56px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
    font-size: 26px; color: #7DD3FC; background: rgba(56, 189, 248, .10); border: 1px solid rgba(56, 189, 248, .40);
    box-shadow: 0 0 18px -4px rgba(56, 189, 248, .7);
}
.ta-scr-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.ta-scr-chip {
    display: inline-flex; align-items: center; gap: 4px; padding: 2px 9px; border-radius: 99px; font-size: 10.5px; font-weight: 600;
    color: #C4D3E6; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .14);
}
.ta-scr-chip.ok { color: #6EE7B7; background: rgba(52, 211, 153, .12); border-color: rgba(52, 211, 153, .40); }
.ta-check {
    display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 9px;
    border: 0.5px solid var(--blue-border); background: var(--blue-ghost); margin-bottom: 16px; cursor: pointer;
}
.ta-check input { margin-top: 3px; accent-color: var(--blue); }
.ta-check strong { display: block; font-size: 13px; color: var(--gray-900); }
.ta-check span { font-size: 12px; color: var(--gray-500); }
/* Payment stage (auto-booking G1) — payment, not the signature, secures the unit */
.ta-badge-paying { background: #E1F5EE; color: #0F6E56; border: 0.5px solid #9FE1CB; }
.ta-pipe-pay { background: #F2FBF7; border-color: #9FE1CB; color: #0F6E56; }
.ta-pay-steps { display: flex; gap: 6px; flex-wrap: wrap; margin: 2px 0 8px; }
.ta-pay-step { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 99px; background: #fff; border: 0.5px solid #9FE1CB; color: #0F6E56; }
.ta-pay-step.is-next { background: #0F6E56; color: #fff; border-color: #0F6E56; }
.ta-pay-amt { font-size: 18px; font-weight: 800; color: #0B3D2E; line-height: 1.1; }
.ta-pay-lines { margin: 4px 0 6px; }
.ta-pay-lines div { display: flex; justify-content: space-between; gap: 8px; font-size: 11.5px; color: #37675A; }
.ta-firstmonth { display: flex; flex-direction: column; align-items: stretch; gap: 6px; margin: 0 0 14px; }
.ta-firstmonth-title { font-size: 12.5px; font-weight: 700; color: var(--gray-900); }
.ta-fm-opt { display: flex; gap: 8px; align-items: flex-start; padding: 8px 10px; border-radius: 9px; border: 0.5px solid var(--gray-200); background: #fff; cursor: pointer; width: 100%; }
.ta-fm-opt:has(input:checked) { border-color: var(--blue); background: var(--blue-ghost); }
.ta-fm-opt input { margin-top: 3px; accent-color: var(--blue); }
.ta-fm-opt span { display: flex; flex-direction: column; font-size: 13px; color: var(--gray-900); }
.ta-fm-opt small { font-size: 12px; color: var(--gray-500); }
.ta-hint { display: block; margin-top: 4px; font-size: 11.5px; color: var(--gray-400); }
.ta-pay-sum { border: 0.5px solid #9FE1CB; background: #F2FBF7; border-radius: 10px; padding: 12px 14px; margin: 4px 0 14px; }
.ta-pay-sum__title { font-size: 12.5px; font-weight: 700; color: #0F6E56; margin-bottom: 6px; }
.ta-pay-sum__row { display: flex; justify-content: space-between; gap: 10px; font-size: 13px; color: var(--gray-700); padding: 3px 0; }
.ta-pay-sum__row em { font-style: normal; color: var(--gray-500); font-size: 12px; }
.ta-pay-sum__total { border-top: 0.5px solid #9FE1CB; margin-top: 4px; padding-top: 7px; font-size: 14px; }
.ta-pay-sum__total strong { color: #0B3D2E; font-size: 16px; }
.ta-pay-sum__note { font-size: 11.5px; color: #37675A; margin-top: 4px; }
.ta-adorn { position: relative; display: flex; align-items: stretch; }
.ta-adorn .ta-form-control { flex: 1; }
.ta-adorn__pre, .ta-adorn__suf { display: inline-flex; align-items: center; padding: 0 10px; font-size: 12.5px; font-weight: 700; color: var(--gray-500); background: var(--gray-50); border: 0.5px solid var(--gray-200); }
.ta-adorn__pre { border-radius: 8px 0 0 8px; border-right: none; }
.ta-adorn__suf { border-radius: 0 8px 8px 0; border-left: none; }
.ta-adorn__pre[hidden], .ta-adorn__suf[hidden] { display: none; }
.ta-firstmonth label { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--gray-700); padding: 6px 10px; border-radius: 8px; border: 0.5px solid var(--gray-200); background: #fff; cursor: pointer; }
.ta-firstmonth input { accent-color: var(--blue); }

/* ── Responsive ─────────────────────────────────────────────────────── */
@media (max-width: 768px) {
    .ta-summary-strip  { flex-direction: column; }
    .ta-strip-item     { border-right: none; border-bottom: 0.5px solid var(--gray-200); }
    .ta-strip-item:last-child { border-bottom: none; }
    .ta-info-label     { min-width: 80px; }
    .ta-form-row       { grid-template-columns: 1fr; }
}
@media (max-width: 540px) {
    .ta-filter-bar  { flex-direction: column; align-items: stretch; }
    .ta-filter-tabs { width: 100%; }
}
</style>

<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">

                {{-- Page Title --}}
                <div class="row">
                    <div class="col-12">
                        <div class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                            <div class="page-title-left">
                                @php
                                    $awaitingCount = $applications->where('status', HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE)->count();
                                    $payingCount   = $applications->where('status', HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT)->count();
                                @endphp
                                <h3 class="mb-sm-0">{{ __('Tenant Applications') }}
                                    <span style="display:inline-flex;align-items:center;font-size:12px;font-weight:600;color:var(--amber);background:var(--amber-light);border:0.5px solid var(--amber-border);border-radius:99px;padding:2px 10px;margin-left:8px;vertical-align:middle;">{{ $applications->count() - $awaitingCount - $payingCount }} {{ __('pending') }}</span>
                                    @if(isset($lockedSummary) && $lockedSummary->isNotEmpty())
                                    <span style="display:inline-flex;align-items:center;font-size:12px;font-weight:600;color:#A32D2D;background:#FDF3F3;border:0.5px solid #F2C6C6;border-radius:99px;padding:2px 10px;margin-left:4px;vertical-align:middle;">{{ $lockedSummary->count() }} {{ __('waiting on renewal') }}</span>
                                    @endif
                                    @if($awaitingCount)
                                    <span style="display:inline-flex;align-items:center;font-size:12px;font-weight:600;color:var(--blue);background:var(--blue-light);border:0.5px solid var(--blue-border);border-radius:99px;padding:2px 10px;margin-left:4px;vertical-align:middle;">{{ $awaitingCount }} {{ __('awaiting signature') }}</span>
                                    @endif
                                    @if($payingCount)
                                    <span style="display:inline-flex;align-items:center;font-size:12px;font-weight:600;color:#0F6E56;background:#E1F5EE;border:0.5px solid #9FE1CB;border-radius:99px;padding:2px 10px;margin-left:4px;vertical-align:middle;">{{ $payingCount }} {{ __('awaiting payment') }}</span>
                                    @endif
                                </h3>
                            </div>
                            <div class="page-title-right">
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item">
                                        <a href="{{ route('owner.dashboard') }}" title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a>
                                    </li>
                                    <li class="breadcrumb-item">
                                        <a href="{{ route('owner.tenant.index') }}" title="{{ __('Tenants') }}">{{ __('Tenants') }}</a>
                                    </li>
                                    <li class="breadcrumb-item active" aria-current="page">{{ __('Applications') }}</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Paused: applications that arrived after the pause, waiting behind the lock. Only the
                     unit, property and date are known here — never who applied. --}}
                @if(isset($lockedSummary) && $lockedSummary->isNotEmpty())
                <div class="ta-locked" role="status" style="border:1px solid #F2C6C6;border-left:4px solid #A32D2D;background:#FDF3F3;border-radius:12px;padding:16px 18px;margin-bottom:22px;">
                    <p style="font-size:15.5px;font-weight:600;color:#1f2937;margin:0 0 4px;">
                        {{ trans_choice('{1} 1 application is waiting for you|[2,*] :count applications are waiting for you', $lockedSummary->count(), ['count' => $lockedSummary->count()]) }}
                    </p>
                    <p style="font-size:13.5px;color:#6b2a2a;margin:0 0 10px;">
                        {{ __('They arrived while your account is paused, so their details are kept safe until you renew. Then you can review them and book in one click.') }}
                    </p>
                    <a href="{{ route('owner.subscription.index', ['current_plan' => 'no']) }}" class="btn ta-locked-btn" style="background:#185FA5;color:#fff;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:600;">{{ __('Renew or switch plan') }}</a>
                </div>
                @endif

                {{-- Cards Grid --}}
                <div class="row g-4" id="applicationsGrid">

                    {{-- LOCKED cards: a visual "something is waiting". Everything blurred is a fixed
                         PLACEHOLDER — never the applicant's data (blur is only paint; view-source would
                         read it). Real values: unit, property and date, from lockedSummary only. --}}
                    @foreach(($lockedSummary ?? collect()) as $l)
                        <div class="col-12 col-md-6 col-xl-4 ta-card-col">
                            <div class="ta-card ta-card--locked">
                                <div class="ta-card-head">
                                    <div class="ta-avatar ta-blur" aria-hidden="true">??</div>
                                    <div style="min-width:0;flex:1">
                                        <p class="ta-applicant-name ta-blur" aria-hidden="true">Applicant Name</p>
                                        <p class="ta-applicant-meta ta-blur" aria-hidden="true">applicant@example.com</p>
                                    </div>
                                    <span class="ta-locked-pill">{{ __('Waiting') }}</span>
                                </div>
                                <div class="ta-card-body">
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Unit') }}</span>
                                        <span class="ta-info-value">{{ $l['unit'] }}@if($l['property']) · {{ $l['property'] }}@endif</span>
                                    </div>
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Applied') }}</span>
                                        <span class="ta-info-value">{{ optional($l['applied_at'])->format('j M Y') }}</span>
                                    </div>
                                    <div class="ta-locked-body">
                                        <div class="ta-blur" aria-hidden="true">
                                            <div class="ta-info-row"><span class="ta-info-label">{{ __('Phone') }}</span><span class="ta-info-value">0700 000 000</span></div>
                                            <div class="ta-info-row"><span class="ta-info-label">{{ __('Job') }}</span><span class="ta-info-value">Job title here</span></div>
                                            <div class="ta-info-row"><span class="ta-info-label">{{ __('Household') }}</span><span class="ta-info-value">0 members</span></div>
                                            <div class="ta-info-row"><span class="ta-info-label">{{ __('Move in') }}</span><span class="ta-info-value">00 Month 0000</span></div>
                                        </div>
                                        <div class="ta-locked-overlay">
                                            <span><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#185FA5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg> {{ __('Details kept safe until you renew') }}</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="ta-card-footer">
                                    <a href="{{ route('owner.subscription.index', ['current_plan' => 'no']) }}" class="ta-btn ta-btn-primary ta-locked-view">{{ __('Renew to view') }}</a>
                                </div>
                            </div>
                        </div>
                    @endforeach

                    @forelse ($applications as $app)
                        @php
                            $unit     = $app->propertyUnit;
                            $property = $unit?->property;
                            $initials = strtoupper(substr($app->first_name, 0, 1) . substr($app->last_name, 0, 1));
                            $awaiting = $app->isAwaitingSignature();
                            $paying   = $app->isAwaitingPayment();
                            $agr      = $app->agreement;
                            $lookup   = $app->screened_at ? $app->screeningLookup : null;
                            $moveInv  = $paying ? $app->moveInInvoice : null;
                            // Claim with consent: the applicant's details belong to an account; its holder must confirm.
                            $claim    = (! $awaiting && ! $paying) ? ($accountClaims[$app->id] ?? null) : null;
                            $confirming = $claim && $claim->status === \App\Models\AccountClaim::STATUS_PENDING;
                            $notThem    = $claim && $claim->status === \App\Models\AccountClaim::STATUS_DECLINED && ! $app->account_confirmed_at;
                        @endphp

                        <div class="col-12 col-md-6 col-xl-4 ta-card-col">
                            <div class="ta-card">

                                {{-- Card Head --}}
                                <div class="ta-card-head">
                                    <div class="ta-avatar">{{ $initials }}</div>
                                    <div style="min-width:0;flex:1">
                                        <p class="ta-applicant-name">{{ $app->first_name }} {{ $app->last_name }}</p>
                                        <p class="ta-applicant-meta">{{ $app->email }}</p>
                                    </div>
                                    @if($paying)
                                    <span class="ta-badge ta-badge-paying">
                                        <span style="width:5px;height:5px;border-radius:50%;display:inline-block;background:#1D9E75"></span>
                                        {{ __('Awaiting payment') }}
                                    </span>
                                    @elseif($awaiting)
                                    <span class="ta-badge ta-badge-awaiting">
                                        <span style="width:5px;height:5px;border-radius:50%;display:inline-block;background:var(--blue)"></span>
                                        {{ __('Awaiting signature') }}
                                    </span>
                                    @elseif($confirming)
                                    <span class="ta-badge ta-badge-awaiting" data-claim-badge>
                                        <span style="width:5px;height:5px;border-radius:50%;display:inline-block;background:var(--blue)"></span>
                                        {{ __('Confirming account') }}
                                    </span>
                                    @else
                                    <span class="ta-badge ta-badge-pending">
                                        <span style="width:5px;height:5px;border-radius:50%;display:inline-block;background:var(--amber)"></span>
                                        {{ __('Pending') }}
                                    </span>
                                    @endif
                                </div>

                                {{-- Card Body --}}
                                <div class="ta-card-body">

                                    <div class="ta-section-label">{{ __('Personal') }}</div>
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Phone') }}</span>
                                        <span class="ta-info-value mono">{{ $app->contact_number }}</span>
                                    </div>
                                    @if($app->job)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Job') }}</span>
                                        <span class="ta-info-value">{{ $app->job }}</span>
                                    </div>
                                    @endif
                                    @if($app->age)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Age') }}</span>
                                        <span class="ta-info-value">{{ $app->age }}</span>
                                    </div>
                                    @endif
                                    @if($app->family_member)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Family') }}</span>
                                        <span class="ta-info-value">{{ $app->family_member }} {{ __('members') }}</span>
                                    </div>
                                    @endif

                                    @if($app->preferred_move_in)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Wants to move in') }}</span>
                                        <span class="ta-info-value" style="font-weight:600">{{ $app->preferred_move_in->format('d M Y') }}</span>
                                    </div>
                                    @endif

                                    <div class="ta-section-label" style="margin-top:12px">{{ __('Property & Unit') }}</div>
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Property') }}</span>
                                        <span class="ta-info-value" style="color:var(--blue);font-weight:600">{{ $property?->name ?? '—' }}</span>
                                    </div>
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Unit') }}</span>
                                        <span class="ta-info-value">{{ $unit?->unit_name ?? ('Unit ' . ($unit?->id ?? '—')) }}</span>
                                    </div>
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Listed Rent') }}</span>
                                        <span class="ta-rent-pill">KES {{ number_format($unit?->general_rent ?? 0) }} / {{ __('mo') }}</span>
                                    </div>

                                    {{-- Address is optional on the apply form — only show what was given. --}}
                                    @php $loc = collect([$app->permanent_city_id, $app->permanent_state_id, $app->permanent_country_id])->filter()->implode(', '); @endphp
                                    @if($app->permanent_address || $loc || $app->permanent_zip_code)
                                    <div class="ta-section-label" style="margin-top:12px">{{ __('Address') }}</div>
                                    @if($app->permanent_address)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Street') }}</span>
                                        <span class="ta-info-value">{{ $app->permanent_address }}</span>
                                    </div>
                                    @endif
                                    @if($loc)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('Location') }}</span>
                                        <span class="ta-info-value">{{ $loc }}</span>
                                    </div>
                                    @endif
                                    @if($app->permanent_zip_code)
                                    <div class="ta-info-row">
                                        <span class="ta-info-label">{{ __('ZIP') }}</span>
                                        <span class="ta-info-value mono">{{ $app->permanent_zip_code }}</span>
                                    </div>
                                    @endif
                                    @endif

                                    {{-- ── Screening (owner-clicked, metered, cached) — premium "dusk" panel ── --}}
                                    @php
                                        $hasRecord = $lookup && $lookup->billed_as !== 'none';
                                        $scoreVal  = $hasRecord && $lookup->score !== null ? (int) round($lookup->score) : null;
                                        $bandKey   = $hasRecord ? ($lookup->score_band ?: 'unrated') : null;
                                        $bandLabel = [
                                            'excellent' => __('Excellent payer'), 'good' => __('Good payer'), 'fair' => __('Fair payer'),
                                            'poor' => __('Inconsistent payer'), 'high_risk' => __('High risk'), 'unrated' => __('Unrated'),
                                        ][$bandKey] ?? ucfirst(str_replace('_', ' ', (string) $bandKey));
                                    @endphp
                                    <div class="ta-scr {{ $lookup ? 'is-done' : '' }}" id="screenBox{{ $app->id }}">
                                        <div class="ta-scr-head">
                                            <span class="ta-scr-emblem"><span class="iconify" data-icon="ri:shield-star-fill"></span></span>
                                            <div style="min-width:0">
                                                <div class="ta-scr-title">{{ __('Rental Credibility Check') }}</div>
                                                <div class="ta-scr-sub">{{ __('From real rent-payment records on Centresidence') }}</div>
                                            </div>
                                            @if($lookup)
                                                <span class="ta-scr-stamp"><span class="iconify" data-icon="ri:checkbox-circle-fill"></span>{{ __('Screened') }}</span>
                                            @endif
                                        </div>

                                        @if($hasRecord)
                                            <div class="ta-scr-result">
                                                <div class="ta-scr-ring band-{{ $bandKey }}" style="--pct: {{ $scoreVal ?? 0 }}">
                                                    <div class="ta-scr-ring-inner">
                                                        <span class="ta-scr-num">{{ $scoreVal ?? '—' }}</span>
                                                        <span class="ta-scr-of">/100</span>
                                                    </div>
                                                </div>
                                                <div style="min-width:0;flex:1">
                                                    <span class="ta-scr-band band-{{ $bandKey }}">
                                                        @if($lookup->score_grade && $lookup->score_grade !== '—')<b>{{ $lookup->score_grade }}</b>@endif
                                                        {{ $bandLabel }}
                                                    </span>
                                                    <div class="ta-scr-text">
                                                        {{ $lookup->was_thin_file
                                                            ? __('Provisional — limited history so far. Weigh alongside references.')
                                                            : __('Based on how they actually paid rent on Centresidence.') }}
                                                    </div>
                                                    <div class="ta-scr-meta">{{ __('Screened') }} {{ $app->screened_at->format('d M Y') }}</div>
                                                </div>
                                            </div>
                                        @elseif($lookup)
                                            <div class="ta-scr-result">
                                                <span class="ta-scr-fresh"><span class="iconify" data-icon="ri:user-star-line"></span></span>
                                                <div style="min-width:0;flex:1">
                                                    <div class="ta-scr-headline">{{ __('No rental record yet') }}</div>
                                                    <div class="ta-scr-text">{{ __('First time renting on Centresidence. A new renter is not a bad renter — weigh their references and documents.') }}</div>
                                                    <div class="ta-scr-chips">
                                                        <span class="ta-scr-chip ok"><span class="iconify" data-icon="ri:wallet-3-line"></span>{{ __('Not charged') }}</span>
                                                        <span class="ta-scr-chip">{{ __('Checked') }} {{ $app->screened_at->format('d M Y') }}</span>
                                                    </div>
                                                </div>
                                            </div>
                                        @else
                                            <div class="ta-scr-text" style="margin:10px 0 12px">{{ __('See how this applicant has actually paid rent before — punctuality, arrears and history — before you hand over the keys.') }}</div>
                                            <button type="button" class="ta-scr-cta" onclick="taScreen({{ $app->id }}, this)">
                                                <span class="iconify" data-icon="ri:search-eye-line"></span>{{ __('Screen applicant') }}
                                            </button>
                                            <div class="ta-scr-meta" style="text-align:center;margin-top:7px">{{ __('Uses one screening · only charged if a record is found') }}</div>
                                        @endif
                                    </div>

                                    {{-- ── Agreement / hold status (awaiting signature) ── --}}
                                    @if($awaiting)
                                        @php
                                            $holdLive  = $app->holdIsLive();
                                            $declined  = $agr && $agr->status === \App\Models\Agreement::STATUS_DECLINED;
                                            $signed    = $agr && $agr->isSigned();
                                        @endphp
                                        <div class="ta-section-label" style="margin-top:12px">{{ __('Agreement') }}</div>
                                        <div class="ta-pipe {{ $declined || $signed ? 'ta-pipe-bad' : (! $holdLive ? 'ta-pipe-warn' : '') }}">
                                            @if($signed)
                                                <strong>{{ __('Signed, but the tenancy could not activate') }}</strong>
                                                <div>{{ __('The unit may have been taken after the hold lapsed. Activate if it is free, or drop.') }}</div>
                                            @elseif($declined)
                                                <strong>{{ __('Declined by the applicant') }}</strong>
                                                @if($agr->decline_reason)<div>“{{ $agr->decline_reason }}”</div>@endif
                                                <div class="ta-muted">{{ __('Resend a fresh agreement, or drop the application.') }}</div>
                                            @else
                                                <strong>{{ $agr ? ucfirst($agr->status) : __('Sent') }}</strong>
                                                — {{ $agr?->title }}
                                                <div class="ta-muted">{{ $app->require_payment
                                                    ? __('Once they sign, they get the move-in invoice — paying it activates the tenancy.')
                                                    : __('Activates automatically when they sign.') }}</div>
                                            @endif
                                            <div class="ta-muted" style="margin-top:4px">
                                                @if($holdLive)
                                                    {{ __('Unit reserved until') }} <strong>{{ $app->hold_expires_at->format('d M Y') }}</strong>
                                                @else
                                                    {{ __('Hold lapsed — the unit is listed again and can take new applications.') }}
                                                @endif
                                            </div>
                                            @if($agr)
                                                <a href="{{ route('owner.agreement.show', $agr->id) }}" class="ta-muted" style="text-decoration:underline">{{ __('View agreement & audit trail') }}</a>
                                            @endif
                                        </div>
                                    @endif

                                    {{-- ── Move-in payment (payment, not the signature, secures the unit) ── --}}
                                    @if($paying)
                                        @php
                                            $holdLive  = $app->holdIsLive();
                                            $paidStuck = $moveInv && (int) $moveInv->status === INVOICE_STATUS_PAID;
                                            $moveLines   = $moveInv ? $moveInv->invoiceItems()->with('invoiceType')->get() : collect();
                                        @endphp
                                        <div class="ta-section-label" style="margin-top:12px">{{ __('Move-in payment') }}</div>
                                        <div class="ta-pipe {{ $paidStuck ? 'ta-pipe-bad' : (! $holdLive ? 'ta-pipe-warn' : 'ta-pipe-pay') }}">
                                            <div class="ta-pay-steps">
                                                <span class="ta-pay-step">✓ {{ __('Approved') }}</span>
                                                @if($app->agreement_id)<span class="ta-pay-step">✓ {{ __('Signed') }}</span>@endif
                                                <span class="ta-pay-step is-next">{{ $paidStuck ? __('Paid') : __('Pay') }}</span>
                                            </div>
                                            @if($paidStuck)
                                                <strong>{{ __('Paid, but the tenancy could not activate') }}</strong>
                                                <div>{{ __('The unit may have been taken after the reservation lapsed. Move them in if it is free — otherwise they are due a refund.') }}</div>
                                            @elseif($moveInv)
                                                <div class="ta-pay-amt">{{ currencyPrice($moveInv->amount) }}</div>
                                                <div class="ta-pay-lines">
                                                    @foreach($moveLines as $line)
                                                        <div><span>{{ $line->description ?: optional($line->invoiceType)->name }}</span><span>{{ currencyPrice($line->amount) }}</span></div>
                                                    @endforeach
                                                </div>
                                                <div class="ta-muted">{{ __('Invoice') }} {{ $moveInv->invoice_no }} · {{ __('activates the moment it is paid — by M-Pesa, or when you mark it paid.') }}</div>
                                            @else
                                                <strong>{{ __('Move-in invoice missing') }}</strong>
                                                <div class="ta-muted">{{ __('Drop and re-approve the application, or move them in and raise the invoice yourself.') }}</div>
                                            @endif
                                            <div class="ta-muted" style="margin-top:4px">
                                                @if($holdLive)
                                                    {{ __('Unit reserved until') }} <strong>{{ $app->hold_expires_at->format('d M Y') }}</strong>
                                                @else
                                                    {{ __('Reservation lapsed — the unit is listed again. They can still pay while it stays free.') }}
                                                @endif
                                            </div>
                                        </div>
                                    @endif

                                </div>{{-- /.ta-card-body --}}

                                {{-- Card Footer --}}
                                <div class="ta-card-footer">
                                    @if($paying)
                                        {{-- Override, deliberately SECONDARY: the normal path is "they pay → it activates".
                                             If they paid cash, marking the move-in invoice PAID activates it AND records the
                                             deposit as held — so that's the better route; this is for "trust them, bill later". --}}
                                        <button type="button" class="ta-btn ta-btn-ghost"
                                                data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.activate', $app->id)), {
                                                    title: @js(__('Move them in before they pay?')),
                                                    message: @js(__('The tenancy starts now and the move-in invoice stays open for them to pay. If they already paid you in cash, mark the move-in invoice as paid instead — that activates the tenancy and records the deposit as held.')),
                                                    confirmText: @js(__('Move in without payment'))
                                                })">
                                            {{ __('Move in without payment') }}
                                        </button>
                                        @if(! $app->holdIsLive())
                                        <button type="button" class="ta-btn ta-btn-ghost"
                                                data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.extend-hold', $app->id)), null)">
                                            {{ __('Re-reserve unit') }}
                                        </button>
                                        @endif
                                    @elseif($awaiting)
                                        {{-- Override, deliberately SECONDARY: the normal path is "they sign → next step".
                                             For a paper-signed agreement or a tenant who can't e-sign. The e-agreement stays
                                             open (they're still asked to sign) and the audit trail records the override. --}}
                                        @if($app->require_payment)
                                        <button type="button" class="ta-btn ta-btn-ghost"
                                                data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.activate', $app->id)), {
                                                    title: @js(__('Signed on paper?')),
                                                    message: @js(__('Only do this if you hold a signed copy another way (e.g. on paper). We send them the move-in invoice now, and the tenancy activates once it is paid. The e-agreement stays open for them to sign, and this override is written to its audit trail.')),
                                                    confirmText: @js(__('Skip e-signature'))
                                                })">
                                            {{ __('Signed on paper — skip e-signature') }}
                                        </button>
                                        @else
                                        <button type="button" class="ta-btn ta-btn-ghost"
                                                data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.activate', $app->id)), {
                                                    title: @js(__('Move them in without the e-signature?')),
                                                    message: @js(__('Only do this if you hold a signed copy another way (e.g. on paper). The tenancy starts and rent is billed WITHOUT an e-signed agreement on record. The e-agreement stays open for them to sign, and this override is written to its audit trail.')),
                                                    confirmText: @js(__('Activate without e-signature'))
                                                }, true)">
                                            {{ __('Activate without e-signature') }}
                                        </button>
                                        @endif
                                        <div style="display:flex;gap:8px">
                                            <button type="button" class="ta-btn ta-btn-ghost"
                                                    data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.resend', $app->id)), {
                                                        title: @js(__('Send a fresh agreement?')),
                                                        message: @js(__('A new agreement is sent (it counts toward your agreement allowance) and the unit hold is renewed.')),
                                                        confirmText: @js(__('Resend'))
                                                    })">
                                                {{ __('Resend agreement') }}
                                            </button>
                                            @if(! $app->holdIsLive())
                                            <button type="button" class="ta-btn ta-btn-ghost"
                                                    data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.extend-hold', $app->id)), null)">
                                                {{ __('Re-reserve unit') }}
                                            </button>
                                            @endif
                                        </div>
                                    @elseif($confirming || $notThem)
                                    {{-- Claim with consent: their email or phone belongs to an existing account. Approval
                                         waits until its holder confirms on the link sent to the account's own email + phone. --}}
                                    <div class="ta-claim-note {{ $notThem ? 'ta-claim-note--warn' : '' }}" data-claim-note>
                                        @if($notThem)
                                            <strong>{{ __('The account holder says this wasn’t them.') }}</strong>
                                            {{ __('This email or phone number belongs to someone else’s account, and they said they didn’t apply. Reject it, or ask the applicant to apply again with their own email and phone number.') }}
                                        @else
                                            <strong>{{ __('Waiting for them to confirm their account.') }}</strong>
                                            {{ __('This applicant’s email or phone number is already on a Centresidence account. We sent a link to that account’s own email and phone; you can approve once they confirm.') }}
                                            @if(! $claim->isLive())
                                                <span class="ta-claim-sent" style="color:#854F0B;font-weight:600;">{{ __('The link has expired. Resend it to try again.') }}</span>
                                            @elseif($claim->sent_at)
                                                <span class="ta-claim-sent">{{ __('Last sent :when.', ['when' => $claim->sent_at->diffForHumans()]) }}</span>
                                            @endif
                                        @endif
                                    </div>
                                    @if($confirming)
                                    <button type="button" class="ta-btn ta-btn-ghost" data-claim-resend
                                            data-paused-lock onclick="taAction(@js(route('owner.tenant.applications.resend-confirmation', $app->id)), null)">
                                        {{ __('Resend link') }}
                                    </button>
                                    @endif
                                    @else
                                    @php $heldClaim = (! $awaiting && ! $paying && (int) $app->status === HOUSE_HUNT_APPLICATION_PENDING) ? ($unitHolds[$app->property_unit_id] ?? null) : null; @endphp
                                    @if($heldClaim)
                                    {{-- Soft hold: the owner added someone with their own account for this unit and is waiting for them. --}}
                                    <div class="ta-claim-note ta-claim-note--hold" data-unit-hold>
                                        <strong>{{ __(':unit is waiting for :name to confirm.', ['unit' => $unit?->unit_name ?? __('This unit'), 'name' => $heldClaim->typedName() ?: __('a tenant you added')]) }}</strong>
                                        {{ __('Approving this application gives the unit to this applicant and withdraws that request.') }}
                                    </div>
                                    @endif
                                    @if($app->account_confirmed_at && ! $awaiting && ! $paying)
                                    <div class="ta-claim-note" data-claim-confirmed>
                                        <strong>{{ __('Account confirmed.') }}</strong>
                                        {{ __('The applicant confirmed this is their Centresidence account. Approving uses the name, email and phone on that account, which may differ from what was typed here.') }}
                                    </div>
                                    @endif
                                    {{-- Assign → opens assign modal --}}
                                    <button type="button"
                                            class="ta-btn ta-btn-primary"
                                            data-bs-toggle="modal"
                                            data-paused-lock data-bs-target="#assignModal{{ $app->id }}">
                                        <svg width="13" height="13" viewBox="0 0 13 13" fill="none" aria-hidden="true">
                                            <path d="M2 6.5L5.5 10L11 3" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                        {{ __('Approve & Assign') }}
                                    </button>
                                    @endif

                                    {{-- Reject + Delete --}}
                                    <button type="button"
                                            class="ta-btn ta-btn-danger"
                                            data-bs-toggle="modal"
                                            data-bs-target="#rejectModal{{ $app->id }}">
                                        <svg width="13" height="13" viewBox="0 0 13 13" fill="none" aria-hidden="true">
                                            <path d="M3 3l7 7M10 3l-7 7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                        </svg>
                                        {{ ($awaiting || $paying) ? __('Drop application') : __('Reject & Remove') }}
                                    </button>
                                </div>

                            </div>{{-- /.ta-card --}}
                        </div>{{-- /.col --}}

                        {{-- ── ASSIGN MODAL ─────────────────────────────────── --}}
                        <div class="modal fade ta-modal" id="assignModal{{ $app->id }}" tabindex="-1"
                             aria-labelledby="assignModalLabel{{ $app->id }}" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content">

                                    <div class="modal-header">
                                        <div>
                                            <p class="modal-eyebrow">{{ __('Tenant Application') }}</p>
                                            <h4 class="modal-title" id="assignModalLabel{{ $app->id }}">
                                                {{ __('Assign') }} {{ $app->first_name }} {{ $app->last_name }}
                                            </h4>
                                        </div>
                                        <button type="button" class="ta-modal-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}">
                                            <span class="iconify" data-icon="akar-icons:cross" style="font-size:13px"></span>
                                        </button>
                                    </div>

                                    <form class="ajax"
                                          action="{{ route('owner.tenant.applications.assign') }}"
                                          method="POST"
                                          data-handler="applicationAssigned">
                                        @csrf

                                        {{-- Hidden: application id, property & unit pre-filled from the record --}}
                                        <input type="hidden" name="application_id" value="{{ $app->id }}">
                                        <input type="hidden" name="property_id"    value="{{ $property?->id }}">

                                        <div class="modal-body">

                                            {{-- Applicant summary --}}
                                            <div class="ta-assign-info">
                                                <strong>{{ $app->first_name }} {{ $app->last_name }}</strong>
                                                &nbsp;·&nbsp; {{ $app->email }}
                                                &nbsp;·&nbsp; {{ $app->contact_number }}<br>
                                                <span style="color:var(--gray-700)">
                                                    {{ __('Applying for') }}: <strong>{{ $property?->name ?? '—' }}</strong>
                                                    &mdash; {{ $unit?->unit_name ?? 'Unit ' . ($unit?->id ?? '—') }}
                                                    &nbsp;|&nbsp; KES {{ number_format($unit?->general_rent ?? 0) }} / {{ __('mo') }}
                                                </span>
                                            </div>

                                            {{-- Agreement gate (default ON) — the tenancy stays a draft until they sign. --}}
                                            @if($agreementsAvailable)
                                            <label class="ta-check">
                                                <input type="hidden" name="require_agreement" value="0">
                                                <input type="checkbox" name="require_agreement" value="1" checked
                                                       onchange="taToggleAgreement({{ $app->id }}, this.checked)">
                                                <div>
                                                    <strong>{{ __('Require a signed agreement before move-in') }}</strong>
                                                    <span>{{ __('We e-mail/SMS them the agreement to sign. The unit is reserved for :days days while they sign — nothing is billed before then.', ['days' => $holdDays]) }}</span>
                                                </div>
                                            </label>
                                            @if($templates->count() > 1)
                                            <div class="ta-form-group" id="tplWrap{{ $app->id }}">
                                                <label class="ta-form-label">{{ __('Agreement template') }}</label>
                                                <select class="ta-form-control" name="agreement_template_id">
                                                    @foreach($templates as $tpl)
                                                        <option value="{{ $tpl->id }}">{{ $tpl->name }}{{ $tpl->is_default ? ' (' . __('default') . ')' : '' }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            @endif
                                            @endif

                                            {{-- Payment gate (default ON) — payment, not the signature, secures the unit. --}}
                                            <label class="ta-check">
                                                <input type="hidden" name="require_payment" value="0">
                                                <input type="checkbox" name="require_payment" value="1" checked
                                                       onchange="taTogglePayment({{ $app->id }}, this.checked)">
                                                <div>
                                                    <strong>{{ __('Require payment before move-in') }}</strong>
                                                    <span>{{ __('After signing, they get one invoice for the security deposit + first rent with an M-Pesa pay link. The tenancy activates the moment it is paid. Untick if you will collect in cash and move them in yourself.') }}</span>
                                                </div>
                                            </label>

                                            {{-- Unit (pre-filled, owner can change if needed). Each option carries its own
                                                 rent / deposit / due day so switching unit refreshes the figures below. --}}
                                            @php
                                                $taUnitOpt = function ($u) {
                                                    $isYearly = (int) $u->rent_type === PROPERTY_UNIT_RENT_TYPE_YEARLY;
                                                    return 'data-rent="' . (float) $u->general_rent . '" data-rent-type="' . ($isYearly ? 'yearly' : ((int) $u->rent_type === PROPERTY_UNIT_RENT_TYPE_MONTHLY ? 'monthly' : 'other')) . '"'
                                                        . ' data-dep-type="' . (int) ($u->security_deposit_type ?? TYPE_FIXED) . '" data-dep="' . (float) ($u->security_deposit ?? 0) . '"'
                                                        . ' data-due="' . (int) ($isYearly ? ($u->yearly_due_day ?? 0) : ($u->monthly_due_day ?? 0)) . '"';
                                                };
                                                $uDep = (float) ($unit?->security_deposit ?? 0);
                                                $uDepType = (int) ($unit?->security_deposit_type ?? TYPE_FIXED);
                                                $uDue = (int) ($unit?->monthly_due_day ?? 0);
                                            @endphp
                                            <div class="ta-form-group">
                                                <label class="ta-form-label" for="unit_id_{{ $app->id }}">
                                                    {{ __('Unit to Assign') }} <span style="color:var(--red)">*</span>
                                                </label>
                                                <select class="ta-form-control ta-calc" id="unit_id_{{ $app->id }}" name="unit_id" required data-ta-unit>
                                                    <option value="{{ $unit?->id }}" selected {!! $unit ? $taUnitOpt($unit) : '' !!}>
                                                        {{ $unit?->unit_name ?? 'Unit ' . ($unit?->id ?? '') }}
                                                        — KES {{ number_format($unit?->general_rent ?? 0) }} / mo
                                                    </option>
                                                    @foreach ($property?->propertyUnits ?? [] as $pu)
                                                        @if($pu->id !== $unit?->id)
                                                        <option value="{{ $pu->id }}" {!! $taUnitOpt($pu) !!}>
                                                            {{ $pu->unit_name ?? 'Unit ' . $pu->id }}
                                                            — KES {{ number_format($pu->general_rent ?? 0) }} / mo
                                                        </option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>

                                            {{-- Lease dates + rent + due date --}}
                                            <div class="ta-form-row">
                                                <div class="ta-form-group">
                                                    <label class="ta-form-label" for="lease_start_{{ $app->id }}">
                                                        {{ __('Lease Start Date') }} <span style="color:var(--red)">*</span>
                                                    </label>
                                                    <div class="custom-datepicker" style="position:relative">
                                                        <input type="text"
                                                               id="lease_start_{{ $app->id }}"
                                                               class="ta-form-control datepicker ta-calc"
                                                               name="lease_start_date"
                                                               autocomplete="off"
                                                               placeholder="dd-mm-yyyy"
                                                               value="{{ $app->preferred_move_in ? $app->preferred_move_in->format('d-m-Y') : '' }}"
                                                               required>
                                                        <i class="ri-calendar-2-line" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);color:var(--gray-400);pointer-events:none"></i>
                                                    </div>
                                                    @if($app->preferred_move_in)
                                                        <small class="ta-hint">{{ __('The move-in date they asked for.') }}</small>
                                                    @endif
                                                </div>
                                                <div class="ta-form-group">
                                                    <label class="ta-form-label" for="lease_end_{{ $app->id }}">
                                                        {{ __('Lease End Date') }}
                                                        <span style="color:var(--gray-400);font-weight:400;text-transform:none;letter-spacing:0">({{ __('optional') }})</span>
                                                    </label>
                                                    <div class="custom-datepicker" style="position:relative">
                                                        <input type="text"
                                                               id="lease_end_{{ $app->id }}"
                                                               class="ta-form-control datepicker"
                                                               name="lease_end_date"
                                                               autocomplete="off"
                                                               placeholder="dd-mm-yyyy">
                                                        <i class="ri-calendar-2-line" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);color:var(--gray-400);pointer-events:none"></i>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="ta-form-row">
                                                <div class="ta-form-group">
                                                    <label class="ta-form-label" for="general_rent_{{ $app->id }}">
                                                        {{ __('Monthly Rent (KES)') }} <span style="color:var(--red)">*</span>
                                                    </label>
                                                    <input type="number"
                                                           id="general_rent_{{ $app->id }}"
                                                           class="ta-form-control ta-calc"
                                                           name="general_rent"
                                                           value="{{ $unit?->general_rent ?? '' }}"
                                                           min="1"
                                                           required>
                                                </div>
                                                <div class="ta-form-group">
                                                    <label class="ta-form-label" for="due_date_{{ $app->id }}">
                                                        {{ __('Rent Due Day of Month') }} <span style="color:var(--red)">*</span>
                                                    </label>
                                                    <input type="number"
                                                           id="due_date_{{ $app->id }}"
                                                           class="ta-form-control"
                                                           name="due_date"
                                                           placeholder="e.g. 5"
                                                           value="{{ $uDue >= 1 ? $uDue : '' }}"
                                                           min="1" max="31"
                                                           required>
                                                    @if($uDue >= 1)
                                                        <small class="ta-hint">{{ __('From the unit\'s settings.') }}</small>
                                                    @endif
                                                </div>
                                            </div>

                                            {{-- Rent for the move-in month — each choice shows its own figure. --}}
                                            <div class="ta-firstmonth" id="firstMonth{{ $app->id }}">
                                                <div class="ta-firstmonth-title">{{ __('Rent for the month they move in') }}</div>
                                                <label class="ta-fm-opt"><input type="radio" class="ta-calc" name="first_month" value="prorate" checked>
                                                    <span><strong>{{ __('Only the days they live there') }}</strong><small data-ta-eg="prorate"></small></span></label>
                                                <label class="ta-fm-opt"><input type="radio" class="ta-calc" name="first_month" value="full">
                                                    <span><strong>{{ __('The full month') }}</strong><small data-ta-eg="full"></small></span></label>
                                            </div>

                                            {{-- What they'll pay — answers "how much will they pay once I send this?" --}}
                                            <div class="ta-pay-sum" data-ta-sum>
                                                <div class="ta-pay-sum__title" data-ta-sum-title>{{ __('What they\'ll pay to move in') }}</div>
                                                <div class="ta-pay-sum__row"><span data-ta-rent-label>{{ __('First rent') }}</span><strong data-ta-rent>—</strong></div>
                                                <div class="ta-pay-sum__row"><span>{{ __('Deposit') }} <em data-ta-dep-label></em></span><strong data-ta-dep>—</strong></div>
                                                <div class="ta-pay-sum__row ta-pay-sum__total"><span>{{ __('Total') }}</span><strong data-ta-total>—</strong></div>
                                                <div class="ta-pay-sum__note" data-ta-sum-note></div>
                                            </div>

                                            {{-- Per-tenant deposit override (the inputs always submit — this only reveals them). --}}
                                            <button type="button" class="ta-optional-toggle" data-target="depcustom_{{ $app->id }}">
                                                <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M6 1v10M1 6h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                                {{ __('Customize this tenant\'s deposit') }}
                                            </button>
                                            <div class="ta-optional-section" id="depcustom_{{ $app->id }}">
                                                <div class="ta-muted" style="font-size:12.5px;margin-bottom:10px">
                                                    @if($depositPolicyLabel)
                                                        {{ __('Your deposit rule is :label. A change here applies to this tenant only — it goes into their agreement.', ['label' => $depositPolicyLabel]) }}
                                                        <a href="{{ route('owner.booking.index') }}#depositPolicy" style="text-decoration:underline">{{ __('Deposit rule') }}</a>
                                                    @else
                                                        {{ __('The deposit goes into the agreement. Leave it at 0 for no deposit.') }}
                                                    @endif
                                                </div>
                                                <div class="ta-form-row">
                                                    <div class="ta-form-group">
                                                        <label class="ta-form-label">{{ __('Deposit type') }}</label>
                                                        <select class="ta-form-control ta-calc" name="security_deposit_type" data-ta-amt-type="dep">
                                                            <option value="{{ TYPE_FIXED }}" @selected($uDepType !== TYPE_PERCENTAGE)>{{ __('Fixed amount') }}</option>
                                                            <option value="{{ TYPE_PERCENTAGE }}" @selected($uDepType === TYPE_PERCENTAGE)>{{ __('Percentage of rent') }}</option>
                                                        </select>
                                                    </div>
                                                    <div class="ta-form-group">
                                                        <label class="ta-form-label" data-ta-amt-label="dep">{{ $uDepType === TYPE_PERCENTAGE ? __('Deposit (% of rent)') : __('Deposit amount (KES)') }}</label>
                                                        <div class="ta-adorn">
                                                            <span class="ta-adorn__pre" data-ta-amt-pre="dep" @if($uDepType === TYPE_PERCENTAGE) hidden @endif>KES</span>
                                                            <input type="number" class="ta-form-control ta-calc" name="security_deposit" min="0" step="any" placeholder="0" value="{{ $uDep > 0 ? $uDep + 0 : '' }}">
                                                            <span class="ta-adorn__suf" data-ta-amt-suf="dep" @if($uDepType !== TYPE_PERCENTAGE) hidden @endif>%</span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            {{-- Late fee + incident receipt — optional terms, out of the way. --}}
                                            <button type="button" class="ta-optional-toggle" data-target="terms_{{ $app->id }}">
                                                <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M6 1v10M1 6h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                                {{ __('Late fee & other terms (optional)') }}
                                            </button>
                                            <div class="ta-optional-section" id="terms_{{ $app->id }}">
                                                @php $uLate = (float) ($unit?->late_fee ?? 0); $uLateType = (int) ($unit?->late_fee_type ?? TYPE_FIXED); @endphp
                                                <div class="ta-form-row">
                                                    <div class="ta-form-group">
                                                        <label class="ta-form-label">{{ __('Late fee type') }}</label>
                                                        <select class="ta-form-control" name="late_fee_type" data-ta-amt-type="late">
                                                            <option value="{{ TYPE_FIXED }}" @selected($uLateType !== TYPE_PERCENTAGE)>{{ __('Fixed amount') }}</option>
                                                            <option value="{{ TYPE_PERCENTAGE }}" @selected($uLateType === TYPE_PERCENTAGE)>{{ __('Percentage of rent') }}</option>
                                                        </select>
                                                    </div>
                                                    <div class="ta-form-group">
                                                        <label class="ta-form-label" data-ta-amt-label="late">{{ $uLateType === TYPE_PERCENTAGE ? __('Late fee (% of rent)') : __('Late fee amount (KES)') }}</label>
                                                        <div class="ta-adorn">
                                                            <span class="ta-adorn__pre" data-ta-amt-pre="late" @if($uLateType === TYPE_PERCENTAGE) hidden @endif>KES</span>
                                                            <input type="number" class="ta-form-control" name="late_fee" min="0" step="any" placeholder="0" value="{{ $uLate > 0 ? $uLate + 0 : '' }}">
                                                            <span class="ta-adorn__suf" data-ta-amt-suf="late" @if($uLateType !== TYPE_PERCENTAGE) hidden @endif>%</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="ta-form-group">
                                                    <label class="ta-form-label">{{ __('Incident receipt amount (KES)') }}</label>
                                                    <input type="number" class="ta-form-control" name="incident_receipt" min="0" placeholder="0" value="{{ (float) ($unit?->incident_receipt ?? 0) > 0 ? (float) $unit->incident_receipt + 0 : '' }}">
                                                </div>
                                            </div>

                                        </div>{{-- /.modal-body --}}

                                        <div class="modal-footer">
                                            <button type="submit" class="ta-btn ta-btn-primary" style="width:auto;padding:8px 20px">
                                                <svg width="13" height="13" viewBox="0 0 13 13" fill="none" aria-hidden="true">
                                                    <path d="M2 6.5L5.5 10L11 3" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                                </svg>
                                                <span id="assignLabel{{ $app->id }}">{{ $agreementsAvailable ? __('Approve & Send Agreement') : __('Confirm & Assign Tenant') }}</span>
                                            </button>
                                            <button type="button" class="ta-btn ta-btn-ghost" data-bs-dismiss="modal" style="width:auto;padding:8px 20px">
                                                {{ __('Cancel') }}
                                            </button>
                                        </div>

                                    </form>
                                </div>
                            </div>
                        </div>

                        {{-- ── REJECT / DELETE MODAL ────────────────────────── --}}
                        <div class="modal fade ta-modal" id="rejectModal{{ $app->id }}" tabindex="-1"
                             aria-labelledby="rejectModalLabel{{ $app->id }}" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-sm">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <div>
                                            <p class="modal-eyebrow">{{ __('Application') }}</p>
                                            <h4 class="modal-title" id="rejectModalLabel{{ $app->id }}">{{ __('Reject Application') }}</h4>
                                        </div>
                                        <button type="button" class="ta-modal-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}">
                                            <span class="iconify" data-icon="akar-icons:cross" style="font-size:13px"></span>
                                        </button>
                                    </div>
                                    <div class="modal-body">
                                        <p style="font-size:13px;color:var(--gray-700);margin:0;line-height:1.6">
                                            {{ __('This will notify') }}
                                            <strong>{{ $app->first_name }} {{ $app->last_name }}</strong>
                                            {{ __('of the rejection and permanently remove their application. This cannot be undone.') }}
                                        </p>
                                        @if($awaiting || $paying)
                                        <p style="font-size:12px;color:var(--gray-500);margin:10px 0 0;line-height:1.5">
                                            {{ __('Their unsigned agreement is cancelled, any unpaid move-in invoice is removed, the draft tenancy is discarded and the unit is released.') }}
                                        </p>
                                        @endif
                                    </div>
                                    <div class="modal-footer">
                                        <form action="{{ route('owner.tenant.applications.destroy', $app->id) }}"
                                              method="POST"
                                              class="ajax"
                                              data-handler="getShowMessage"
                                              style="width:100%;display:flex;gap:8px">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="ta-btn ta-btn-danger" style="flex:1">
                                                {{ __('Reject & Remove') }}
                                            </button>
                                            <button type="button" class="ta-btn ta-btn-ghost" data-bs-dismiss="modal" style="flex:1">
                                                {{ __('Cancel') }}
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                        {{-- ── END MODALS ───────────────────────────────────── --}}

                    @empty
                        @if(! isset($lockedSummary) || $lockedSummary->isEmpty())
                        <div class="col-12">
                            <div class="ta-empty">
                                <div class="ta-empty-icon">
                                    <svg width="28" height="28" viewBox="0 0 28 28" fill="none" aria-hidden="true">
                                        <path d="M14 3C8 3 3 8 3 14s5 11 11 11 11-5 11-11S20 3 14 3zm0 6v5m0 4v1"
                                              stroke="#9ca3af" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                </div>
                                <h5>{{ __('No Applications Yet') }}</h5>
                                <p>{{ __('Tenant applications for your properties will appear here.') }}</p>
                            </div>
                        </div>
                        @endif
                    @endforelse

                </div>{{-- /#applicationsGrid --}}

            </div><!-- /.page-content-wrapper -->
        </div><!-- /.container-fluid -->
    </div><!-- /.page-content -->
</div><!-- /.main-content -->

<script>
    // Assign success → land on the tenants list with the move-in first-invoice modal primed
    // for the freshly-created tenant (same modal the add-tenant wizard opens).
    function applicationAssigned(response) {
        if (response && response.status === true) {
            toastr.success(response.message);
            // Agreement path: stays here as "Awaiting signature" — no move-in invoice until they sign.
            if (response.data && response.data.awaiting) {
                setTimeout(function () { window.location.reload(); }, 700);
                return;
            }
            var base = @json(route('owner.tenant.index'));
            var tid  = response.data && response.data.tenant_id ? response.data.tenant_id : null;
            window.location.href = tid ? (base + '?first_invoice=' + tid) : base;
        } else {
            commonHandler(response);
        }
    }

    var TA_CSRF = @json(csrf_token());
    var TA_LABELS = {
        sign:   @json(__('Approve & Send Agreement')),
        direct: @json(__('Confirm & Assign Tenant'))
    };

    function taToggleAgreement(id, on) {
        var l = document.getElementById('assignLabel' + id);
        if (l) l.textContent = on ? TA_LABELS.sign : TA_LABELS.direct;
        var t = document.getElementById('tplWrap' + id);
        if (t) t.style.display = on ? '' : 'none';
    }

    function taTogglePayment(id, on) {
        var f = document.getElementById('firstMonth' + id);
        if (f) f.style.display = on ? '' : 'none';
        var m = document.getElementById('assignModal' + id);
        if (m) taCalc(m);
    }

    // ── Move-in figures (mirrors the server's move-in invoice: lease-start month, pro-rated from the
    // lease day when monthly and mid-month; a lease in an earlier month bills this month in full). ──
    // Same precision as the invoice: whole shillings when whole, otherwise cents (e.g. KES 0.71).
    var TA_MONEY = function (n) {
        var v = Math.round(n * 100) / 100;
        return 'KES ' + v.toLocaleString(undefined, { minimumFractionDigits: v % 1 ? 2 : 0, maximumFractionDigits: 2 });
    };
    @php $taMonths = array_map(fn ($m) => \Carbon\Carbon::create(2000, $m, 1)->translatedFormat('M'), range(1, 12)); @endphp
    var TA_MONTHS = {!! json_encode($taMonths) !!};
    var TA_RULE_LABEL = @json($depositPolicyLabel);
    function taParseDate(v) {
        var m = /^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/.exec(v || '');
        if (m) return new Date(+m[3], +m[2] - 1, +m[1]);
        m = /^(\d{4})-(\d{2})-(\d{2})/.exec(v || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
    }
    function taCalc(modal) {
        var q = function (sel) { return modal.querySelector(sel); };
        var opt = q('[data-ta-unit]').selectedOptions[0] || {};
        var rentType = (opt.dataset || {}).rentType || 'monthly';
        var rent = parseFloat(q('input[name=general_rent]').value) || 0;
        var lease = taParseDate(q('input[name=lease_start_date]').value);
        var today = new Date(); today.setHours(0, 0, 0, 0);
        if (!lease || lease < new Date(today.getFullYear(), today.getMonth(), 1)) {
            // No date yet, or a lease that started in an earlier month → this month, in full.
            lease = lease && lease < new Date(today.getFullYear(), today.getMonth(), 1) ? null : lease;
        }
        var start = lease || today;
        var dim = new Date(start.getFullYear(), start.getMonth() + 1, 0).getDate();
        var days = dim - start.getDate() + 1;
        var mon = TA_MONTHS[start.getMonth()];
        var proratable = rentType === 'monthly' && lease && start.getDate() > 1;
        var prorated = proratable ? Math.round(rent / dim * days * 100) / 100 : rent;

        var egP = q('[data-ta-eg="prorate"]'), egF = q('[data-ta-eg="full"]');
        if (egP) egP.textContent = proratable
            ? @json(__('Moving in on')) + ' ' + start.getDate() + ' ' + mon + ' → ' + TA_MONEY(prorated) + ' ' + @json(__('for')) + ' ' + start.getDate() + '–' + dim + ' ' + mon + ' (' + days + ' ' + @json(__('days')) + ')'
            : @json(__('Same as the full month — they move in on the 1st or the rent isn\'t monthly.'));
        if (egF) egF.textContent = TA_MONEY(rent) + ' ' + @json(__('for')) + ' ' + mon + ', ' + @json(__('whatever day they arrive.'));

        var fm = (q('input[name=first_month]:checked') || {}).value || 'prorate';
        var firstRent = fm === 'full' ? rent : prorated;

        var depType = parseInt(q('select[name=security_deposit_type]').value, 10);
        var depVal = parseFloat(q('input[name=security_deposit]').value) || 0;
        var deposit = depType === {{ TYPE_PERCENTAGE }} ? Math.round(rent * depVal / 100 * 100) / 100 : depVal;
        var depLabel = depVal <= 0 ? @json(__('(none)'))
            : (depType === {{ TYPE_PERCENTAGE }} ? '(' + depVal + '% ' + @json(__('of rent')) + ')' : '(' + @json(__('fixed')) + ')');
        if (TA_RULE_LABEL && depVal > 0) depLabel += ' · ' + @json(__('your rule:')) + ' ' + TA_RULE_LABEL;

        var payOn = q('input[type=checkbox][name=require_payment]');
        payOn = payOn ? payOn.checked : true;
        q('[data-ta-sum-title]').textContent = payOn ? @json(__('What they\'ll pay to move in')) : @json(__('Move-in amount (you\'ll invoice it yourself)'));
        q('[data-ta-rent-label]').textContent = @json(__('First rent')) + ' — ' + mon + (fm === 'full' || !proratable ? '' : ' (' + days + ' ' + @json(__('days')) + ')');
        q('[data-ta-rent]').textContent = TA_MONEY(firstRent);
        q('[data-ta-dep-label]').textContent = depLabel;
        q('[data-ta-dep]').textContent = TA_MONEY(deposit);
        q('[data-ta-total]').textContent = TA_MONEY(firstRent + deposit);
        q('[data-ta-sum-note]').textContent = payOn
            ? @json(__('One M-Pesa invoice after they sign. Rent then bills automatically from the following month.'))
            : '';
    }
    // % vs KES: the label and the marker follow the type.
    function taAdorn(sel) {
        var key = sel.dataset.taAmtType, modal = sel.closest('.ta-modal'), pct = sel.value === '{{ TYPE_PERCENTAGE }}';
        var lbl = modal.querySelector('[data-ta-amt-label="' + key + '"]');
        var names = { dep: [@json(__('Deposit (% of rent)')), @json(__('Deposit amount (KES)'))], late: [@json(__('Late fee (% of rent)')), @json(__('Late fee amount (KES)'))] };
        if (lbl) lbl.textContent = names[key][pct ? 0 : 1];
        modal.querySelector('[data-ta-amt-pre="' + key + '"]').hidden = pct;
        modal.querySelector('[data-ta-amt-suf="' + key + '"]').hidden = !pct;
    }
    // jQuery is loaded at the END of the page (layout), after this inline script — so the listeners are
    // attached once the document is ready, and every form's figures are filled in straight away.
    document.addEventListener('DOMContentLoaded', function () {
        // Switching unit refreshes rent / deposit / due day from that unit, then the figures.
        $(document).on('change', '.ta-modal [data-ta-unit]', function () {
            var modal = this.closest('.ta-modal'), d = (this.selectedOptions[0] || {}).dataset || {};
            modal.querySelector('input[name=general_rent]').value = d.rent || '';
            if (+d.due >= 1) modal.querySelector('input[name=due_date]').value = d.due;
            var t = modal.querySelector('select[name=security_deposit_type]');
            t.value = d.depType === '{{ TYPE_PERCENTAGE }}' ? '{{ TYPE_PERCENTAGE }}' : '{{ TYPE_FIXED }}';
            modal.querySelector('input[name=security_deposit]').value = +d.dep > 0 ? d.dep : '';
            taAdorn(t);
            taCalc(modal);
        });
        $(document).on('change input changeDate', '.ta-modal .ta-calc', function () { taCalc(this.closest('.ta-modal')); });
        $(document).on('change', '.ta-modal [data-ta-amt-type]', function () { taAdorn(this); });
        $(document).on('shown.bs.modal', '.ta-modal', function () { taCalc(this); });
        document.querySelectorAll('.ta-modal').forEach(function (m) { if (m.querySelector('[data-ta-sum]')) taCalc(m); });
    });

    function taPost(url) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': TA_CSRF, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (r) { return r.json(); });
    }

    // Generic pipeline action (activate / resend / re-reserve), optionally behind the CS confirm.
    function taAction(url, confirmOpts, toTenants) {
        var go = function () {
            taPost(url).then(function (res) {
                if (res.status) {
                    toastr.success(res.message);
                    var tid = res.data && res.data.tenant_id;
                    setTimeout(function () {
                        window.location.href = (toTenants && tid)
                            ? (@json(route('owner.tenant.index')) + '?first_invoice=' + tid)
                            : window.location.href;
                    }, 600);
                } else {
                    toastr.error(res.message || @json(__('Something went wrong.')));
                }
            }).catch(function () { toastr.error(@json(__('Something went wrong.'))); });
        };
        if (!confirmOpts) return go();
        csConfirm(confirmOpts).then(function (ok) { if (ok) go(); });
    }

    function taScreen(id, btn) {
        csConfirm({
            title: @json(__('Screen this applicant?')),
            message: @json(__('Looks up their rental-payment record by phone. Uses one screening from your allowance — only if a record is found.')),
            confirmText: @json(__('Screen'))
        }).then(function (ok) {
            if (!ok) return;
            var label = btn.innerHTML;
            var reset = function () { btn.disabled = false; btn.innerHTML = label; };
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + @json(__('Checking rental records…'));
            taPost(@json(route('owner.tenant.applications.screen', ['id' => '__ID__'])).replace('__ID__', id)).then(function (res) {
                if (!res.status) { reset(); toastr.error(res.message); return; }
                toastr.success(res.message);
                window.location.reload();
            }).catch(function () { reset(); toastr.error(@json(__('Something went wrong.'))); });
        });
    }
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {

    // ── Optional section toggle (per-card, inside assign modal) ───────
    document.querySelectorAll('.ta-optional-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = document.getElementById(btn.dataset.target);
            if (target) target.classList.toggle('open');
        });
    });

    // ── Reset modal forms on close ─────────────────────────────────────
    document.querySelectorAll('.modal').forEach(function (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function () {
            var form = modalEl.querySelector('form');
            if (form) form.reset();
            // Re-sync the agreement checkbox's label/template picker with its reset state.
            modalEl.querySelectorAll('input[type=checkbox][name=require_agreement], input[type=checkbox][name=require_payment]').forEach(function (cb) {
                cb.dispatchEvent(new Event('change'));
            });
            // Also close any open optional sections inside this modal
            modalEl.querySelectorAll('.ta-optional-section').forEach(function (s) {
                s.classList.remove('open');
            });
        });
    });
});
</script>

@endsection

@push('style')
    @include('common.layouts.datatable-style')
@endpush

@push('script')
    @include('common.layouts.datatable-script')
@endpush