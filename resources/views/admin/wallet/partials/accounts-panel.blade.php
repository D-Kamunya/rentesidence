{{-- Searchable, paginated balances list: collapsed until opened, searched or paged. Shared by both
     Wallets & Withdrawals tabs. Expects:
     $title, $accounts (paginator), $search, $action (page URL), $placeholder,
     $columns = [label => fn ($account) => amount], $drawer = fn ($account) => drawer URL, $avatar = css modifier. --}}
@php $open = $search !== '' || request()->has(\App\Services\AdminWalletAccountsService::PAGE_NAME); @endphp
<div class="cm-panel wa-panel" id="accounts">
    <div class="cm-panel__head">
        <button type="button" class="wa-toggle" aria-expanded="{{ $open ? 'true' : 'false' }}" aria-controls="accountsBody" data-wa-toggle>
            <svg class="wa-toggle__chev" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 6l6 6-6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <span class="cm-panel__title">{{ $title }}</span>
            <span class="wa-count">{{ $search !== '' ? __(':n found', ['n' => number_format($accounts->total())]) : number_format($accounts->total()) }}</span>
        </button>
        <form method="GET" action="{{ $action }}#accounts" class="wa-search" role="search">
            <input type="search" name="q" value="{{ $search }}" placeholder="{{ $placeholder }}" aria-label="{{ $placeholder }}">
            <button type="submit">{{ __('Find') }}</button>
            @if ($search !== '')<a href="{{ $action }}" class="wa-clear">{{ __('Clear') }}</a>@endif
        </form>
    </div>
    <div id="accountsBody" @if (! $open) hidden @endif>
        <div class="table-responsive">
            <table class="cm-table">
                <thead>
                    <tr>
                        <th>{{ __('Name') }}</th>
                        @foreach ($columns as $label => $amount)<th>{{ $label }}</th>@endforeach
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($accounts as $account)
                        @php $name = trim((string) optional($account->user)->name) ?: '—'; @endphp
                        <tr>
                            <td>
                                <div class="cm-owner-cell">
                                    <div class="cm-avatar {{ $avatar ?? '' }}">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</div>
                                    <div>
                                        <button type="button" class="wa-name" data-drawer="{{ $drawer($account) }}" data-name="{{ $name }}">{{ $name }}</button>
                                        <div class="cm-owner-email">{{ optional($account->user)->email }}</div>
                                    </div>
                                </div>
                            </td>
                            @foreach ($columns as $label => $amount)
                                <td class="{{ $loop->first ? '' : 'cm-muted cm-num' }}">
                                    @if ($loop->first)
                                        <span class="cm-badge cm-badge--blue cm-num">KSh {{ number_format((float) $amount($account), 2) }}</span>
                                    @else
                                        KSh {{ number_format((float) $amount($account), 2) }}
                                    @endif
                                </td>
                            @endforeach
                            <td>
                                @if ($account->pending_count)<span class="cm-badge cm-badge--amber" style="white-space:nowrap">{{ __(':n pending', ['n' => $account->pending_count]) }}</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) + 2 }}" class="cm-empty">
                                <p>{{ $search !== '' ? __('Nobody matches “:q”.', ['q' => $search]) : __('No balances yet.') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($accounts->hasPages())<div class="cm-pagination">{{ $accounts->links() }}</div>@endif
    </div>
</div>
