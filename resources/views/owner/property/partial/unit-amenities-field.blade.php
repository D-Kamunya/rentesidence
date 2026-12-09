{{-- Unit amenities as a tap checklist + "Other" (queue 2026-12-09 #2). Shared by the property wizard's
     unit step and the All Units add/edit modals.
     Params: $keysName (checkbox name, ends in []), $otherName, $amenities (UnitFeatures::split() result). --}}
@php
    $ufOptions = \App\Support\UnitFeatures::amenityOptions();
    $ufTicked = $amenities['keys'] ?? [];
@endphp
@once
<style>
    .uf-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .uf-chip { position: relative; margin: 0; cursor: pointer; }
    .uf-chip input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
    .uf-chip span {
        display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; border-radius: 999px;
        border: 1px solid #E5E7EB; background: #fff; color: #374151; font-size: 12.5px; font-weight: 500;
        line-height: 1.2; transition: background .12s, border-color .12s, color .12s; user-select: none;
    }
    .uf-chip span::before {
        content: ""; width: 14px; height: 14px; border-radius: 4px; border: 1.5px solid #CBD5E1; background: #fff;
        flex: none; transition: inherit;
    }
    .uf-chip:hover span { border-color: #9DBCE0; }
    .uf-chip input:checked + span { background: #E6F1FB; border-color: #185FA5; color: #0F4A84; }
    .uf-chip input:checked + span::before {
        border-color: #185FA5; background: #185FA5 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12l5 5 9-10'/%3E%3C/svg%3E") center/10px no-repeat;
    }
    .uf-chip input:focus-visible + span { box-shadow: 0 0 0 3px rgba(24,95,165,.18); }
    .uf-other { margin-top: 10px; }
</style>
@endonce
<div class="uf-field">
    <div class="uf-chips" role="group" aria-label="{{ __('Amenities') }}">
        @foreach($ufOptions as $key => $label)
            <label class="uf-chip">
                <input type="checkbox" name="{{ $keysName }}" value="{{ $key }}" data-uf-key="{{ $key }}" @checked(in_array($key, $ufTicked, true))>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    <input type="text" name="{{ $otherName }}" class="{{ $otherClass ?? 'unt-field-input' }} uf-other" maxlength="300"
        value="{{ $amenities['other'] ?? '' }}" placeholder="{{ __('Other, separated by commas (e.g. gym access, solar water)') }}">
</div>
