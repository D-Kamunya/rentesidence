{{-- Underlined page tabs for admin screens (support inbox, withdrawals). Expects:
     $tabs = [['label', 'url', 'active' => bool, 'total' => int|null, 'alert' => int], …], $ariaLabel.
     'total' is a quiet grey number; 'alert' is the red "needs you" badge. --}}
@once
<style>
    .adm-tabs { display:flex; gap:4px; overflow-x:auto; border-bottom:1px solid #e5e7eb; margin-bottom:18px; -webkit-overflow-scrolling:touch; }
    .adm-tabs a.adm-tab { display:inline-flex; align-items:center; gap:7px; padding:10px 14px; margin-bottom:-1px; white-space:nowrap;
        font-size:13.5px; font-weight:600; color:#6b7280; text-decoration:none; border-bottom:2px solid transparent; }
    .adm-tabs a.adm-tab:hover { color:#185FA5; }
    .adm-tabs a.adm-tab.is-active { color:#185FA5; border-bottom-color:#185FA5; }
    .adm-tab__total { font-size:11.5px; font-weight:600; color:#6b7280; background:#f3f4f6; border-radius:99px; padding:1px 8px; }
    .adm-tab.is-active .adm-tab__total { color:#185FA5; background:#E6F0FA; }
</style>
@endonce
<nav class="adm-tabs" aria-label="{{ $ariaLabel ?? '' }}">
    @foreach ($tabs as $tab)
        <a href="{{ $tab['url'] }}" class="adm-tab {{ $tab['active'] ? 'is-active' : '' }}" @if ($tab['active']) aria-current="page" @endif>
            {{ $tab['label'] }}
            @if (isset($tab['total']))<span class="adm-tab__total">{{ $tab['total'] }}</span>@endif
            @include('partials.nav-count', ['n' => $tab['alert'] ?? 0])
        </a>
    @endforeach
</nav>
