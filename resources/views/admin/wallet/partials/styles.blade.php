{{-- Shared look of the two Wallets & Withdrawals tabs (owners + affiliates): page header, KPIs, panels, tables, balances list, drawer. --}}
<style>
:root {
    --blue:#185FA5;--blue-hover:#0F4A84;--blue-light:#E6F1FB;--blue-border:#B5D4F4;--blue-faint:#185ea56e;
    --green:#1D9E75;--green-dark:#0F6E56;--green-light:#E1F5EE;
    --amber:#854F0B;--amber-light:#FAEEDA;--amber-border:#F5D9A8;
    --red:#993C1D;--red-light:#FAECE7;--purple:#534AB7;
    --gray-900:#111827;--gray-700:#374151;--gray-500:#6b7280;--gray-400:#9ca3af;
    --gray-200:#e5e7eb;--gray-100:#f3f4f6;--gray-50:#fafafa;--white:#ffffff;
}
.cm-header{display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:1rem;margin-bottom:24px}
.cm-breadcrumb{display:flex;align-items:center;gap:5px;list-style:none;padding:0;margin:0 0 8px;font-size:12px;color:var(--gray-400)}
.cm-breadcrumb li:not(:last-child)::after{content:'';display:inline-block;width:5px;height:5px;border-right:1.5px solid #d1d5db;border-top:1.5px solid #d1d5db;transform:rotate(45deg);margin-left:5px;opacity:.5}
.cm-breadcrumb a{display:inline-flex;align-items:center;gap:4px;color:var(--blue);text-decoration:none;font-weight:500}
.cm-page-title{font-size:22px;font-weight:500;color:var(--gray-900);margin:0 0 4px}
.cm-page-sub{font-size:13px;color:var(--gray-500);margin:0}
.cm-kpi-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:20px}
.cm-kpi{background:var(--white);border:0.5px solid var(--blue-faint);border-radius:14px;padding:20px;display:flex;flex-direction:column;gap:10px;position:relative;overflow:hidden;transition:all .25s ease;box-shadow:0 4px 12px rgba(0,0,0,.04),0 0 0 1px rgba(24,95,165,.05),0 6px 18px rgba(24,95,165,.06)}
.cm-kpi:hover{border-color:var(--blue);transform:translateY(-3px);box-shadow:0 10px 25px rgba(0,0,0,.06),0 0 0 1px rgba(24,95,165,.12),0 12px 30px rgba(24,95,165,.18)}
.cm-kpi__top{display:flex;align-items:center;gap:10px}
.cm-kpi__icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.cm-kpi__icon--blue{background:var(--blue-light);color:var(--blue)}
.cm-kpi__icon--amber{background:var(--amber-light);color:var(--amber)}
.cm-kpi__icon--green{background:var(--green-light);color:var(--green)}
.cm-kpi__icon--purple{background:#EEEDF9;color:var(--purple)}
.cm-kpi__label{font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400);margin:0}
.cm-kpi__value{font-size:22px;font-weight:700;color:var(--gray-900);margin:0;line-height:1}
.cm-kpi__sub{font-size:11px;color:var(--gray-400);margin:0}
.cm-kpi__bar{position:absolute;bottom:0;left:0;right:0;height:3px}
.cm-kpi__bar--blue{background:var(--blue)}.cm-kpi__bar--amber{background:#F59E0B}.cm-kpi__bar--green{background:var(--green)}.cm-kpi__bar--purple{background:var(--purple)}
.cm-panel{background:var(--white);border:0.5px solid var(--blue-faint);border-radius:12px;overflow:hidden;margin-bottom:20px;box-shadow:0 4px 12px rgba(0,0,0,.04),0 0 0 1px rgba(24,95,165,.05),0 6px 18px rgba(24,95,165,.06)}
.cm-panel:last-child{margin-bottom:0}
.cm-panel__head{display:flex;align-items:center;gap:10px;padding:16px 20px;border-bottom:0.5px solid var(--gray-200);background:var(--gray-50);flex-wrap:wrap}
.cm-panel__icon{width:34px;height:34px;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.cm-panel__icon--blue{background:var(--blue-light);color:var(--blue)}
.cm-panel__icon--green{background:var(--green-light);color:var(--green)}
.cm-panel__icon--amber{background:var(--amber-light);color:var(--amber)}
.cm-panel__title{font-size:14px;font-weight:600;color:var(--gray-900);margin:0}
.cm-count-badge{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;background:var(--red);color:var(--white);font-size:11px;font-weight:700;border-radius:20px;padding:0 5px}

/* Multiple filters side by side */
.cm-filters{display:flex;align-items:center;gap:10px;margin-left:auto}
.cm-filter{display:flex;align-items:center;gap:8px}
.cm-filter__label{font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-400)}
.cm-filter__wrap{display:flex;align-items:center;gap:6px;border:0.5px solid var(--gray-200);border-radius:7px;padding:5px 10px;background:var(--white);color:var(--gray-500)}
.cm-filter__select{border:none;outline:none;background:transparent;font-size:12px;color:var(--gray-700);cursor:pointer;padding:0}
.cm-filter__wrap:focus-within{border-color:var(--blue);box-shadow:0 0 0 3px rgba(24,95,165,.08)}

.cm-table{width:100%;border-collapse:collapse}
.cm-table thead th{padding:.65rem 1rem;font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:var(--gray-500);background:var(--gray-50);border-bottom:0.5px solid var(--gray-200);text-align:left;white-space:nowrap}
.cm-table tbody td{padding:.8rem 1rem;font-size:13px;color:var(--gray-700);border-bottom:0.5px solid var(--gray-100);vertical-align:middle}
.cm-table tbody tr:last-child td{border-bottom:none}
.cm-table tbody tr:nth-child(even) td{background:var(--gray-50)}
.cm-table tbody tr:hover td{background:var(--gray-100)}
.cm-muted{color:var(--gray-500);font-size:12px}.cm-date{color:var(--gray-500);white-space:nowrap;font-size:12px}
.cm-desc{max-width:180px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.cm-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.cm-num--net{font-weight:600;color:var(--green-dark)}.cm-num--commission{color:var(--amber)}.cm-na{color:var(--gray-200)}
.cm-empty{text-align:center;padding:2.5rem 1rem !important;color:var(--gray-400)}
.cm-empty__icon{display:flex;justify-content:center;margin-bottom:8px;color:var(--gray-200)}.cm-empty p{font-size:13px;margin:0}
.cm-pagination{padding:14px 20px;border-top:0.5px solid var(--gray-200);background:var(--gray-50);display:flex;justify-content:flex-end}
.cm-owner-cell{display:flex;align-items:center;gap:9px}
.cm-avatar{width:30px;height:30px;border-radius:8px;background:var(--blue);color:var(--white);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0;border:2px solid var(--blue-light)}
.cm-avatar--amber{background:#B45309;border-color:var(--amber-light)}
.cm-owner-name{font-size:13px;font-weight:500;color:var(--gray-900)}.cm-owner-email{font-size:11px;color:var(--gray-400)}
.cm-badge{display:inline-flex;padding:3px 10px;border-radius:99px;font-size:12px;font-weight:700;border:0.5px solid transparent}
.cm-badge--blue{background:var(--blue-light);color:var(--blue);border-color:var(--blue-border)}
.cm-badge--amber{background:var(--amber-light);color:var(--amber);border-color:var(--amber-border)}
.cm-rate-pill{display:inline-flex;align-items:center;padding:2px 7px;border-radius:99px;background:var(--amber-light);color:var(--amber);border:0.5px solid var(--amber-border);font-size:10px;font-weight:500}
.cm-txn-badge{display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:500;border:0.5px solid transparent}
.cm-txn-badge__dot{width:6px;height:6px;border-radius:50%;background:currentColor;opacity:.7}
.cm-txn-badge--credit{background:var(--green-light);color:var(--green-dark)}
.cm-txn-badge--debit{background:var(--red-light);color:var(--red)}
.cm-txn-badge--withdrawal{background:#EEEDF9;color:var(--purple)}
.cm-txn-badge--refund{background:var(--amber-light);color:var(--amber);border-color:var(--amber-border)}

/* ── Source badges ── */
.cm-source-badge{display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:99px;font-size:10px;font-weight:600;white-space:nowrap}
.cm-source-badge--rent{background:#EDE9FE;color:#5B21B6;border:0.5px solid #C4B5FD}
.cm-source-badge--withdrawal{background:#FCEBEB;color:#A32D2D;border:0.5px solid #F0B4B4}
.cm-source-badge--token{background:#E1F5EE;color:#0F6E56;border:0.5px solid #9FDCC6}
.cm-source-badge--marketplace{background:var(--blue-light);color:var(--blue);border:0.5px solid var(--blue-border)}

.cm-action-group{display:flex;gap:6px}
.cm-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:7px;font-size:11px;font-weight:500;border:0.5px solid transparent;cursor:pointer;transition:all .13s}
.cm-btn--approve{background:var(--green-light);color:var(--green-dark);border-color:#A7DFC9}
.cm-btn--approve:hover{background:var(--green);color:var(--white);border-color:var(--green)}
.cm-btn--reject{background:var(--red-light);color:var(--red);border-color:#f5c4b8}
.cm-btn--reject:hover{background:var(--red);color:var(--white);border-color:var(--red)}
.cm-link{display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:500;color:var(--blue);text-decoration:none;transition:gap .13s}
.cm-link:hover{gap:7px;color:var(--blue-hover)}
.cm-kpi__icon--red{background:var(--red-light);color:var(--red)}
.cm-avatar--purple{background:var(--purple);border-color:#EEEDF9}

/* Balances list */
.wa-panel .cm-panel__head{justify-content:space-between}
.wa-panel .cm-panel__head:has(+ [hidden]){border-bottom:none}
.wa-toggle{display:inline-flex;align-items:center;gap:10px;background:none;border:none;padding:4px 0;cursor:pointer;color:var(--blue)}
.wa-toggle__chev{transition:transform .15s}
.wa-toggle[aria-expanded="true"] .wa-toggle__chev{transform:rotate(90deg)}
.wa-count{font-size:11.5px;font-weight:600;color:var(--blue);background:var(--blue-light);border-radius:99px;padding:2px 9px}
.wa-search{display:flex;align-items:center;gap:8px;flex:0 1 420px;margin:0}
.wa-search input{flex:1;min-width:0;border:1px solid var(--gray-200);border-radius:8px;padding:7px 11px;font-size:13px;background:var(--white);color:var(--gray-900)}
.wa-search input:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(24,95,165,.1)}
.wa-search button{border:none;border-radius:8px;background:var(--blue);color:var(--white);font-size:12.5px;font-weight:600;padding:8px 14px;cursor:pointer}
.wa-search button:hover{background:var(--blue-hover)}
.wa-search a.wa-clear{font-size:12.5px;color:var(--gray-500);text-decoration:none}
.wa-name{background:none;border:none;padding:0;font-size:13px;font-weight:500;color:var(--blue);cursor:pointer;text-align:left}
.wa-name:hover{color:var(--blue-hover);text-decoration:underline}
.wa-toggle:focus-visible,.wa-name:focus-visible,.wd-close:focus-visible{outline:2px solid var(--blue);outline-offset:3px;border-radius:4px}

/* Account drawer */
.wd-overlay{position:fixed;inset:0;background:rgba(17,24,39,.4);z-index:99998;display:flex;justify-content:flex-end}
.wd-overlay[hidden]{display:none}
.wd-panel{background:var(--white);width:100%;max-width:520px;height:100%;display:flex;flex-direction:column;box-shadow:-8px 0 30px rgba(0,0,0,.12);animation:wdIn .25s ease}
@keyframes wdIn{from{transform:translateX(100%)}to{transform:none}}
@media(prefers-reduced-motion:reduce){.wd-panel{animation:none}}
.wd-head{display:flex;align-items:center;gap:12px;padding:20px;border-bottom:.5px solid var(--gray-200);background:var(--gray-50)}
.wd-avatar{width:40px;height:40px;font-size:16px}
.wd-title{font-size:16px;font-weight:600;color:var(--gray-900);margin:0}
.wd-sub{font-size:12px;color:var(--gray-500);margin:2px 0 0;overflow-wrap:anywhere}
.wd-close{margin-left:auto;flex-shrink:0;width:32px;height:32px;border-radius:8px;border:.5px solid var(--gray-200);background:var(--gray-100);color:var(--gray-500);font-size:20px;line-height:1;cursor:pointer}
.wd-body{flex:1;overflow-y:auto;padding:20px}
.wd-message{text-align:center;color:var(--gray-500);font-size:13px;padding:50px 0;margin:0}
.wd-stats{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:16px}
.wd-stat{background:var(--gray-50);border:.5px solid var(--gray-200);border-radius:10px;padding:14px;display:flex;flex-direction:column;gap:4px}
.wd-stat__label{font-size:11px;color:var(--gray-500)}
.wd-stat__value{font-size:17px;font-weight:700;font-variant-numeric:tabular-nums}
.wd-tone--blue{color:var(--blue)}.wd-tone--green{color:var(--green-dark)}.wd-tone--amber{color:var(--amber)}.wd-tone--purple{color:var(--purple)}
.wd-pending{background:var(--amber-light);border:.5px solid var(--amber-border);color:var(--amber);border-radius:8px;padding:10px 12px;font-size:12.5px;font-weight:600;margin:0 0 16px}
.wd-section{font-size:13px;font-weight:600;color:var(--gray-900);margin:18px 0 8px}
.wd-empty{font-size:12.5px;color:var(--gray-500);margin:0}
.wd-table-wrap{overflow:auto;max-height:260px;border:.5px solid var(--gray-200);border-radius:8px}
.wd-table{width:100%;border-collapse:collapse;font-size:12px}
.wd-table th{position:sticky;top:0;background:var(--gray-50);text-align:left;font-size:11px;font-weight:500;color:var(--gray-500);padding:8px 10px;white-space:nowrap}
.wd-table td{padding:8px 10px;border-top:.5px solid var(--gray-100);color:var(--gray-700);white-space:nowrap}
.wd-strong{font-weight:600;color:var(--green-dark)}
.wd-pill{display:inline-block;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:600}
.wd-pill--green{background:var(--green-light);color:var(--green-dark)}.wd-pill--amber{background:var(--amber-light);color:var(--amber)}
.wd-pill--red{background:var(--red-light);color:var(--red)}.wd-pill--blue{background:var(--blue-light);color:var(--blue)}
.wd-panel a.wd-link{display:block;text-align:center;margin:14px 20px 18px;padding:10px;border-radius:8px;background:var(--blue);color:#fff;font-size:13px;font-weight:600;text-decoration:none}
.wd-panel a.wd-link:hover{background:var(--blue-hover);color:#fff}
.wd-panel a.wd-link[hidden]{display:none}
@media(max-width:700px){.wa-search{flex:1 1 100%}}
@media(max-width:1200px){.cm-kpi-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:600px){.cm-kpi-grid{grid-template-columns:1fr}}
</style>
