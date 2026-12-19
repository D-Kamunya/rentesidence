<style>
  .atm-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:16px;}
  .atm-head h1{font-size:22px;font-weight:700;color:#1b1e22;margin:0 0 4px;}
  .atm-head p{color:#6b7280;font-size:13.5px;margin:0;max-width:70ch;}
  .atm-back{display:inline-block;font-size:12.5px;font-weight:600;color:#185FA5;text-decoration:none;margin-bottom:6px;}
  .atm-status{font-size:12px;font-weight:700;padding:6px 12px;border-radius:999px;background:#f3f4f6;color:#6b7280;white-space:nowrap;}
  .atm-status.is-on{background:#E1F5EE;color:#0F6E56;}
  .atm-note{background:#FEF3E7;border:1px solid #f3dbb3;color:#854F0B;border-radius:10px;padding:10px 14px;font-size:13px;margin-bottom:16px;}
  .atm-kpis{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:18px;}
  @media(max-width:1100px){.atm-kpis{grid-template-columns:repeat(2,minmax(0,1fr));}}
  @media(max-width:640px){.atm-kpis{grid-template-columns:1fr;}}
  .atm-kpi{background:#fff;border:1px solid #ececec;border-radius:14px;padding:14px 16px;display:flex;flex-direction:column;gap:2px;}
  .atm-kpi span{font-size:12px;font-weight:700;color:#10294D;}
  .atm-kpi b{font-size:22px;font-weight:800;color:#0B1E3A;line-height:1.25;}
  .atm-kpi b em{font-style:normal;font-size:13px;font-weight:600;color:#6b8bab;}
  .atm-kpi small{font-size:11.5px;color:#9aa2ad;line-height:1.4;}
  .atm-kpi--key{border-color:#cfe1f3;background:#F4F8FD;}
  .atm-kpi--warn{border-color:#f0b8b0;background:#FDF3F1;}
  .atm-kpi--warn b{color:#B42318;}
  .atm-card{background:#fff;border:1px solid #ececec;border-radius:14px;overflow:hidden;box-shadow:0 1px 3px rgba(16,24,40,.04);margin-bottom:12px;}
  .atm-card__head{padding:12px 16px;border-bottom:1px solid #eee;background:#fafafa;font-size:13.5px;font-weight:700;color:#10294D;}
  .atm-table{width:100%;border-collapse:collapse;}
  .atm-table th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9aa2ad;font-weight:600;padding:11px 16px;border-bottom:1px solid #eee;background:#fafafa;white-space:nowrap;}
  .atm-table td{padding:12px 16px;border-bottom:1px solid #f3f0ea;font-size:13.5px;color:#333;vertical-align:middle;}
  .atm-table .r{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;}
  .atm-table tr.is-zero td{color:#b6bcc6;}
  .atm-table tr.is-total td{font-weight:700;color:#0F2A4A;}
  .atm-name{font-weight:650;color:#1b1e22;}
  .atm-meta{font-size:12px;color:#9aa2ad;}
  .atm-pill{display:inline-block;font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:999px;margin-left:4px;}
  .atm-pill.is-ok{background:#E1F5EE;color:#0F6E56;} .atm-pill.is-off{background:#f3f4f6;color:#6b7280;}
  .atm-flag{display:inline-block;font-size:11.5px;font-weight:700;color:#B42318;background:#FDECEA;border-radius:999px;padding:3px 9px;}
  .atm-flagtext{font-size:12px;color:#B42318;margin-top:4px;max-width:46ch;line-height:1.4;}
  .atm-btn{display:inline-block;font-size:12.5px;font-weight:650;padding:6px 12px;border-radius:8px;border:1px solid #d7dbe0;background:#fff;color:#185FA5 !important;text-decoration:none;white-space:nowrap;}
  .atm-btn:hover{border-color:#185FA5;background:#f3f8fd;}
  .atm-empty{padding:28px;text-align:center;color:#9aa2ad;}
  .atm-foot{font-size:12px;color:#9aa2ad;margin:6px 2px 0;}
  .atm-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
  @media(max-width:900px){.atm-grid{grid-template-columns:1fr;}}
</style>
