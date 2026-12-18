<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        .sub { color: #6b7280; margin: 0 0 14px; }
        .figs { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .figs td { border: 1px solid #e5e7eb; padding: 8px; width: 33%; }
        .figs span { display: block; color: #6b7280; font-size: 10px; }
        .figs strong { font-size: 14px; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th { background: #f3f4f6; text-align: left; padding: 5px; font-size: 10px; }
        table.lines td { padding: 5px; border-bottom: 1px solid #f3f4f6; }
        .r { text-align: right; }
        .note { color: #6b7280; font-size: 9.5px; margin-top: 14px; line-height: 1.5; }
        .mri-brand { margin-bottom: 14px; padding-bottom: 8px; border-bottom: 1.5px solid #185FA5; }
    </style>
</head>
<body>
    <div class="mri-brand">
        @include('common.partials.doc-brand-pdf', ['docTitle' => __('Monthly Rental Income Report')])
    </div>
    <h1>{{ __('Monthly Rental Income — :month', ['month' => $c['period']->format('F Y')]) }}</h1>
    <p class="sub">{{ trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? '')) }} · {{ __('Prepared :date', ['date' => now()->format('j M Y')]) }}</p>

    <table class="figs">
        <tr>
            <td><span>{{ __('Rent received (residential)') }}</span><strong>{{ $money($c['gross']) }}</strong></td>
            <td><span>{{ __('Tax at :rate%', ['rate' => rtrim(rtrim(number_format($c['rate'], 2), '0'), '.')]) }}</span><strong>{{ $money($c['tax']) }}</strong></td>
            @if ($c['levy'] > 0)
                <td><span>{{ __('Housing levy at :rate%', ['rate' => rtrim(rtrim(number_format($c['levy_rate'], 2), '0'), '.')]) }}</span><strong>{{ $money($c['levy']) }}</strong></td>
            @endif
            <td><span>{{ __('Due by') }}</span><strong>{{ $c['due']->format('j M Y') }}</strong></td>
        </tr>
    </table>

    @if ($c['by_property']->count() > 1)
        <table class="lines" style="margin-bottom:14px">
            <thead><tr><th>{{ __('Property') }}</th><th class="r">{{ __('Payments') }}</th><th class="r">{{ __('Rent received') }}</th></tr></thead>
            <tbody>
                @foreach ($c['by_property'] as $p)
                    <tr><td>{{ $p['property'] }}</td><td class="r">{{ $p['payments'] }}</td><td class="r">{{ $money($p['gross']) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="lines">
        <thead><tr><th>{{ __('Received') }}</th><th>{{ __('Property') }}</th><th>{{ __('Unit') }}</th><th>{{ __('Tenant') }}</th><th>{{ __('Invoice') }}</th><th class="r">{{ __('Rent') }}</th></tr></thead>
        <tbody>
            @forelse ($c['lines'] as $l)
                <tr><td>{{ $l['paid_at']->format('Y-m-d') }}</td><td>{{ $l['property'] }}</td><td>{{ $l['unit'] }}</td><td>{{ $l['tenant'] }}</td><td>{{ $l['invoice'] }}</td><td class="r">{{ $money($l['rent']) }}</td></tr>
            @empty
                <tr><td colspan="6">{{ __('No residential rent received this month.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <p class="note">{{ __('Prepared by Centresidence from rent paid through the system on residential units. Rent received any other way is not included. Deposits are not income and are excluded. The landlord files the return on iTax.') }}</p>
</body>
</html>
