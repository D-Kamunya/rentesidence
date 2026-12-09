{{-- One-pick unit field (condition / parking): a fixed list, plus the unit's old free-text value kept as
     its own choice so saving never wipes what the owner typed before. Params: $name, $choices, $current,
     $class, optional $copy (copy-to-all key), $id. --}}
@php
    $ucCurrent = \App\Support\UnitFeatures::cleanChoice($current ?? null);
    $ucMatch = $ucCurrent === null ? null : collect($choices)->first(fn ($c) => mb_strtolower($c) === mb_strtolower($ucCurrent));
@endphp
<select name="{{ $name }}" class="{{ $class }}" @if(!empty($id)) id="{{ $id }}" @endif @if(!empty($copy)) data-uf-copy="{{ $copy }}" @endif>
    <option value="">{{ __('Choose…') }}</option>
    @foreach($choices as $choice)
        <option value="{{ $choice }}" @selected($ucMatch === $choice)>{{ $choice }}</option>
    @endforeach
    @if($ucCurrent !== null && $ucMatch === null)
        <option value="{{ $ucCurrent }}" selected>{{ $ucCurrent }}</option>
    @endif
</select>
