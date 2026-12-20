{{-- What a wallet row is about. $prefix = the page's CSS prefix (cm | ow). --}}
@php($source = $txn->sourceKey())
<span class="{{ $prefix }}-source-badge {{ $prefix }}-source-badge--{{ $source }}">
    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        @switch($source)
            @case('rent')<path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>@break
            @case('withdrawal')<path d="M12 5v14M5 12l7 7 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>@break
            @case('token')<path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>@break
            @default<path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4zM3 6h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        @endswitch
    </svg>
    {{ $txn->sourceLabel() }}
</span>
