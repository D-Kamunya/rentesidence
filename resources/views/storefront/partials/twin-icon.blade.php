@php
    $twPaths = [
        'water_247' => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/>',
        'borehole' => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/><path d="M9 14a3 3 0 0 0 3 3"/>',
        'backup_power' => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        'prepaid_tokens' => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        'parking' => '<rect x="3" y="3" width="18" height="18" rx="4"/><path d="M9 17V7h4a3 3 0 0 1 0 6H9"/>',
        'cctv' => '<path d="M3 7l14-3 2 6-14 3z"/><path d="M7 13v4H3"/><circle cx="15" cy="8" r="1"/>',
        'gated' => '<path d="M4 21V7M20 21V7M4 11h16M8 21V9M12 21V8M16 21V9"/>',
        'guard' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'safety' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'lift' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 10l3-3 3 3M9 14l3 3 3-3"/>',
        'wifi_ready' => '<path d="M5 12a10 10 0 0 1 14 0M8.5 15.5a5 5 0 0 1 7 0"/><circle cx="12" cy="19" r="1"/>',
        'garbage' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14"/>',
        'balcony' => '<path d="M4 13h16M5 13v8M19 13v8M10 13v8M14 13v8M4 21h16M8 13V7a4 4 0 0 1 8 0v6"/>',
        'health' => '<rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/>',
        'school' => '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 3 9 3 12 0v-5"/>',
        'shopping' => '<path d="M6 8h12l1 13H5z"/><path d="M9 8a3 3 0 0 1 6 0"/>',
        'transport' => '<rect x="5" y="3" width="14" height="14" rx="3"/><path d="M5 11h14M8 21v-4M16 21v-4"/>',
        'worship' => '<path d="M12 2v5M10 4h4M5 21v-9l7-5 7 5v9M10 21v-5h4v5"/>',
        'place' => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'home' => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/>',
        'other' => '<path d="M20 6L9 17l-5-5"/>',
    ];
@endphp
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $twPaths[$k] ?? $twPaths['other'] !!}</svg>
