{{--
    Top of the apply form (house-hunt listing + vacancy storefront), 2026-12-28.
    Guests: "Already have a Centresidence account? Sign in to apply" → sign in, come back to this listing with
    the form open for the same unit (HouseHuntController::signInToApply + LoginController). Someone who
    applies as a guest with other details can't be recognised, and approving them would make a second account.
    Signed in: the name, email and phone come from their own account (the account is the person's; the
    tenancy comes and goes), locked in the form and used as they are by applicationStore.
--}}
<style>
  .apply-acct{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:13px 15px;margin:0 0 20px;border-radius:12px;
    border:1px solid color-mix(in srgb,#185FA5 30%,var(--line,#dbe3ee));background:color-mix(in srgb,#185FA5 7%,transparent);
    font-size:13.5px;line-height:1.5;color:var(--stone-700,#374151)}
  .apply-acct__text{flex:1;min-width:220px}
  .apply-acct__text strong{color:var(--stone-900,#111827)}
  .apply-acct__btn{display:inline-flex;align-items:center;gap:6px;background:#185FA5;color:#fff !important;font-weight:650;font-size:13.5px;
    padding:9px 15px;border-radius:9px;text-decoration:none;white-space:nowrap}
  .apply-acct__btn:hover{background:#134d87}
  .apply-acct--mine{padding:10px 13px}
</style>
@guest
  <div class="apply-acct" data-apply-account-band>
    <div class="apply-acct__text">
      <strong>{{ __('Already have a Centresidence account?') }}</strong>
      {{ __('Sign in to apply: your details fill in and your rental history comes with you. New here? Just fill in the form.') }}
    </div>
    <a class="apply-acct__btn" data-apply-signin href="{{ route('house-hunt.apply.sign-in') }}">{{ __('Sign in to apply') }}</a>
  </div>
  <script>
    // The link carries this page and the unit whose form is open, so sign-in brings them straight back.
    document.addEventListener('click', function (e) {
      var a = e.target.closest ? e.target.closest('[data-apply-signin]') : null;
      if (!a) return;
      var unit = (document.getElementById('applyUnitId') || {}).value || '';
      a.href = a.href.split('?')[0] + '?from=' + encodeURIComponent(location.pathname) + '&unit=' + encodeURIComponent(unit);
    });
  </script>
@else
  <div class="apply-acct apply-acct--mine" data-apply-account-mine>
    <div class="apply-acct__text">{{ __('Your name, email and phone come from your account. You can change them in your profile.') }}</div>
  </div>
  <script>
    // Came back from "Sign in to apply": reopen the form for the same unit.
    window.addEventListener('load', function () {
      var m = location.search.match(/[?&]apply=(\d+)/);
      var b = m && document.querySelector('[data-apply-unit="' + m[1] + '"]');
      if (b) b.click();
    });
  </script>
@endguest
