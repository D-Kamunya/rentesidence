{{-- How the total was arrived at, line by line (PayCardService::breakdown). Hidden for a plain one-line
     invoice. Pass $invoice; optional $wrapClass, $money (fn(float): string) to match the page's own money format. --}}
@php
    $bd = \App\Services\PayCard\PayCardService::breakdown($invoice);
    $fmt = $money ?? fn ($v) => 'KES ' . number_format((float) $v, 2);
@endphp
@if ($bd['show'])
    @once
    <style>
        .cs-bd { margin: 4px 0 12px; }
        .cs-bd__title { font-size: 11.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; opacity: .65; margin-bottom: 6px; }
        .cs-bd__row { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 7px 0; border-top: 1px dashed rgba(127, 140, 160, .35); }
        .cs-bd__title + .cs-bd__row { border-top: 0; }
        .cs-bd__what { min-width: 0; }
        .cs-bd__label { display: block; font-weight: 600; font-size: 14px; }
        .cs-bd__note { display: block; font-size: 12.5px; opacity: .7; line-height: 1.4; }
        .cs-bd__amt { font-weight: 600; font-size: 14px; white-space: nowrap; }
    </style>
    @endonce
    <div class="cs-bd {{ $wrapClass ?? '' }}" data-cs-breakdown>
        <div class="cs-bd__title">{{ __('How this is worked out') }}</div>
        @foreach ($bd['lines'] as $line)
            <div class="cs-bd__row">
                <span class="cs-bd__what">
                    <span class="cs-bd__label">{{ $line['label'] }}</span>
                    @if ($line['note'])<span class="cs-bd__note">{{ $line['note'] }}</span>@endif
                </span>
                <span class="cs-bd__amt">{{ $fmt($line['amount']) }}</span>
            </div>
        @endforeach
    </div>
@endif
