@extends('admin.layouts.app')

@section('content')
<div class="main-content">
  <div class="page-content">
    <div class="container-fluid">
      <div class="page-content-wrapper p-30 radius-20" style="background:#f6f7f9;">

        <style>
          .di-head h1{font-size:22px;font-weight:700;color:#1b1e22;margin:0 0 6px;}
          .di-sub{color:#6b7280;font-size:13.5px;margin:0 0 20px;}
          .di-card{background:#fff;border:1px solid #ececec;border-radius:14px;overflow:hidden;box-shadow:0 1px 3px rgba(16,24,40,.04);margin-bottom:20px;}
          .di-pad{padding:18px;}
          .di-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;}
          .di-grid label{font-size:12px;font-weight:600;color:#6b7280;display:block;margin-bottom:4px;}
          .di-grid input{width:100%;border:1px solid #dcdfe4;border-radius:8px;padding:9px 11px;font-size:13.5px;}
          .di-btn{display:inline-flex;align-items:center;gap:7px;border:none;border-radius:9px;background:#185FA5;color:#fff;font-size:13.5px;font-weight:650;padding:10px 16px;cursor:pointer;text-decoration:none;}
          .di-btn:hover{background:#0F4A84;color:#fff;}
          .di-btn--ghost{background:#E6F1FB;color:#0F4A84;} .di-btn--ghost:hover{background:#d3e6f8;color:#0F4A84;}
          .di-flash{border-radius:10px;padding:11px 14px;font-size:13.5px;margin-bottom:16px;background:#E1F5EE;border:1px solid #9ad9c4;color:#0F6E56;}
          .di-link{display:flex;gap:8px;margin-top:8px;} .di-link input{flex:1;border:1px solid #9ad9c4;border-radius:8px;padding:8px 10px;font-size:13px;background:#fff;}
          .di-table{width:100%;border-collapse:collapse;}
          .di-table th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#9aa2ad;font-weight:600;padding:12px 16px;border-bottom:1px solid #eee;background:#fafafa;}
          .di-table td{padding:13px 16px;border-bottom:1px solid #f3f0ea;font-size:13.5px;color:#333;vertical-align:middle;}
          .di-pill{display:inline-block;font-size:11px;font-weight:650;padding:3px 10px;border-radius:999px;}
          .di-pill--sent{background:#f3f4f6;color:#6b7280;} .di-pill--opened{background:#FEF3E7;color:#B45309;} .di-pill--watched{background:#E1F5EE;color:#0F6E56;} .di-pill--revoked{background:#FBE9E7;color:#B42318;} .di-pill--expired{background:#f3f4f6;color:#6b7280;}
          .di-muted{font-size:11.5px;color:#9aa2ad;}
          .di-empty{padding:30px;text-align:center;color:#9aa2ad;font-size:13.5px;}
        </style>

        <div class="di-head">
          <h1>{{ __('Demo Links') }}</h1>
          <p class="di-sub">{{ __('Issue a private guided-demo link to a specific prospect and see whether they opened it and went through it. You are notified (bell + email) on first open and on completion.') }}</p>
        </div>

        @if (session('success'))
          <div class="di-flash">
            {{ session('success') }}
            @if (session('new_link'))
              <div class="di-link">
                <input type="text" id="diNewLink" value="{{ session('new_link') }}" readonly onclick="this.select()">
                <button type="button" class="di-btn" onclick="diCopy('diNewLink', this)">{{ __('Copy') }}</button>
              </div>
            @endif
          </div>
        @endif
        @if ($errors->any())<div class="di-flash" style="background:#FBE9E7;border-color:#f0b8b0;color:#B42318;">{{ $errors->first() }}</div>@endif

        <div class="di-card di-pad">
          <form method="POST" action="{{ route('admin.demo_invites.store') }}">
            @csrf
            <div class="di-grid">
              <div><label>{{ __('Prospect name / company') }} *</label><input name="name" value="{{ old('name') }}" required maxlength="255"></div>
              <div><label>{{ __('Email') }}</label><input type="email" name="email" value="{{ old('email') }}"></div>
              <div><label>{{ __('Phone') }}</label><input name="phone" value="{{ old('phone') }}"></div>
              <div><label>{{ __('Valid for (days)') }}</label><input type="number" name="valid_days" min="1" max="365" value="{{ old('valid_days') }}" placeholder="{{ __('No expiry') }}"></div>
              <div><label>{{ __('Note (private)') }}</label><input name="note" value="{{ old('note') }}" maxlength="500"></div>
            </div>
            <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
              <button type="submit" class="di-btn">{{ __('Create demo link') }}</button>
              <a href="{{ route('demo.enter') }}" target="_blank" class="di-btn di-btn--ghost">{{ __('Preview the demo (not tracked)') }}</a>
              <span class="di-muted">{{ __('Preview signs you into the demo account in this browser — use the demo banner’s Exit to return, then log in again.') }}</span>
            </div>
          </form>
        </div>

        <div class="di-card">
          @if ($invites->isEmpty())
            <div class="di-empty">{{ __('No demo links yet.') }}</div>
          @else
            <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;">
            <table class="di-table" style="min-width:760px;">
              <thead><tr>
                <th>{{ __('Prospect') }}</th><th>{{ __('Status') }}</th><th>{{ __('Opens') }}</th><th>{{ __('First opened') }}</th><th>{{ __('Last opened') }}</th><th>{{ __('Link') }}</th><th></th>
              </tr></thead>
              <tbody>
                @foreach ($invites as $i)
                  <tr>
                    <td>
                      <strong>{{ $i->name }}</strong>
                      <div class="di-muted">{{ collect([$i->email, $i->phone])->filter()->implode(' · ') }}</div>
                      @if ($i->note)<div class="di-muted">{{ $i->note }}</div>@endif
                    </td>
                    <td><span class="di-pill di-pill--{{ $i->status() }}">{{ ['sent' => __('Not opened'), 'opened' => __('Opened'), 'watched' => __('Watched'), 'revoked' => __('Revoked'), 'expired' => __('Expired')][$i->status()] }}</span>
                      @if ($i->completed_at)<div class="di-muted">{{ $i->completed_at->diffForHumans() }}</div>@endif
                      @if ($i->expires_at && $i->isActive())<div class="di-muted">{{ __('Expires') }} {{ $i->expires_at->format('M j') }}</div>@endif</td>
                    <td>{{ $i->open_count }}</td>
                    <td>{{ $i->opened_at?->format('M j, H:i') ?? '—' }}</td>
                    <td>{{ $i->last_opened_at?->diffForHumans() ?? '—' }}</td>
                    <td><input type="text" id="di{{ $i->id }}" value="{{ $i->url() }}" readonly style="width:150px;border:1px solid #eee;border-radius:6px;padding:4px 6px;font-size:12px;" onclick="this.select()">
                      <button type="button" class="di-btn di-btn--ghost" style="padding:5px 10px;" onclick="diCopy('di{{ $i->id }}', this)">{{ __('Copy') }}</button></td>
                    <td>
                      @if ($i->revoked_at)
                        <form method="POST" action="{{ route('admin.demo_invites.restore', $i->id) }}">
                          @csrf
                          <button type="submit" class="di-btn di-btn--ghost" style="padding:5px 10px;">{{ __('Restore') }}</button>
                        </form>
                      @else
                        <form method="POST" action="{{ route('admin.demo_invites.revoke', $i->id) }}" data-cs-confirm="{{ __('Revoke this link? It will stop working for new opens.') }}">
                          @csrf
                          <button type="submit" class="di-btn di-btn--ghost" style="padding:5px 10px;color:#B42318;">{{ __('Revoke') }}</button>
                        </form>
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
            </div>
          @endif
        </div>
        @if ($invites->hasPages())<div class="mt-3">{{ $invites->links() }}</div>@endif

        <script>
          function diCopy(id, btn){var el=document.getElementById(id);el.select();navigator.clipboard?navigator.clipboard.writeText(el.value):document.execCommand('copy');var t=btn.textContent;btn.textContent='✓';setTimeout(function(){btn.textContent=t;},1200);}
        </script>
      </div>
    </div>
  </div>
</div>
@endsection
