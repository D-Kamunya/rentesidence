{{-- Shared header of the two Wallets & Withdrawals tabs. Expects $active = 'owners' | 'affiliates' | 'waiting', $sub. --}}
<div class="cm-header">
    <div>
        <nav aria-label="breadcrumb">
            <ol class="cm-breadcrumb">
                <li><a href="{{ route('admin.dashboard') }}">{{ __('Dashboard') }}</a></li>
                <li aria-current="page">{{ __('Wallets & Withdrawals') }}</li>
            </ol>
        </nav>
        <h1 class="cm-page-title">{{ __('Wallets & Withdrawals') }}</h1>
        <p class="cm-page-sub">{{ $sub }}</p>
    </div>
</div>
@include('admin.partials.withdrawal-tabs', ['active' => $active])
