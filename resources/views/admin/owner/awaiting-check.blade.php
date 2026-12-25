@extends('admin.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-3 p-md-4 radius-20">

            <div class="page-title-box d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="mb-0" style="font-size:22px;font-weight:500;color:#111827;">{{ $pageTitle }}</h4>
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb m-0" style="display:flex;gap:6px;font-size:12px;color:#9ca3af;list-style:none;padding:0;margin-top:4px;">
                            <li><a href="{{ route('admin.dashboard') }}" style="color:#185FA5;font-weight:500;">Dashboard</a></li>
                            <li>/</li>
                            <li><a href="{{ route('admin.owner.index') }}" style="color:#185FA5;font-weight:500;">Owners</a></li>
                            <li>/</li>
                            <li style="color:#9ca3af;">{{ __('Awaiting check') }}</li>
                        </ol>
                    </nav>
                </div>
                <a href="{{ route('admin.owner.index') }}" class="btn" style="background:#f3f4f6;color:#374151;font-size:12px;font-weight:500;padding:8px 15px;border-radius:7px;border:0.5px solid #e5e7eb;text-decoration:none;">{{ __('All owners') }}</a>
            </div>

            {{-- What this is, in one paragraph, so any admin can act on it. --}}
            <div style="background:#EEF5FC;border:1px solid #C9DDF2;color:#0F4A84;border-radius:10px;padding:14px 16px;font-size:13.5px;line-height:1.6;margin-bottom:18px;">
                {{ __('Landlords who signed up on the website can use everything at once, privately. Their homes show on House Hunt and their storefront, and can take applications and instant bookings, only after someone here checks them: call them, confirm the property is real, then press Verify. They are told when it\'s done.') }}
                <div style="margin-top:6px;color:#44515F;">
                    {{ __('So nobody waits because we forgot: this count shows on the Owners menu, System Health warns after :warn hours, and the admin is texted after :alert hours. Landlords set up by an admin or affiliate never wait.', ['warn' => $warnHours, 'alert' => $alertHours]) }}
                </div>
            </div>

            @if ($pending->isEmpty())
                <div style="border:1px dashed #d1d5db;border-radius:12px;padding:28px;text-align:center;color:#6b7280;font-size:14px;" id="acEmpty">
                    {{ __('Nobody is waiting. New website sign-ups will appear here.') }}
                </div>
            @else
                <div class="table-responsive">
                    <table class="table" style="font-size:13.5px;" id="acTable">
                        <thead>
                            <tr style="color:#6b7280;font-size:12px;text-transform:uppercase;letter-spacing:.04em;">
                                <th>{{ __('Landlord') }}</th>
                                <th>{{ __('Contact') }}</th>
                                <th>{{ __('Signed up') }}</th>
                                <th>{{ __('Set up so far') }}</th>
                                <th>{{ __('Email') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach ($pending as $o)
                            @php
                                $u = $o->user;
                                $hours = (int) floor($o->created_at->diffInMinutes(now()) / 60);
                                $late = $hours >= $warnHours;
                            @endphp
                            <tr>
                                <td><a href="{{ route('admin.owner.show', $u->id) }}" style="color:#185FA5;font-weight:600;">{{ trim($u->first_name . ' ' . $u->last_name) ?: $u->email }}</a>
                                    @if ($o->affiliate_id)<div style="font-size:12px;color:#6b7280;">{{ __('Referred by an affiliate') }}</div>@endif
                                </td>
                                <td style="overflow-wrap:anywhere;">{{ $u->contact_number }}<div style="font-size:12px;color:#6b7280;">{{ $u->email }}</div></td>
                                <td>{{ $o->created_at->format('j M, H:i') }}
                                    <div style="font-size:12px;color:{{ $late ? '#B42318' : '#6b7280' }};font-weight:{{ $late ? 600 : 400 }};">{{ $hours < 1 ? __('just now') : trans_choice(':count hour ago|:count hours ago', $hours, ['count' => $hours]) }}</div>
                                </td>
                                <td>{{ trans_choice(':count property|:count properties', (int) ($properties[$u->id] ?? 0), ['count' => (int) ($properties[$u->id] ?? 0)]) }},
                                    {{ trans_choice(':count unit|:count units', (int) ($units[$u->id] ?? 0), ['count' => (int) ($units[$u->id] ?? 0)]) }}</td>
                                <td>{!! $u->email_verified_at ? '<span style="color:#1D9E75;font-weight:600;">' . e(__('Confirmed')) . '</span>' : '<span style="color:#6b7280;">' . e(__('Not yet')) . '</span>' !!}</td>
                                <td class="text-end">
                                    <form method="POST" action="{{ route('admin.owner.public-check', $u->id) }}" style="margin:0;">
                                        @csrf
                                        <button type="submit" class="btn" data-cs-confirm="{{ __('Verify :name? Their homes go public now and they\'ll be told.', ['name' => trim($u->first_name . ' ' . $u->last_name)]) }}"
                                            style="background:#185FA5;color:#fff;font-size:12px;font-weight:600;padding:7px 14px;border-radius:7px;border:none;">{{ __('Verify') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- The switch. Off is for when nobody can check for a while: new sign-ups go public at once. --}}
            <div style="border-top:1px solid #eef0f3;margin-top:22px;padding-top:16px;">
                <h5 style="font-size:15px;font-weight:600;color:#111827;margin:0 0 6px;">{{ __('The check') }}: {{ $enabled ? __('On') : __('Off') }}</h5>
                <p style="font-size:13px;color:#6b7280;margin:0 0 10px;max-width:720px;">
                    {{ $enabled
                        ? __('Switch it off only if nobody can check new landlords for a while. Everyone waiting goes public straight away, and so does every new sign-up until you switch it back on.')
                        : __('New website sign-ups go public at once, with no check. Switch it on to check them first.') }}
                </p>
                <form method="POST" action="{{ route('admin.owner.awaiting-check.setting') }}" style="margin:0;">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
                    <button type="submit" class="btn"
                        @if ($enabled) data-cs-confirm="{{ __('Switch the check off? Everyone waiting goes public now, and new sign-ups go public at once.') }}" @endif
                        style="background:{{ $enabled ? '#fff' : '#185FA5' }};color:{{ $enabled ? '#B42318' : '#fff' }};border:1px solid {{ $enabled ? '#F1C9C4' : '#185FA5' }};font-size:12px;font-weight:600;padding:7px 14px;border-radius:7px;">
                        {{ $enabled ? __('Switch the check off') : __('Switch the check on') }}</button>
                </form>
            </div>

            </div>
        </div>
    </div>
</div>
@endsection
