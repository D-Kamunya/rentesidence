{{-- One property's "page strength": how complete its public page is, with a link for each gap.
     $s = PropertyPageService::strength()[id]. Optional $limit = show only the biggest gaps. --}}
@once
<style>
  .pgs{margin:10px 0 2px}
  .pgs__top{display:flex;justify-content:space-between;gap:10px;font-size:12.5px;font-weight:700;color:#1B1E22;margin-bottom:6px}
  .pgs__top span:last-child{white-space:nowrap}
  .pgs__bar{height:7px;border-radius:99px;background:#E9EEF5;overflow:hidden}
  .pgs__bar i{display:block;height:100%;border-radius:99px;background:linear-gradient(90deg,#F3B24C,#E7932F)}
  .pgs--strong .pgs__bar i{background:linear-gradient(90deg,#1D9E75,#128C5E)}
  .pgs__todo{display:flex;flex-wrap:wrap;gap:6px;margin-top:9px}
  .pgs__chip{display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:600;color:#185FA5;background:#EEF4FB;border:1px solid #D5E4F5;border-radius:99px;padding:4px 11px;text-decoration:none}
  .pgs__chip:hover{background:#DFECFA;color:#134d86}
</style>
@endonce
<div class="pgs {{ $s['strong'] ? 'pgs--strong' : '' }}">
  <div class="pgs__top"><span>{{ __('Page strength') }}</span><span>{{ $s['percent'] }}%{{ $s['percent'] === 100 ? ' · ' . __('complete') : '' }}</span></div>
  <div class="pgs__bar" role="progressbar" aria-valuenow="{{ $s['percent'] }}" aria-valuemin="0" aria-valuemax="100"><i style="width:{{ $s['percent'] }}%"></i></div>
  @if($s['missing'])
    @php $pgsShown = isset($limit) ? array_slice($s['missing'], 0, $limit) : $s['missing']; $pgsMore = count($s['missing']) - count($pgsShown); @endphp
    <div class="pgs__todo">
      @foreach($pgsShown as $m)<a class="pgs__chip" href="{{ $m['url'] }}">+ {{ $m['label'] }}</a>@endforeach
      @if($pgsMore > 0)<a class="pgs__chip" href="{{ route('owner.vacancy.share') }}">{{ __(':count more', ['count' => $pgsMore]) }} →</a>@endif
    </div>
  @endif
</div>
