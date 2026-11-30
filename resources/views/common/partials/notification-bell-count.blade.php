{{-- Topbar bell unread COUNT chip — shared by every account's header (styled in
     assets/css/cs-nav-dusk.css). The list helper caps at 10, so 10 reads as "9+".
     Keeps the .noti-dot class so notification-mark-all's handler still removes it.
     Usage: @include('common.partials.notification-bell-count', ['count' => count($notifs)]) --}}
@php $n = (int) ($count ?? 0); @endphp
@if ($n > 0)
    <span class="noti-dot noti-count" aria-label="{{ __(':n unread notifications', ['n' => $n > 9 ? '9+' : $n]) }}">{{ $n > 9 ? '9+' : $n }}</span>
@endif
