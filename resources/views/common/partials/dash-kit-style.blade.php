{{-- Dashboard kit (2026-12-28): the hero, KPI cards, collection ring, quick actions, activity feed, picture cards,
     toolkit and card polish, shared by the owner and admin dashboards (moved verbatim from owner/dashboard). --}}
<style>
    /* ══ Personal hero — the owner's own building behind a dusk shade ══ */
    .dh-hero {
        position: relative; overflow: hidden; border-radius: 20px; min-height: 232px; color: #E6EEF8;
        background:
            radial-gradient(70% 120% at 100% 110%, rgba(239, 140, 52, .42) 0%, rgba(239, 140, 52, 0) 60%),
            radial-gradient(60% 90% at 0% -20%, rgba(56, 189, 248, .20) 0%, rgba(56, 189, 248, 0) 60%),
            linear-gradient(135deg, #0B1E3A 0%, #10294D 50%, #185FA5 130%);
        box-shadow: 0 18px 40px -22px rgba(11, 30, 58, .7);
    }
    .dh-slide {
        position: absolute; inset: 0; background-size: cover; background-position: center;
        opacity: 0; transform: scale(1.04); transition: opacity 1.2s ease, transform 7s ease;
    }
    .dh-slide.is-on { opacity: 1; transform: scale(1); }
    .dh-skyline { position: absolute; right: 0; bottom: 0; height: 88%; width: 60%; }
    .dh-hero__shade { position: absolute; inset: 0; pointer-events: none; }
    .dh-hero.has-photo .dh-hero__shade {
        background:
            linear-gradient(90deg, rgba(11, 30, 58, .94) 0%, rgba(11, 30, 58, .78) 38%, rgba(11, 30, 58, .25) 70%, rgba(11, 30, 58, .45) 100%),
            linear-gradient(0deg, rgba(239, 123, 45, .22) 0%, rgba(239, 123, 45, 0) 45%);
    }
    .dh-hero__body {
        position: relative; z-index: 1; padding: 26px 28px; min-height: 232px;
        display: flex; justify-content: space-between; align-items: stretch; gap: 20px; flex-wrap: wrap;
    }
    .dh-hero__main { max-width: 560px; align-self: center; }
    .dh-hero__eyebrow { font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: #FFD08A; font-weight: 700; }
    .dh-hero__title { font-size: 32px; font-weight: 800; color: #fff; margin: 8px 0 6px; letter-spacing: -.015em; line-height: 1.15; text-shadow: 0 2px 14px rgba(0, 0, 0, .25); }
    .dh-hero__sub { font-size: 14.5px; color: rgba(230, 238, 248, .85); margin: 0 0 14px; }
    .dh-hero__link, .dh-hero__link:hover { color: #FFD08A !important; font-weight: 600; text-decoration: none; margin-left: 6px; white-space: nowrap; }
    .dh-hero__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .dh-chip {
        display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600;
        padding: 5px 11px; border-radius: 99px; color: #fff;
        background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .2); backdrop-filter: blur(6px);
    }
    .dh-chip--good { background: rgba(52, 211, 153, .22); border-color: rgba(52, 211, 153, .5); }
    .dh-chip--mid  { background: rgba(251, 191, 36, .2); border-color: rgba(251, 191, 36, .5); }
    .dh-chip--low  { background: rgba(251, 146, 60, .22); border-color: rgba(251, 146, 60, .55); }
    .dh-hero__side { display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between; gap: 10px; min-width: 220px; }
    .dh-switch {
        display: inline-flex; align-items: center; gap: 6px; margin: 0; cursor: pointer;
        background: rgba(255, 255, 255, .95); color: #10294D; border-radius: 11px; padding: 7px 10px;
        box-shadow: 0 6px 16px -8px rgba(0, 0, 0, .5); font-weight: 700; font-size: 13px;
    }
    .dh-switch select { border: 0; background: transparent; font-weight: 700; color: #10294D; appearance: none; -webkit-appearance: none; padding-right: 2px; max-width: 190px; cursor: pointer; outline: none; }
    .dh-hero__wallet {
        background: rgba(11, 30, 58, .45); border: 1px solid rgba(255, 255, 255, .16);
        border-radius: 14px; padding: 12px 16px; backdrop-filter: blur(8px); min-width: 220px;
    }
    .dh-hero__label { font-size: 11.5px; color: rgba(230, 238, 248, .75); letter-spacing: .03em; display: flex; align-items: center; gap: 5px; }
    .dh-hero__money { font-size: 21px; font-weight: 800; color: #fff; line-height: 1.25; }
    .dh-hero__fine { font-size: 11.5px; color: rgba(230, 238, 248, .65); display: inline-block; margin-top: 2px; }
    .dh-hero__fine.dh-hero__link { margin-left: 0; }
    .dh-eye { background: transparent; border: 0; cursor: pointer; color: rgba(255, 255, 255, .7); padding: 2px; line-height: 0; }
    .dh-caption {
        display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #fff;
        background: rgba(0, 0, 0, .35); border-radius: 99px; padding: 5px 12px; backdrop-filter: blur(6px);
        text-decoration: none;
    }
    .dh-caption--nudge, .dh-caption--nudge:hover { color: #FFD08A !important; border: 1px dashed rgba(255, 208, 138, .55); background: rgba(11, 30, 58, .4); }
    @media (max-width: 767px) {
        .dh-hero__body { padding: 20px; }
        .dh-hero__title { font-size: 24px; }
        .dh-hero__side { align-items: stretch; width: 100%; }
        .dh-hero.has-photo .dh-hero__shade { background: linear-gradient(180deg, rgba(11, 30, 58, .9) 0%, rgba(11, 30, 58, .7) 60%, rgba(11, 30, 58, .85) 100%); }
    }

    /* ══ KPI cards — expected / collected / occupancy / outstanding ══ */
    .kpi {
        --c: #185FA5; --c2: #E6F1FB;
        position: relative; height: 100%; background: #fff; border: 1px solid #e8edf3; border-radius: 16px;
        padding: 16px 16px 10px; overflow: hidden; box-shadow: 0 1px 2px rgba(16, 41, 77, .04);
        transition: transform .2s, box-shadow .2s;
    }
    .kpi:hover { transform: translateY(-2px); box-shadow: 0 12px 26px -14px rgba(16, 41, 77, .3); }
    .kpi--col { --c: #16A34A; --c2: #DCFCE7; }
    .kpi--occ { --c: #7C3AED; --c2: #EDE9FE; }
    .kpi--out { --c: #EA580C; --c2: #FFEDD5; }
    .kpi__top { display: flex; gap: 12px; align-items: flex-start; }
    .kpi__icon {
        width: 44px; height: 44px; border-radius: 50%; flex-shrink: 0; display: grid; place-items: center;
        background: var(--c); color: #fff; font-size: 21px; box-shadow: 0 8px 16px -8px var(--c);
    }
    .kpi__label { font-size: 13px; font-weight: 700; color: #10294D; }
    .kpi__value { font-size: 22px; font-weight: 800; color: #0B1E3A; letter-spacing: -.01em; line-height: 1.25; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kpi__sub { font-size: 12px; font-weight: 600; color: var(--c); margin-top: 2px; }
    .kpi__sub.is-warn { color: #B91C1C; }
    .kpi__note { font-size: 11.5px; font-weight: 500; color: #64748B; margin-top: 2px; }
    .kpi__spark { display: block; width: 100%; height: 38px; margin-top: 8px; }
    .kpi__line { fill: none; stroke: var(--c); stroke-width: 2; vector-effect: non-scaling-stroke; stroke-linejoin: round; stroke-linecap: round; }
    .kpi__area { fill: var(--c2); opacity: .9; }
    .kpi__units { display: flex; flex-wrap: wrap; gap: 3px; margin-top: 12px; }
    .kpi__units span { width: 9px; height: 9px; border-radius: 3px; background: var(--c2); }
    .kpi__units span.on { background: var(--c); }
    @media (max-width: 575px) { .kpi__value { font-size: 17px; } .kpi__icon { width: 36px; height: 36px; font-size: 17px; } }

    /* ══ Collection progress ══ */
    .dash-card__meta { font-size: 12px; color: #64748b; }
    .cp-ring { position: relative; width: 132px; height: 132px; flex-shrink: 0; }
    .cp-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    .cp-ring__bg { fill: none; stroke: #E6F1FB; stroke-width: 13; }
    .cp-ring__fg { fill: none; stroke: #185FA5; stroke-width: 13; stroke-linecap: round; transition: stroke-dasharray 1s ease; }
    .cp-ring__txt { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .cp-ring__txt strong { font-size: 28px; font-weight: 800; color: #0B1E3A; line-height: 1; }
    .cp-ring__txt span { font-size: 11.5px; color: #64748b; margin-top: 3px; }
    .cp-legend { font-size: 13px; color: #475569; min-width: 170px; }
    .cp-legend > div { display: flex; align-items: center; gap: 8px; padding: 5px 0; }
    .cp-legend b { margin-left: auto; color: #0B1E3A; font-weight: 700; white-space: nowrap; }
    .cp-legend__total { border-top: 1px dashed #e2e8f0; margin-top: 4px; padding-top: 8px !important; font-weight: 700; color: #10294D !important; }
    .cp-legend__cash { font-size: 12px; color: #64748B; }
    .cp-legend__cash i { font-size: 13px; color: #185FA5; }
    .cp-legend__cash b { font-weight: 600 !important; color: #334155 !important; }
    .dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
    .dot--col { background: #185FA5; } .dot--out { background: #FDBA74; }
    .cp-status { display: flex; align-items: center; gap: 8px; margin-top: 14px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; font-weight: 600; }
    .cp-status a { margin-left: auto; font-weight: 700; text-decoration: none; white-space: nowrap; color: inherit !important; }
    .cp-status i { font-size: 16px; }
    .cp-status--good { background: #DCFCE7; color: #166534; }
    .cp-status--mid  { background: #FEF3C7; color: #92400E; }
    .cp-status--low  { background: #FFEDD5; color: #9A3412; }
    .cp-status--info { background: #E6F1FB; color: #0C447C; }

    /* ══ Quick actions — dark brand panel ══ */
    .qa {
        border-radius: 16px; padding: 18px; color: #fff;
        background:
            radial-gradient(90% 70% at 100% 100%, rgba(239, 140, 52, .35) 0%, rgba(239, 140, 52, 0) 60%),
            linear-gradient(150deg, #0B1E3A 0%, #10294D 55%, #185FA5 140%);
        box-shadow: 0 14px 30px -18px rgba(11, 30, 58, .7);
    }
    .qa__title { font-size: 17px; font-weight: 800; margin-bottom: 14px; }
    .qa__grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .qa__tile, .qa__tile:hover {
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 7px; text-align: center;
        min-height: 92px; padding: 10px 6px; border-radius: 12px; color: #fff !important; text-decoration: none;
        font-size: 12.5px; font-weight: 700; line-height: 1.25;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .14);
        transition: background .15s, transform .15s;
    }
    .qa__tile:hover { background: rgba(255, 255, 255, .16); transform: translateY(-2px); }
    .qa__tile i { font-size: 24px; color: #FFD08A; }
    .qa__tile small { font-size: 10.5px; font-weight: 600; color: rgba(255, 255, 255, .7); }
    .qa__tile--up, .qa__tile--up:hover { background: linear-gradient(100deg, #FFD08A 0%, #E7A339 40%, #EF7B2D 100%); color: #1A1206 !important; border: 0; }
    .qa__tile--up i { color: #1A1206; }

    /* ══ Recent activity ══ */
    .act { display: flex; align-items: center; gap: 12px; padding: 11px 1.1rem; border-bottom: 1px solid #f1f5f9; transition: background .15s; }
    .act:last-child { border-bottom: 0; }
    .act:hover { background: #F8FAFD; }
    .act__ic { width: 36px; height: 36px; border-radius: 10px; display: grid; place-items: center; font-size: 18px; flex-shrink: 0; }
    .act__ic--paid { background: #DCFCE7; color: #16A34A; }
    .act__ic--ticket { background: #FFEDD5; color: #EA580C; }
    .act__ic--tenant { background: #E6F1FB; color: #185FA5; }
    .act__body { min-width: 0; flex: 1; display: flex; flex-direction: column; }
    .act__t { font-size: 13px; font-weight: 700; color: #0B1E3A; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act__s { font-size: 11.5px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act__b { font-size: 10.5px; font-weight: 700; padding: 3px 9px; border-radius: 99px; flex-shrink: 0; }
    .act__b--paid { background: #DCFCE7; color: #166534; }
    .act__b--ticket { background: #FFEDD5; color: #9A3412; }
    .act__b--tenant { background: #E6F1FB; color: #0C447C; }

    /* ══ Your properties — picture cards that slide ══ */
    .pc-track { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; scroll-behavior: smooth; }
    .pc-track::-webkit-scrollbar { display: none; }
    .pc { display: flex; gap: 16px; padding: 16px 1.1rem; align-items: center; }
    .pc__img {
        width: 132px; height: 112px; border-radius: 14px; flex-shrink: 0; background-size: cover; background-position: center;
        background-color: var(--hue);
        background-image: linear-gradient(140deg, var(--hue) 0%, color-mix(in srgb, var(--hue) 65%, #000) 100%);
        display: grid; place-items: center; box-shadow: 0 10px 20px -12px rgba(11, 30, 58, .6);
    }
    .pc__img b { font-size: 30px; font-weight: 800; color: rgba(255, 255, 255, .92); letter-spacing: .02em; }
    .pc__body { min-width: 0; flex: 1; display: flex; flex-direction: column; }
    .pc__name { font-size: 16px; font-weight: 800; color: #0B1E3A; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .pc__meta { font-size: 12.5px; color: #64748b; margin-top: 1px; }
    .pc__bar { height: 7px; border-radius: 7px; background: #eef2f7; margin: 9px 0 10px; overflow: hidden; }
    .pc__bar span { display: block; height: 100%; border-radius: 7px; background: linear-gradient(90deg, #16A34A, #34D399); }
    .pc__stats { display: flex; gap: 8px; }
    .pc__stats > span { flex: 1; background: #F5F8FC; border-radius: 10px; padding: 6px 8px; font-size: 11px; color: #64748b; display: flex; flex-direction: column; }
    .pc__stats b { font-size: 15px; color: #0B1E3A; }
    .pc__stats .is-vac b { color: #EA580C; }
    .pc-nav { width: 26px; height: 26px; border-radius: 8px; border: 1px solid #e2e8f0; background: #fff; color: #10294D; display: grid; place-items: center; cursor: pointer; padding: 0; }
    .pc-nav:hover { background: #E6F1FB; }
    @media (max-width: 575px) { .pc__img { width: 96px; height: 96px; } }

    .pc-page { flex: 0 0 100%; scroll-snap-align: start; display: flex; flex-direction: column; }
    .pc-page .pc + .pc { border-top: 1px solid #f1f5f9; }
    .kpi-scope { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: -6px 0 10px; }
    .kpi-scope span { font-size: 13px; font-weight: 800; color: #10294D; display: inline-flex; align-items: center; gap: 6px; }
    .kpi-scope span i { color: #EF7B2D; font-size: 16px; }
    .kpi-scope em { font-style: normal; font-size: 12px; color: #64748b; }
    .kpi-scope a, .kpi-scope a:hover { margin-left: auto; font-size: 12px; font-weight: 700; color: #185FA5 !important; text-decoration: none; }
    .tk__inc { margin-left: auto; font-size: 10.5px; font-weight: 700; padding: 3px 9px; border-radius: 99px; background: #DCFCE7; color: #166534; }
    /* ══ Toolkit ══ */
    .tk {
        border-radius: 16px; padding: 18px; border: 1px solid #e8edf3;
        background: linear-gradient(160deg, #F4F8FD 0%, #FFF7EE 100%);
    }
    .tk__title { font-size: 15px; font-weight: 800; color: #10294D; margin-bottom: 8px; }
    .tk__row, .tk__row:hover {
        display: flex; align-items: center; gap: 10px; padding: 9px 2px; border-bottom: 1px dashed #dbe4ef;
        font-size: 13px; font-weight: 600; color: #334155 !important; text-decoration: none;
    }
    .tk__row i { font-size: 17px; color: #185FA5; }
    .tk__row b { margin-left: auto; font-size: 15px; color: #0B1E3A; }
    .tk__row.is-low i, .tk__row.is-low b { color: #C2410C; }
    .tk__cta, .tk__cta:hover {
        display: flex; align-items: center; justify-content: center; gap: 6px; margin-top: 14px; padding: 9px 12px;
        border-radius: 10px; font-size: 12.5px; font-weight: 700; color: #fff !important; text-decoration: none;
        background: #10294D; box-shadow: 0 8px 16px -10px rgba(11, 30, 58, .8);
    }

    /* ══ Shared card polish ══ */
    .dash-card { border: 1px solid #e8edf3; border-radius: 16px; box-shadow: 0 1px 2px rgba(16, 41, 77, .04); }
    .dash-card__head { background: #fff; border-bottom: 1px solid #f1f5f9; padding: .95rem 1.1rem; }
    .dash-card__head > span:first-child { font-weight: 800; font-size: 15px; color: #10294D; position: relative; padding-left: 12px; }
    .dash-card__head > span:first-child::before {
        content: ''; position: absolute; left: 0; top: 3px; bottom: 3px; width: 4px; border-radius: 4px;
        background: linear-gradient(180deg, #185FA5 0%, #EF7B2D 100%);
    }
</style>
