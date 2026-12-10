{{-- Dashboard prompt: shown while any live property's public page is thin; disappears once they're done.
     Compact + collapsible so an owner with many properties still sees the dashboard: the headline count and
     the weakest page stay visible even when collapsed; the 3 weakest show as one-line rows, the rest sit
     behind "Show all N". The collapsed choice is remembered per browser, and the card re-opens by itself
     if MORE pages turn thin later (a new property), so it can't be silenced for good. --}}
@php
    $pgThin = app(\App\Services\PropertyPageService::class)->thinPages((int) auth()->id());
    $pgVisible = 3;
@endphp
@if($pgThin->isNotEmpty())
  @php $pgWeakest = $pgThin->first(); $pgFirstGap = $pgWeakest['missing'][0] ?? null; @endphp
  <style>
    .pgs-card{border:1px solid #E6E1D8;border-radius:14px;background:#fff;margin-bottom:22px;box-shadow:0 10px 26px -20px rgba(20,23,28,.25);overflow:hidden}
    .pgs-card__head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:12px;padding:16px 22px}
    .pgs-card__intro{flex:1 1 300px;min-width:0}
    .pgs-card__eyebrow{display:inline-flex;align-items:center;gap:6px;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#B4690E;margin-bottom:4px}
    .pgs-card__eyebrow i{width:7px;height:7px;border-radius:50%;background:#E7932F;box-shadow:0 0 0 3px #FBEBD3}
    .pgs-card__title{font-size:16.5px;font-weight:700;margin:0 0 3px;color:#1B1E22}
    .pgs-card__sub{font-size:13px;color:#6B7280;margin:0}
    .pgs-card__actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .pgs-card__btn{display:inline-flex;align-items:center;background:#185FA5;color:#fff;border:1px solid transparent;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:700;white-space:nowrap;text-decoration:none}
    .pgs-card__btn:hover{background:#134d86;color:#fff}
    .pgs-card__toggle{display:inline-flex;align-items:center;gap:6px;background:#F4F6F9;color:#374151;border:1px solid #E3E7EE;border-radius:9px;padding:8px 12px;font-size:13px;font-weight:600;white-space:nowrap;cursor:pointer}
    .pgs-card__toggle:hover{background:#E9EEF5}
    .pgs-card__toggle svg{transition:transform .2s}
    .pgs-card.is-collapsed .pgs-card__toggle svg{transform:rotate(-90deg)}
    .pgs-card__toggle .pgs-when-open{display:inline}.pgs-card__toggle .pgs-when-closed{display:none}
    .pgs-card.is-collapsed .pgs-card__toggle .pgs-when-open{display:none}.pgs-card.is-collapsed .pgs-card__toggle .pgs-when-closed{display:inline}
    /* Collapsed: one amber band with the weakest page + its next step, so the nudge never fully disappears. */
    .pgs-card__nudge{display:none;align-items:center;flex-wrap:wrap;gap:8px 12px;background:#FFF8EE;border-top:1px solid #F5E3C8;padding:10px 22px;font-size:13px;color:#5B4A33}
    .pgs-card.is-collapsed .pgs-card__nudge{display:flex}
    .pgs-card.is-collapsed .pgs-card__body{display:none}
    .pgs-card__nudge strong{color:#1B1E22}
    .pgs-row{display:grid;grid-template-columns:minmax(150px,1.2fr) minmax(140px,1fr) minmax(0,1.3fr);align-items:center;gap:8px 18px;border-top:1px solid #F0ECE4;padding:10px 22px}
    .pgs-row__name{font-weight:700;font-size:14px;color:#1B1E22;text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
    .pgs-row__name:hover{color:#185FA5}
    .pgs-row__meter{display:flex;align-items:center;gap:10px}
    .pgs-row__bar{flex:1;height:7px;border-radius:99px;background:#E9EEF5;overflow:hidden}
    .pgs-row__bar i{display:block;height:100%;border-radius:99px;background:linear-gradient(90deg,#F3B24C,#E7932F)}
    .pgs-row__pct{font-size:12.5px;font-weight:700;color:#1B1E22;min-width:34px;text-align:right}
    .pgs-row__todo{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
    .pgs-chip{display:inline-flex;align-items:center;font-size:12px;font-weight:600;color:#185FA5;background:#EEF4FB;border:1px solid #D5E4F5;border-radius:99px;padding:3px 10px;text-decoration:none;white-space:nowrap}
    .pgs-chip:hover{background:#DFECFA;color:#134d86}
    .pgs-chip--muted{color:#6B7280;background:#F4F6F9;border-color:#E3E7EE}
    .pgs-row[hidden]{display:none}
    .pgs-card__more{display:block;width:100%;border:0;border-top:1px solid #F0ECE4;background:#FAFAF8;padding:9px 22px;font-size:13px;font-weight:600;color:#185FA5;text-align:left;cursor:pointer}
    .pgs-card__more:hover{background:#F3F1EC}
    @media (max-width:767.98px){
      .pgs-card__head,.pgs-row,.pgs-card__nudge,.pgs-card__more{padding-left:16px;padding-right:16px}
      .pgs-row{grid-template-columns:1fr}
      .pgs-row__todo{justify-content:flex-start}
    }
  </style>

  <section class="pgs-card" id="pgsCard" data-count="{{ $pgThin->count() }}">
    <div class="pgs-card__head">
      <div class="pgs-card__intro">
        <div class="pgs-card__eyebrow"><i></i>{{ __('Your public pages') }}</div>
        <h4 class="pgs-card__title">{{ trans_choice('{1} 1 property page needs a little more|[2,*] :count property pages need a little more', $pgThin->count(), ['count' => $pgThin->count()]) }}</h4>
        <p class="pgs-card__sub">{{ __('This is what house hunters see when they scan your QR or open your link. A fuller page earns more applications.') }}</p>
      </div>
      <div class="pgs-card__actions">
        <a class="pgs-card__btn" href="{{ route('owner.vacancy.share') }}">{{ __('See all pages') }}</a>
        <button type="button" class="pgs-card__toggle" id="pgsToggle" aria-expanded="true" aria-controls="pgsBody">
          <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M2.5 4.5 6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          <span class="pgs-when-open">{{ __('Hide') }}</span><span class="pgs-when-closed">{{ __('Show') }}</span>
        </button>
      </div>
    </div>

    <div class="pgs-card__nudge">
      <span>{{ __('Weakest') }}: <strong>{{ $pgWeakest['name'] }}</strong> · {{ $pgWeakest['percent'] }}%</span>
      @if($pgFirstGap)<a class="pgs-chip" href="{{ $pgFirstGap['url'] }}">+ {{ $pgFirstGap['label'] }}</a>@endif
    </div>

    <div class="pgs-card__body" id="pgsBody">
      @foreach($pgThin as $i => $row)
        @php $rowGap = $row['missing'][0] ?? null; $rowMore = max(count($row['missing']) - 1, 0); @endphp
        <div class="pgs-row" @if($i >= $pgVisible) hidden data-pgs-extra @endif>
          <a class="pgs-row__name" href="{{ route('storefront.property', $row['id']) }}" target="_blank" rel="noopener" title="{{ $row['name'] }}">{{ $row['name'] }} ↗</a>
          <div class="pgs-row__meter">
            <div class="pgs-row__bar" role="progressbar" aria-label="{{ __('Page strength') }}" aria-valuenow="{{ $row['percent'] }}" aria-valuemin="0" aria-valuemax="100"><i style="width:{{ $row['percent'] }}%"></i></div>
            <span class="pgs-row__pct">{{ $row['percent'] }}%</span>
          </div>
          <div class="pgs-row__todo">
            @if($rowGap)<a class="pgs-chip" href="{{ $rowGap['url'] }}">+ {{ $rowGap['label'] }}</a>@endif
            @if($rowMore > 0)<a class="pgs-chip pgs-chip--muted" href="{{ route('owner.vacancy.share') }}">{{ __(':count more', ['count' => $rowMore]) }} →</a>@endif
          </div>
        </div>
      @endforeach
      @if($pgThin->count() > $pgVisible)
        <button type="button" class="pgs-card__more" id="pgsMore" aria-expanded="false"
                data-more="{{ __('Show all :count pages', ['count' => $pgThin->count()]) }} ▾" data-less="{{ __('Show fewer') }} ▴">{{ __('Show all :count pages', ['count' => $pgThin->count()]) }} ▾</button>
      @endif
    </div>
  </section>
  <script>
    // Plain JS, run inline right after the card so a remembered "collapsed" applies before paint (no jQuery needed).
    (function () {
      var card = document.getElementById('pgsCard'); if (!card) return;
      var key = 'cs.pgsCard.collapsedAt', count = parseInt(card.dataset.count, 10), toggle = document.getElementById('pgsToggle');
      var stored = null; try { stored = localStorage.getItem(key); } catch (e) {}
      function setCollapsed(on) {
        card.classList.toggle('is-collapsed', on);
        toggle.setAttribute('aria-expanded', on ? 'false' : 'true');
      }
      // Stay collapsed only while the count hasn't grown since the owner collapsed it.
      // When pages were fixed meanwhile, lower the mark so the next new thin page re-opens it.
      var collapsed = stored !== null && count <= parseInt(stored, 10);
      setCollapsed(collapsed);
      if (collapsed && count < parseInt(stored, 10)) { try { localStorage.setItem(key, String(count)); } catch (e) {} }
      toggle.addEventListener('click', function () {
        var on = !card.classList.contains('is-collapsed');
        setCollapsed(on);
        try { on ? localStorage.setItem(key, String(count)) : localStorage.removeItem(key); } catch (e) {}
      });
      var more = document.getElementById('pgsMore');
      if (more) more.addEventListener('click', function () {
        var open = more.getAttribute('aria-expanded') !== 'true';
        card.querySelectorAll('[data-pgs-extra]').forEach(function (r) { r.hidden = !open; });
        more.setAttribute('aria-expanded', open ? 'true' : 'false');
        more.textContent = open ? more.dataset.less : more.dataset.more;
      });
    })();
  </script>
@endif
