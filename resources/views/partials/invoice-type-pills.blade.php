{{-- Coloured pill per invoice type (Rent, Water…) so two invoices for the same month are told apart at a glance. --}}
@foreach (\App\Services\PayCard\PayCardService::typeNames($invoice) as $type)
    @php [$bg, $fg] = \App\Services\PayCard\PayCardService::pillColors($type); @endphp
    <span class="cs-type-pill" style="background:{{ $bg }};color:{{ $fg }};">{{ $type }}</span>
@endforeach
