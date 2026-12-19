@extends('affiliate.layouts.app')

@section('content')
@php
    $cp      = fn ($v) => 'Ksh ' . number_format((float) $v, 2);
    $rateTxt = rtrim(rtrim(number_format($rate, 2), '0'), '.');
    $ownersWord = fn ($n) => trans_choice('{1} paying owner|[0,*] paying owners', $n);
@endphp
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">

                {{-- ══ Header band — what the team is, stated plainly (one level, paid by us, on top) ══ --}}
                <section class="tm-hero mb-4">
                    <div class="tm-hero__main">
                        <div class="tm-hero__eyebrow">{{ __('Your team') }}</div>
                        <h2 class="tm-hero__title">{{ __('Grow with the partners you bring on') }}</h2>
                        <p class="tm-hero__sub">{{ __('Bring on partners who can land owners. Each time they earn, Centresidence pays you an extra :r% of what they earned. They keep all of theirs.', ['r' => $rateTxt]) }}</p>
                        <div class="tm-hero__chips">
                            <span class="tm-chip">{{ __('One level') }}</span>
                            <span class="tm-chip">{{ __('Free to join') }}</span>
                            <span class="tm-chip">{{ __('Paid by Centresidence') }}</span>
                        </div>
                    </div>
                    <div class="tm-hero__side">
                        <div class="tm-hero__label">{{ __('Team earnings this month') }}</div>
                        <div class="tm-hero__money" data-testid="team-month">{{ $cp($earnings['this_month']) }}</div>
                        <div class="tm-hero__fine">{{ __(':a all time', ['a' => $cp($earnings['lifetime'])]) }}</div>
                        {{-- Same Withdraw link the dashboard wallet card has — team income lands in the same balance. --}}
                        <a href="{{ route('affiliate.commissions.index') }}" class="tm-hero__link">{{ __('Withdraw') }} ›</a>
                    </div>
                </section>

                @if ($lead)
                    <div class="tm-lead mb-4">
                        <i class="ri-user-star-line"></i>
                        <span>{{ __('Your team lead is :n. Ask them for help with your first owners: they have already done it.', ['n' => trim($lead->first_name . ' ' . $lead->last_name)]) }}</span>
                    </div>
                @endif

                <div class="row g-4">
                    <div class="col-lg-7">

                        {{-- ══ Status: unlocked → the team link; locked → what unlocks it ══ --}}
                        <section class="tm-card mb-4">
                            <div class="tm-card__head">
                                <span class="tm-card__title">{{ __('Build your team') }}</span>
                                <span class="tm-pill {{ $unlocked ? 'tm-pill--on' : '' }}">{{ $unlocked ? __('Unlocked') : __('Locked') }}</span>
                            </div>
                            @if ($unlocked)
                                <div class="tm-band tm-band--on">
                                    <p class="tm-band__lead">{{ __('Share your team link with people who can land owners: caretakers, letting agents, property managers.') }}</p>
                                    <div class="tm-link">
                                        <input type="text" id="tmLink" value="{{ $teamLink }}" readonly aria-label="{{ __('Your team link') }}">
                                    </div>
                                    <button type="button" id="tmCopy" class="tm-btn">{{ __('Copy team link') }}</button>
                                    {{-- Plain share links (no SDKs/tracking): each opens the app with the message pre-filled. --}}
                                    @php
                                        $shareText = __('I partner with Centresidence, helping property owners collect rent and run their properties. If you work with landlords, join my team: it is free, and you earn commission on the owners you bring on.');
                                        $msg = rawurlencode($shareText . ' ' . $teamLink);
                                        $u = rawurlencode($teamLink);
                                        $shares = [
                                            ['WhatsApp', 'ri-whatsapp-line', 'https://wa.me/?text=' . $msg],
                                            ['Facebook', 'ri-facebook-circle-line', 'https://www.facebook.com/sharer/sharer.php?u=' . $u],
                                            ['X', 'ri-twitter-line', 'https://twitter.com/intent/tweet?text=' . rawurlencode($shareText) . '&url=' . $u],
                                            ['Telegram', 'ri-telegram-line', 'https://t.me/share/url?url=' . $u . '&text=' . rawurlencode($shareText)],
                                            ['LinkedIn', 'ri-linkedin-box-line', 'https://www.linkedin.com/sharing/share-offsite/?url=' . $u],
                                            [__('Email'), 'ri-mail-line', 'mailto:?subject=' . rawurlencode(__('Join my Centresidence partner team')) . '&body=' . $msg],
                                            ['SMS', 'ri-message-2-line', 'sms:?&body=' . $msg],
                                        ];
                                    @endphp
                                    <p class="tm-share__label">{{ __('Or share it on') }}</p>
                                    <div class="tm-share">
                                        @foreach ($shares as [$name, $icon, $href])
                                            <a class="tm-share-btn" href="{{ $href }}" @if (!str_starts_with($href, 'mailto:') && !str_starts_with($href, 'sms:')) target="_blank" rel="noopener" @endif aria-label="{{ __('Share on :n', ['n' => $name]) }}"><i class="{{ $icon }}"></i><span>{{ $name }}</span></a>
                                        @endforeach
                                    </div>
                                </div>
                                <p class="tm-card__note">{{ __('You keep earning on your team while you have at least :n :w of your own.', ['n' => $min, 'w' => $ownersWord($min)]) }}</p>
                            @else
                                <div class="tm-band">
                                    <p class="tm-band__figure">{{ $paying }} <small>/ {{ $min }}</small></p>
                                    <p class="tm-band__lead">{{ __('Your team unlocks once you have :n :w of your own. Help others land owners after you have done it yourself.', ['n' => $min, 'w' => $ownersWord($min)]) }}</p>
                                    <a href="{{ route('affiliate.leads.create') }}" class="tm-btn">{{ __('Register a lead') }}</a>
                                </div>
                                <p class="tm-card__note">{{ __('A paying owner is one bringing real revenue: a paid subscription, rent collected through Centresidence in the last :d days, or paid services like screening and the marketplace. Free owners who don\'t use paid services don\'t count.', ['d' => $activeDays]) }}</p>
                            @endif
                        </section>

                        {{-- ══ Real team income, split by the line each partner earned on ══ --}}
                        <section class="tm-card mb-4">
                            <div class="tm-card__head">
                                <span class="tm-card__title">{{ __('Your team earnings, by line') }}</span>
                                <span class="tm-card__meta">{{ __(':r% of what your partners earn on each', ['r' => $rateTxt]) }}</span>
                            </div>
                            <table class="tm-ex tm-lines">
                                <thead><tr><th>{{ __('Line') }}</th><th>{{ __('This month') }}</th><th>{{ __('All time') }}</th></tr></thead>
                                <tbody>
                                    @foreach ($byLine as $l)
                                        <tr class="{{ $l['lifetime'] != 0 ? '' : 'is-zero' }}">
                                            <td>{{ $l['label'] }}</td>
                                            <td>{{ $cp($l['this_month']) }}</td>
                                            <td>{{ $cp($l['lifetime']) }}</td>
                                        </tr>
                                    @endforeach
                                    <tr class="tm-ex__total"><td>{{ __('Total') }}</td><td>{{ $cp($earnings['this_month']) }}</td><td>{{ $cp($earnings['lifetime']) }}</td></tr>
                                </tbody>
                            </table>
                        </section>

                        {{-- ══ How it works — the structure, affirmed ══ --}}
                        <section class="tm-card mb-4">
                            <div class="tm-card__head"><span class="tm-card__title">{{ __('How your team works') }}</span></div>
                            <div class="tm-rows">
                                <div class="tm-row"><i class="ri-user-add-line"></i><div><strong>{{ __('Joining is free') }}</strong><span>{{ __('Nobody pays to join, buys anything, or is paid just for signing up.') }}</span></div></div>
                                <div class="tm-row"><i class="ri-git-commit-line"></i><div><strong>{{ __('One level') }}</strong><span>{{ __('You earn on the partners you bring on yourself. Partners they bring on build their own team.') }}</span></div></div>
                                <div class="tm-row"><i class="ri-hand-coin-line"></i><div><strong>{{ __('Real sales only') }}</strong><span>{{ __('You earn :r% of what your partners earn from their owners. If they earn nothing, you earn nothing from them.', ['r' => $rateTxt]) }}</span></div></div>
                                <div class="tm-row"><i class="ri-shield-line"></i><div><strong>{{ __('On top, never taken from them') }}</strong><span>{{ __('Centresidence pays your share. Your partners keep 100% of their commission.') }}</span></div></div>
                                <div class="tm-row"><i class="ri-time-line"></i><div><strong>{{ __('Same time limits') }}</strong><span>{{ __('Your share follows their commission: it stops when theirs stops (:m months per owner and line) and is reversed if theirs is.', ['m' => $example['months']]) }}</span></div></div>
                            </div>
                        </section>

                        {{-- ══ Your team ══ --}}
                        <section class="tm-card">
                            <div class="tm-card__head">
                                <span class="tm-card__title">{{ __('Your partners') }}</span>
                                <span class="tm-card__meta">{{ trans_choice('{0} none yet|{1} :count partner|[2,*] :count partners', $recruits->count(), ['count' => $recruits->count()]) }}</span>
                            </div>
                            @if ($recruits->isEmpty())
                                <p class="tm-empty">{{ $unlocked ? __('No one has joined from your link yet. Partners who join will appear here.') : __('Once your team unlocks, partners who join from your link appear here.') }}</p>
                            @else
                                <div class="table-responsive">
                                    <table class="table align-middle mb-0 tm-table">
                                        <thead><tr>
                                            <th>{{ __('Partner') }}</th><th>{{ __('Joined') }}</th><th>{{ __('Academy') }}</th>
                                            <th>{{ __('Paying owners') }}</th><th class="text-end">{{ __('Earned you') }}</th>
                                        </tr></thead>
                                        <tbody>
                                            @foreach ($recruits as $r)
                                                <tr>
                                                    <td class="fw-semibold">{{ $r['name'] }}</td>
                                                    <td>{{ optional($r['joined'])->format('j M Y') }}</td>
                                                    <td>{!! $r['certified'] ? '<span class="tm-tag tm-tag--ok">' . e(__('Certified')) . '</span>' : '<span class="tm-tag">' . e(__('In progress')) . '</span>' !!}</td>
                                                    <td>{{ $r['paying_owners'] }}</td>
                                                    <td class="text-end fw-semibold">{{ $cp($r['earned_you']) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </section>
                    </div>

                    <div class="col-lg-5">
                        {{-- ══ Calculator — visible to every affiliate ══ --}}
                        <section class="tm-card tm-calc mb-4" data-rate="{{ $rate }}">
                            <div class="tm-card__head"><span class="tm-card__title">{{ __('What could a team earn you?') }}</span></div>
                            <div class="tm-calc__body">
                                <label class="tm-field">
                                    <span>{{ __('Partners on your team') }}</span>
                                    <input type="number" id="tmN" min="0" max="500" step="1" value="3">
                                </label>
                                <p class="tm-calc__hint">{{ __('Your :r% applies on every line your partners earn on. Set what one partner might earn a month on each:', ['r' => $rateTxt]) }}</p>
                                <div class="tm-calc__lines">
                                    @foreach ($calcLines as $l)
                                        <div class="tm-cl" data-line="{{ $l['source'] }}">
                                            <div class="tm-cl__name">
                                                <strong>{{ $l['label'] }}</strong>
                                                @if ($l['assumption'])<span>{{ $l['assumption'] }}</span>@endif
                                            </div>
                                            <input type="number" class="tm-cl__in" min="0" step="10" value="{{ $l['default'] }}" aria-label="{{ __(':l: what one partner earns a month (Ksh)', ['l' => $l['label']]) }}">
                                            <div class="tm-cl__you"><small>{{ __('You') }}</small><b data-you>Ksh 0</b></div>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="tm-band tm-band--on tm-calc__out">
                                    <p class="tm-band__lead">{{ __('You would earn, on top, across all lines') }}</p>
                                    <p class="tm-band__figure"><span id="tmMonthly">Ksh 0</span> <small>{{ __('/ month') }}</small></p>
                                    <p class="tm-calc__year">{{ __('about') }} <span id="tmYearly">Ksh 0</span> {{ __('a year, if they keep earning') }}</p>
                                </div>
                                <p class="tm-card__note">{{ __('Each "You" figure is :r% of that line × the number of partners. They keep all of their own commission. The figures are illustrations, not promises: your share depends entirely on what your partners actually earn.', ['r' => $rateTxt]) }}</p>
                            </div>
                        </section>

                        {{-- ══ Worked example (live rates) — hidden if the rates aren't configured, never shown as zeros ══ --}}
                        @if ($example['recruit_first'] > 0)
                        <section class="tm-card">
                            <div class="tm-card__head"><span class="tm-card__title">{{ __('One owner, worked through') }}</span></div>
                            <div class="tm-calc__body">
                                <p class="tm-ex__intro">{{ __('A partner on your team brings on an owner who pays :f a month for a plan:', ['f' => $cp($example['plan_fee'])]) }}</p>
                                <table class="tm-ex">
                                    <thead><tr><th></th><th>{{ __('Your partner') }}</th><th>{{ __('You, on top') }}</th></tr></thead>
                                    <tbody>
                                        <tr><td>{{ __('First month') }}</td><td>{{ $cp($example['recruit_first']) }}</td><td>{{ $cp($example['lead_first']) }}</td></tr>
                                        <tr><td>{{ __('Each month after') }}</td><td>{{ $cp($example['recruit_next']) }}</td><td>{{ $cp($example['lead_next']) }}</td></tr>
                                        <tr class="tm-ex__total"><td>{{ __('Over :m months', ['m' => $example['months']]) }}</td><td>{{ $cp($example['recruit_total']) }}</td><td>{{ $cp($example['lead_total']) }}</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                        @endif
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>
@endsection

@push('style')
<style>
    .tm-hero {
        display: flex; justify-content: space-between; align-items: center; gap: 20px; flex-wrap: wrap;
        border-radius: 20px; padding: 26px 28px; color: #E6EEF8;
        background: linear-gradient(120deg, #0B1E3A 0%, #0F3C7A 55%, #185FA5 100%);
        box-shadow: 0 18px 40px -22px rgba(11, 30, 58, .7);
    }
    .tm-hero__main { max-width: 620px; }
    .tm-hero__eyebrow { font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: #FFD08A; font-weight: 700; }
    .tm-hero__title { font-size: 27px; font-weight: 800; color: #fff; margin: 8px 0 6px; letter-spacing: -.015em; line-height: 1.2; }
    .tm-hero__sub { font-size: 14.5px; color: rgba(230, 238, 248, .88); margin: 0 0 14px; }
    .tm-hero__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .tm-chip { font-size: 12px; font-weight: 600; padding: 5px 11px; border-radius: 99px; background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.22); color: #fff; }
    .tm-hero__side { background: rgba(11,30,58,.45); border: 1px solid rgba(255,255,255,.16); border-radius: 14px; padding: 14px 18px; min-width: 220px; }
    .tm-hero__label { font-size: 11.5px; color: rgba(230,238,248,.75); }
    .tm-hero__money { font-size: 23px; font-weight: 800; color: #fff; line-height: 1.3; }
    .tm-hero__fine { font-size: 12px; color: #FFD08A; font-weight: 600; }
    .tm-hero__link { display: inline-block; margin-top: 6px; font-size: 12px; font-weight: 700; color: #fff !important; text-decoration: none; border-bottom: 1px solid rgba(255,255,255,.4); }
    .tm-hero__link:hover { border-bottom-color: #FFD08A; color: #FFD08A !important; }

    .tm-lead { display: flex; gap: 10px; align-items: center; background: #FFF7EA; border: 1px solid #F5DDB0; color: #7A4B0B; border-radius: 12px; padding: 12px 16px; font-size: 13.5px; }
    .tm-lead i { font-size: 18px; }

    .tm-card { background: #fff; border: 0.5px solid #e5e7eb; border-radius: 14px; overflow: hidden; }
    .tm-card__head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: .9rem 1.25rem; border-bottom: 0.5px solid #e5e7eb; background: #fafafa; }
    .tm-card__title { font-weight: 700; font-size: 14px; color: #10294D; }
    .tm-card__meta { font-size: 12px; color: #9ca3af; }
    .tm-card__note { font-size: 12px; color: #6b7280; margin: 0; padding: 12px 1.25rem 14px; }
    .tm-pill { font-size: 11.5px; font-weight: 700; padding: 3px 10px; border-radius: 99px; background: #f3f4f6; color: #6b7280; }
    .tm-pill--on { background: #E1F5EE; color: #0F6E56; }

    /* Edge-to-edge tinted band (sections, not nested cards). */
    .tm-band { background: #F4F7FB; border-bottom: 0.5px solid #e5e7eb; padding: 16px 1.25rem; }
    .tm-band--on { background: #EEF4FB; }
    .tm-band__lead { margin: 0 0 10px; font-size: 13.5px; color: #34506e; }
    .tm-band__figure { margin: 0 0 6px; font-size: 28px; font-weight: 800; color: #0F2A4A; line-height: 1.1; }
    .tm-band__figure small { font-size: 15px; font-weight: 600; color: #6b8bab; }
    .tm-link input { width: 100%; border: 1px solid #D6E6F5; border-radius: 9px; padding: 9px 12px; font-size: 13px; color: #10294D; background: #fff; margin-bottom: 10px; }
    .tm-btn { display: inline-flex; align-items: center; gap: 6px; background: #185FA5; color: #fff !important; border: 0; font-size: 13px; font-weight: 700; padding: 9px 16px; border-radius: 9px; text-decoration: none; cursor: pointer; }
    .tm-btn:hover { background: #0F4A84; }

    .tm-share__label { margin: 14px 0 8px; font-size: 12px; font-weight: 600; color: #6b7280; }
    .tm-share { display: flex; flex-wrap: wrap; gap: 8px; }
    .tm-share-btn { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 600; padding: 7px 12px; border-radius: 99px; background: #fff; border: 1px solid #D6E6F5; color: #10294D !important; text-decoration: none; }
    .tm-share-btn i { font-size: 15px; color: #185FA5; }
    .tm-share-btn:hover { background: #185FA5; border-color: #185FA5; color: #fff !important; }
    .tm-share-btn:hover i { color: #fff; }

    .tm-rows { padding: 4px 0; }
    .tm-row { display: flex; gap: 12px; padding: 12px 1.25rem; border-bottom: 0.5px solid #f3f4f6; }
    .tm-row:last-child { border-bottom: 0; }
    .tm-row i { font-size: 19px; color: #185FA5; line-height: 1.2; }
    .tm-row strong { display: block; font-size: 13.5px; color: #111827; }
    .tm-row span { font-size: 12.5px; color: #6b7280; }

    .tm-empty { padding: 18px 1.25rem; margin: 0; font-size: 13px; color: #9ca3af; }
    .tm-table th { font-size: 11px; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; padding: .7rem 1.1rem; border: 0; background: #fafafa; white-space: nowrap; }
    .tm-table td { font-size: 13px; padding: .75rem 1.1rem; border-top: 0.5px solid #f3f4f6; }
    .tm-tag { font-size: 11px; font-weight: 600; padding: 2px 9px; border-radius: 99px; background: #f3f4f6; color: #6b7280; }
    .tm-tag--ok { background: #E1F5EE; color: #0F6E56; }

    .tm-calc__body { padding: 0; }
    .tm-field { display: block; padding: 12px 1.25rem 0; }
    .tm-field span { display: block; font-size: 12.5px; font-weight: 600; color: #374151; margin-bottom: 5px; }
    .tm-field input { width: 100%; border: 1px solid #e5e7eb; border-radius: 9px; padding: 8px 11px; font-size: 14px; }
    .tm-calc__out { margin-top: 14px; border-top: 0.5px solid #e5e7eb; }
    .tm-calc__hint { font-size: 12.5px; color: #6b7280; margin: 12px 1.25rem 4px; }
    .tm-calc__lines { padding: 0 1.25rem; }
    .tm-cl { display: grid; grid-template-columns: 1fr 96px 92px; gap: 10px; align-items: center; padding: 9px 0; border-bottom: 0.5px solid #f3f4f6; }
    .tm-cl:last-child { border-bottom: 0; }
    .tm-cl__name strong { display: block; font-size: 13px; color: #111827; }
    .tm-cl__name span { display: block; font-size: 11.5px; color: #9ca3af; line-height: 1.35; }
    .tm-cl__in { width: 100%; border: 1px solid #e5e7eb; border-radius: 8px; padding: 6px 8px; font-size: 13px; text-align: right; }
    .tm-cl__you { text-align: right; line-height: 1.2; }
    .tm-cl__you small { display: block; font-size: 10.5px; color: #9ca3af; text-transform: uppercase; letter-spacing: .05em; }
    .tm-cl__you b { font-size: 13px; color: #0F2A4A; font-variant-numeric: tabular-nums; }
    .tm-lines tr.is-zero td { color: #b6bcc6; }
    .tm-calc__year { margin: 0; font-size: 12.5px; color: #34506e; }
    .tm-ex__intro { font-size: 13px; color: #374151; margin: 0; padding: 12px 1.25rem 4px; }
    .tm-ex { width: 100%; font-size: 13px; margin: 0 0 6px; }
    .tm-ex th { font-size: 11px; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; padding: 8px 1.25rem; text-align: right; }
    .tm-ex td { padding: 8px 1.25rem; text-align: right; border-top: 0.5px solid #f3f4f6; font-variant-numeric: tabular-nums; }
    .tm-ex th:first-child, .tm-ex td:first-child { text-align: left; color: #374151; }
    .tm-ex__total td { font-weight: 700; color: #0F2A4A; }

    @media (max-width: 767px) {
        .tm-hero { padding: 20px; }
        .tm-hero__title { font-size: 22px; }
        .tm-hero__side { width: 100%; }
    }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var copy = document.getElementById('tmCopy');
    if (copy) {
        copy.addEventListener('click', function () {
            var input = document.getElementById('tmLink');
            var done = function () { copy.textContent = @json(__('Copied')); setTimeout(function () { copy.textContent = @json(__('Copy team link')); }, 1800); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(input.value).then(done);
            } else {
                input.select(); document.execCommand('copy'); done();
            }
        });
    }

    var calc = document.querySelector('.tm-calc');
    if (!calc) return;
    var rate = parseFloat(calc.dataset.rate) || 0;
    var n = document.getElementById('tmN');
    var rows = calc.querySelectorAll('.tm-cl');
    var fmt = function (v) { return 'Ksh ' + v.toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    // Per line: partners × what one partner earns on it × rate; the total is the sum of the lines.
    var run = function () {
        var partners = Math.max(0, parseFloat(n.value) || 0), monthly = 0;
        rows.forEach(function (row) {
            var you = partners * Math.max(0, parseFloat(row.querySelector('.tm-cl__in').value) || 0) * rate / 100;
            row.querySelector('[data-you]').textContent = fmt(you);
            monthly += you;
        });
        document.getElementById('tmMonthly').textContent = fmt(monthly);
        document.getElementById('tmYearly').textContent = fmt(monthly * 12);
    };
    n.addEventListener('input', run);
    rows.forEach(function (row) { row.querySelector('.tm-cl__in').addEventListener('input', run); });
    run();
});
</script>
@endpush
