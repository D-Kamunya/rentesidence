{{--
    Shared dompdf document brand header (CS icon, base64-embedded + wordmark + tagline). Mirrors the
    already-shipped mail/pdf/rent-receipt.blade.php header exactly, so every generated PDF reads as
    one family. Drop into a document's own head row/table.

    @include('common.partials.doc-brand-pdf', ['docTitle' => 'Rent Payment Receipt'])
--}}
@php
    $docLogo = $logo ?? \App\Support\BrandedDocument::logoBase64();
    $docAppName = $appName ?? getOption('app_name', 'Centresidence');
@endphp
<table style="width:100%;border-collapse:collapse;">
    <tr>
        @if ($docLogo)
            <td style="width:44px;vertical-align:middle;padding:0;">
                <img src="{{ $docLogo }}" style="width:38px;height:38px;display:block;border-radius:8px;">
            </td>
        @endif
        <td style="vertical-align:middle;padding:0 0 0 {{ $docLogo ? '10px' : '0' }};">
            <div style="font-size:16px;font-weight:bold;color:#0F2A52;">{{ $docAppName }}</div>
            @if (!empty($docTitle))
                <div style="font-size:9.5px;color:#7C828C;letter-spacing:1px;text-transform:uppercase;margin-top:2px;">{{ $docTitle }}</div>
            @endif
            <div style="font-size:8px;font-weight:bold;color:#185FA5;letter-spacing:1px;text-transform:uppercase;margin-top:2px;">{{ __('Real Estate. Simplified. Connected.') }}</div>
        </td>
    </tr>
</table>
