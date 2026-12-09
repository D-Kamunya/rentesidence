{{-- One-pick unit field (condition / parking): a fixed list. An old typed value is mapped onto a
     choice (UnitFeatures::matchChoice: "GOOD" → Good, "1 car" → 1 private parking slot) or left empty
     when it means nothing usable (test data like "OK" for parking).
     Params: $name, $kind ('condition'|'parking'), $current, $class, optional $copy (copy-to-all key). --}}
@php
    $ucChoices = $kind === 'parking' ? \App\Support\UnitFeatures::parkingOptions() : \App\Support\UnitFeatures::conditionOptions();
    $ucMatch = \App\Support\UnitFeatures::matchChoice($kind, $current ?? null);
@endphp
<select name="{{ $name }}" class="{{ $class }}" @if(!empty($copy)) data-uf-copy="{{ $copy }}" @endif>
    <option value="">{{ __('Choose…') }}</option>
    @foreach($ucChoices as $choice)
        <option value="{{ $choice }}" @selected($ucMatch === $choice)>{{ $choice }}</option>
    @endforeach
</select>
