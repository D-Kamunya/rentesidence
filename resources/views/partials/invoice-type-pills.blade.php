{{-- Coloured pill per invoice type (Rent, Water…) so two invoices for the same month are told apart at a glance. --}}
@once
<style>.cs-type-pill{display:inline-block;font-size:11.5px;font-weight:700;border-radius:999px;padding:2px 9px;margin:0 2px;vertical-align:1px;white-space:nowrap;line-height:1.5}</style>
@endonce
@foreach (\App\Services\PayCard\PayCardService::typeNames($invoice) as $type)
    @php [$bg, $fg] = \App\Services\PayCard\PayCardService::pillColors($type); @endphp
    <span class="cs-type-pill" style="background:{{ $bg }};color:{{ $fg }};">{{ $type }}</span>
@endforeach
