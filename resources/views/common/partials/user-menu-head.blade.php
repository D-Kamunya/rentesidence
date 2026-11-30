{{-- Dusk identity card at the top of the topbar profile dropdown — shared by every
     account's header (styled in assets/css/cs-nav-dusk.css). Drop it as the FIRST child
     of the user .dropdown-menu. --}}
@php
    $menuUser = auth()->user();
    $menuRole = match ((int) ($menuUser->role ?? 0)) {
        USER_ROLE_OWNER       => __('Property owner'),
        USER_ROLE_TENANT      => __('Tenant'),
        USER_ROLE_MAINTAINER  => __('Maintainer'),
        USER_ROLE_ADMIN       => __('Administrator'),
        USER_ROLE_AFFILIATE   => __('Affiliate partner'),
        default               => null,
    };
@endphp
@if ($menuUser)
    <div class="cs-umenu-head">
        @include('common.layouts._avatar', ['name' => $menuUser->name, 'image' => $menuUser->image, 'avatarClass' => 'cs-umenu-head__avatar'])
        <div class="cs-umenu-head__meta">
            <div class="cs-umenu-head__name">{{ $menuUser->name }}</div>
            @if ($menuUser->email)
                <div class="cs-umenu-head__mail">{{ $menuUser->email }}</div>
            @endif
            @if ($menuRole)
                <span class="cs-umenu-head__role">{{ $menuRole }}</span>
            @endif
        </div>
    </div>
@endif
