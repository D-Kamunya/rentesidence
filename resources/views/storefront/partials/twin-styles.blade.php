{{-- Shared styling for the property twin and the all-properties page. Any button-styled <a> here
     MUST have "btn" in its class (the global link-hover colour would otherwise turn it blue). --}}
<style>
  .tw-herofoot{display:flex;flex-wrap:wrap;align-items:center;gap:14px;margin-top:18px}
  .tw-directions-btn{display:inline-block;color:#fff;font-weight:650;font-size:14px;border:1px solid rgba(255,255,255,.45);border-radius:999px;padding:9px 18px}
  .tw-directions-btn:hover,.tw-directions-btn:focus{color:#fff;background:rgba(255,255,255,.14);border-color:#fff}
  .tw-powered{display:inline-flex;align-items:center;gap:7px;color:rgba(255,255,255,.75);font-size:12.5px}
  .tw-powered img{height:18px}

  .sf .tw-block{margin-top:44px}
  .sf .tw-eyebrow{display:block;font-size:11.5px;font-weight:800;letter-spacing:.16em;text-transform:uppercase;color:#B9791A;margin-bottom:6px}
  .sf .tw-block h2,.sf .tw-sechead h2{font-family:var(--serif);font-size:26px;line-height:1.2;font-weight:600;margin:0;color:var(--stone-900)}
  .sf .tw-lead{margin:12px 0 0;color:var(--stone-700);font-size:15.5px;line-height:1.7;white-space:pre-line}
  .sf .tw-card{background:var(--card);border:1px solid var(--line);border-radius:20px;box-shadow:var(--shadow)}

  /* About: story on the left, the numbers on a dusk panel — full even when little is written */
  .tw-about{display:grid;grid-template-columns:1.45fr 1fr;overflow:hidden}
  .tw-about__story{padding:30px 32px}
  .tw-about__addr{display:flex;gap:9px;align-items:flex-start;margin-top:18px;padding-top:16px;border-top:1px solid var(--line);color:var(--stone-500);font-size:14px}
  .tw-about__addr svg{width:18px;height:18px;flex:none;color:var(--cs-blue)}
  .tw-stats{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:26px;align-content:center;
    background:radial-gradient(420px 200px at 100% 0,rgba(231,163,57,.28),transparent 65%),linear-gradient(140deg,#0B1B33,#144273)}
  .tw-stat{background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);border-radius:14px;padding:14px 16px}
  .tw-stat b{display:block;color:#fff;font-family:var(--serif);font-size:24px;line-height:1.2;overflow-wrap:anywhere}
  .tw-stat span{display:block;color:rgba(255,255,255,.66);font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;margin-top:4px}

  .tw-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px;margin:18px 0 0;padding:0;list-style:none}
  .tw-tile{display:flex;align-items:center;gap:13px;padding:15px 16px;background:var(--card);border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);font-weight:650;font-size:14.5px;color:var(--stone-900)}
  .tw-ico{display:inline-flex;align-items:center;justify-content:center;width:42px;height:42px;flex:none;border-radius:12px;background:linear-gradient(140deg,#EAF2FB,#D9E8F7);color:var(--cs-blue)}
  .tw-ico svg{width:21px;height:21px}
  .tw-rules{counter-reset:r;display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px;margin:18px 0 0;padding:0;list-style:none}
  .tw-rules li{counter-increment:r;display:flex;gap:13px;align-items:flex-start;padding:15px 16px;background:var(--card);border:1px solid var(--line);border-radius:16px;font-size:14.5px;line-height:1.55;color:var(--stone-700)}
  .tw-rules li::before{content:counter(r,decimal-leading-zero);font-family:var(--serif);font-weight:700;color:#B9791A;font-size:15px}

  .sf .tw-sechead{margin:44px 0 18px;scroll-margin-top:120px}
  .tw-sechead__meta{display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin-top:8px}
  .tw-sechead__count{color:var(--stone-500);font-size:14.5px}

  .tw-near{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:16px;margin-top:18px}
  .tw-place{overflow:hidden;display:flex;flex-direction:column}
  .tw-place__media{position:relative;aspect-ratio:16/9;display:flex;align-items:center;justify-content:center;color:rgba(255,255,255,.9);
    background:radial-gradient(260px 130px at 90% -10%,rgba(231,163,57,.40),transparent 62%),linear-gradient(140deg,#0E2444,#1B5690)}
  .tw-place__media img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
  .tw-place__media svg{width:44px;height:44px;opacity:.9}
  .tw-place__dist{position:absolute;left:12px;bottom:12px;background:rgba(8,18,34,.78);color:#fff;border-radius:99px;padding:4px 11px;font-size:12px;font-weight:700}
  .tw-place__body{padding:15px 17px 17px;display:flex;flex-direction:column;gap:5px;flex:1}
  .tw-place__body b{font-size:15.5px;color:var(--stone-900)}
  .tw-place__body p{margin:0;font-size:13.5px;line-height:1.5;color:var(--stone-500)}

  .sf .tw-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border-radius:12px;padding:12px 20px;font-weight:700;font-size:14px;border:1px solid transparent;transition:.16s}
  .sf .tw-btn svg{width:17px;height:17px}
  .sf .tw-btn--blue{background:var(--cs-blue);color:#fff}
  .sf .tw-btn--blue:hover{background:var(--cs-blue-2);color:#fff}
  .sf .tw-btn--amber{background:linear-gradient(120deg,#F3B24C,#E7932F);color:#1B1206}
  .sf .tw-btn--amber:hover{filter:brightness(1.06);color:#1B1206}
  .sf .tw-btn--wa{background:#128C5E;color:#fff}
  .sf .tw-btn--wa:hover{background:#0f7a52;color:#fff}
  .sf .tw-btn--line{background:#fff;color:var(--cs-blue);border-color:#CBDCEF;margin-top:auto;align-self:flex-start;padding:9px 14px;font-size:13px}
  .sf .tw-btn--line:hover{background:var(--cs-blue-tint);color:var(--cs-blue)}

  .tw-people{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;margin-top:48px}
  .tw-person{border-radius:22px;padding:30px;display:flex;flex-direction:column;gap:18px;box-shadow:var(--shadow)}
  .tw-person--contact{color:#fff;background:radial-gradient(460px 220px at 100% 0,rgba(231,163,57,.30),transparent 65%),linear-gradient(140deg,#0B1B33,#144273)}
  .tw-person--resident{background:linear-gradient(160deg,#FFFFFF,#EEF4FB);border:1px solid #D8E5F4}
  .sf .tw-person h2{font-family:var(--serif);font-size:24px;font-weight:600;margin:0;color:inherit}
  .sf .tw-person--contact h2{color:#fff}
  .sf .tw-person--contact .tw-eyebrow{color:#F3B24C}
  .sf .tw-panel{border-radius:16px;background:#fff;border:1px solid #DCE8F6;box-shadow:0 10px 24px -20px rgba(20,40,70,.45)}
  .sf .tw-panel--glass{background:rgba(255,255,255,.09);border-color:rgba(255,255,255,.18);box-shadow:inset 0 1px 0 rgba(255,255,255,.08);padding:16px}
  .tw-who{display:flex;align-items:center;gap:14px}
  .tw-avatar{width:54px;height:54px;flex:none;border-radius:50%;display:flex;align-items:center;justify-content:center;background:linear-gradient(140deg,#F3B24C,#E7932F);font-weight:800;font-size:19px;color:#1B1206}
  .tw-who div b{display:block;font-size:17px;color:#fff}
  .tw-who div .tw-role{display:inline-block;margin-top:5px;font-size:11px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;color:#FFD08A;background:rgba(231,163,57,.18);border-radius:99px;padding:3px 10px}
  .tw-phone{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:14px;padding:12px 14px;border-radius:12px;background:rgba(5,14,28,.38)}
  .tw-phone span{font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:rgba(255,255,255,.6)}
  .tw-phone b{color:#fff;font-size:15.5px;letter-spacing:.02em;overflow-wrap:anywhere;text-align:right}
  .tw-can{display:grid;gap:10px;margin:0;padding:0;list-style:none}
  .tw-can li{display:flex;align-items:center;gap:13px;padding:11px 13px;font-size:14.5px;font-weight:600;color:var(--stone-700)}
  .tw-can .tw-ico{width:38px;height:38px}
  .sf .tw-btn--ghost{background:rgba(255,255,255,.08);color:#fff;border-color:rgba(255,255,255,.4)}
  .sf .tw-btn--ghost:hover{background:rgba(255,255,255,.18);color:#fff}
  .tw-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:auto}
  .tw-brand{position:relative;overflow:hidden;border-radius:26px;margin:22px 0 56px;background-color:#06101F;background-size:cover;background-position:center right;box-shadow:var(--shadow)}
  .tw-brand::before{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(5,11,22,.95) 0%,rgba(5,11,22,.86) 42%,rgba(5,11,22,.45) 72%,rgba(5,11,22,.2) 100%)}
  .tw-brand__inner{position:relative;padding:40px 42px;max-width:700px;color:#fff}
  .tw-brand__title{display:flex;align-items:center;gap:16px;margin-top:6px}
  .tw-brand__title img{height:58px;flex:none}
  .sf .tw-brand .tw-eyebrow{color:#F3B24C}
  .sf .tw-brand h2{font-family:var(--serif);font-size:clamp(22px,2.6vw,28px);line-height:1.15;font-weight:700;color:#fff;margin:0}
  .sf .tw-brand .tw-brand__tagline{margin:18px 0 0;font-family:var(--serif);font-size:clamp(30px,4.4vw,48px);line-height:1.08;font-weight:700;letter-spacing:-.01em;color:#fff}
  .sf .tw-brand .tw-brand__tagline span{color:#5CA0E6}
  .sf .tw-brand .tw-brand__lead{margin:16px 0 0;font-family:var(--serif);font-size:20px;font-weight:600;line-height:1.35;color:#FFD9A0}
  .sf .tw-brand p{margin:10px 0 0;font-size:15.5px;line-height:1.7;color:rgba(255,255,255,.84)}
  .tw-brand__pillars{display:flex;flex-wrap:wrap;gap:9px;margin:20px 0 22px;padding:0;list-style:none}
  .tw-brand__pillars li{display:flex;align-items:center;gap:8px;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.08);border-radius:99px;padding:8px 14px;font-size:13px;font-weight:650}
  .tw-brand__pillars svg{width:16px;height:16px;color:#F3B24C}
  .tw-brand__note{margin-top:24px;padding-top:16px;border-top:1px solid rgba(255,255,255,.14);font-size:12.5px;line-height:1.6;color:rgba(255,255,255,.62)}
  /* All-properties page: photo banner (top) + this summary (bottom) read as ONE card per property. */
  .sf .sf-propbanner--joined{margin-bottom:0;border-radius:16px 16px 0 0;box-shadow:none}
  .sf-propsum{background:var(--card);border:1px solid var(--line);border-top:0;border-radius:0 0 16px 16px;box-shadow:var(--shadow-sm);margin:0 0 20px;overflow:hidden}
  .sf-propsum__facts{display:grid;grid-template-columns:repeat(var(--n,3),minmax(0,1fr));background:#F6F8FB;border-bottom:1px solid var(--line)}
  .sf-propsum__fact{padding:13px 22px;min-width:0}
  .sf-propsum__fact + .sf-propsum__fact{border-left:1px solid var(--line)}
  .sf-propsum__fact b{display:block;font-family:var(--serif);font-size:19px;line-height:1.25;color:var(--stone-900);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .sf-propsum__fact span{display:block;margin-top:2px;font-size:10.5px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;color:var(--stone-500)}
  .sf-propsum__body{display:flex;flex-wrap:wrap;gap:16px 24px;align-items:center;justify-content:space-between;padding:18px 22px 20px}
  .sf-propsum__text{flex:1 1 320px;min-width:0}
  .sf-propsum__text p{margin:0;color:var(--stone-700);font-size:14.5px;line-height:1.6;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
  .sf-propsum__text .tw-chips{margin-top:10px}
  .sf .sf-propsum__cta{flex:none;padding:11px 18px}
  @media (max-width:575.98px){
    .sf-propsum__fact{padding:11px 14px}
    .sf-propsum__fact b{font-size:16px}
    .sf-propsum__fact span{font-size:9.5px;letter-spacing:.06em}
    .sf-propsum__body{padding:16px}
    .sf .sf-propsum__cta{width:100%}
  }
  .tw-chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
  .tw-chip{display:inline-flex;align-items:center;gap:6px;background:var(--cs-blue-tint);color:var(--cs-blue);border-radius:999px;padding:6px 12px;font-size:12.5px;font-weight:650}
  .tw-chip svg{width:14px;height:14px}

  @media(max-width:760px){
    .tw-about{grid-template-columns:1fr}
    .tw-about__story{padding:24px 20px}
    .tw-stats{padding:18px}
    .tw-person{padding:24px 20px}
    .tw-brand__inner{padding:30px 22px}
    .tw-brand__title{gap:12px}
    .tw-brand__title img{height:44px}
    .tw-brand .tw-actions .tw-btn{flex:1 1 100%}
    .tw-brand::before{background:linear-gradient(180deg,rgba(5,11,22,.92),rgba(5,11,22,.86))}
    .tw-people{grid-template-columns:1fr}
    .sf .tw-tiles{grid-template-columns:1fr 1fr;gap:10px}
    .tw-tile{gap:10px;padding:12px;font-size:13.5px}
    .tw-ico{width:36px;height:36px}
    .tw-rules{grid-template-columns:1fr}
    .tw-actions .tw-btn{flex:1 1 140px}
  }
</style>
