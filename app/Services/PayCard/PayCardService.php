<?php

namespace App\Services\PayCard;

use App\Jobs\SendSmsJob;
use App\Mail\PayLinkMail;
use App\Models\Invoice;
use App\Models\PayCardCode;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sms\SmsCreditsService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The inside PROPERTY pay card (tangibilization Part 2, built 2026-12-07).
 *
 * One QR per property. A tenant scans it and types their phone number; if that number belongs to an
 * ACTIVE tenant of THIS property, we re-send their existing personal pay link (the scan-to-pay link)
 * over the same channels the invoices already use: SMS on the OWNER's credits + email. No new
 * payment rail: the link lands on the existing instant-pay checkout.
 *
 * Privacy rules: the page never says whether a number matched (identical reply either way), never
 * shows names or amounts before the link is opened, and re-sends are capped per tenant (so nobody
 * can drain the owner's SMS credits by typing a tenant's number over and over) and per device.
 */
final class PayCardService
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /** Remembers a tenant on the phone that opened their link, so the next scan goes straight in. */
    public const REMEMBER_COOKIE = 'cs_pay_tenant';
    public const REMEMBER_MINUTES = 60 * 24 * 90;

    /** Re-send caps per tenant: one every 10 minutes, three a day. */
    public const RESEND_GAP_SECONDS = 600;
    public const RESENDS_PER_DAY = 3;

    // ── Codes ────────────────────────────────────────────────────────────────

    /** The property's self-print card code (created on first print). */
    public function printCodeFor(Property $property): PayCardCode
    {
        $existing = PayCardCode::where('property_id', $property->id)
            ->where('form', PayCardCode::FORM_PRINT)
            ->orderBy('id')
            ->first();

        return $existing ?? PayCardCode::create([
            'code'        => $this->newCode(),
            'property_id' => $property->id,
            'form'        => PayCardCode::FORM_PRINT,
            'paid_by'     => PayCardCode::PAID_BY_OWNER,
        ]);
    }

    public function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 7; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (PayCardCode::where('code', $code)->exists());

        return $code;
    }

    public function findCode(string $code): ?PayCardCode
    {
        return PayCardCode::where('code', strtoupper($code))->first();
    }

    /**
     * The property a code serves, or null when the code is unknown, not pointed anywhere, or the
     * owner has LEFT Centresidence (account deleted / deactivated). A PAUSED owner is still here:
     * their tenants must still be able to pay, so the card keeps working.
     */
    public function activeProperty(?PayCardCode $card): ?Property
    {
        if (! $card || ! $card->property_id) {
            return null;
        }
        $property = Property::find($card->property_id);
        if (! $property) {
            return null;
        }
        $owner = User::find($property->owner_user_id);
        if (! $owner || in_array((int) $owner->status, [USER_STATUS_INACTIVE, USER_STATUS_DELETED], true)) {
            return null;
        }

        return $property;
    }

    public function recordScan(PayCardCode $card): void
    {
        PayCardCode::whereKey($card->id)->update([
            'scans'           => DB::raw('scans + 1'),
            'last_scanned_at' => now(),
        ]);
    }

    // ── Who is scanning ──────────────────────────────────────────────────────

    /** Which channels this owner can reach tenants on right now. Depends on the OWNER only. */
    public function channels(int $ownerUserId): array
    {
        return [
            'sms'   => (int) getOption('ADVANTA_STATUS', 0) === 1 && SmsCreditsService::balance($ownerUserId) >= 1,
            'email' => (int) getOption('send_email_status', 0) === ACTIVE && (int) config('mail.status') === 1,
        ];
    }

    /** The ACTIVE tenant of this property whose registered phone is $rawPhone, if any. */
    public function tenantByPhone(Property $property, string $rawPhone): ?Tenant
    {
        $wanted = $this->normalizePhone($rawPhone);
        // Kenyan mobiles only for now (international-scope list: phone format).
        if (! preg_match('/^254(7|1)\d{8}$/', $wanted)) {
            return null;
        }

        // Compare normalised numbers in PHP: stored numbers come in every format (07.., +254.., spaces).
        return Tenant::with('user')
            ->where('property_id', $property->id)
            ->where('owner_user_id', $property->owner_user_id)
            ->where('status', TENANT_STATUS_ACTIVE)
            ->orderByDesc('id')
            ->get()
            ->first(fn (Tenant $t) => $t->user && $this->normalizePhone((string) $t->user->contact_number) === $wanted);
    }

    /** A signed-in tenant of this property (straight in, no phone step). */
    public function signedInTenant(Property $property): ?Tenant
    {
        $user = auth()->user();
        if (! $user || (int) $user->role !== USER_ROLE_TENANT) {
            return null;
        }

        return $this->activeTenantOf((int) optional($user->tenant)->id, $property);
    }

    /** The tenant this phone remembers (encrypted cookie), when they still live in this property. */
    public function rememberedTenant(Request $request, Property $property): ?Tenant
    {
        $id = $request->cookie(self::REMEMBER_COOKIE);

        return is_numeric($id) ? $this->activeTenantOf((int) $id, $property) : null;
    }

    private function activeTenantOf(int $tenantId, Property $property): ?Tenant
    {
        if ($tenantId < 1) {
            return null;
        }

        return Tenant::where('id', $tenantId)
            ->where('property_id', $property->id)
            ->where('status', TENANT_STATUS_ACTIVE)
            ->first();
    }

    // ── Sending the link ─────────────────────────────────────────────────────

    /**
     * Re-send the tenant's personal pay link on the owner's channels. Silently does nothing past the
     * per-tenant cap. Returns whether anything went out (callers must NOT tell the scanner).
     */
    public function sendLink(Tenant $tenant, Property $property): bool
    {
        $gapKey = 'paycard-resend-gap:' . $tenant->id;
        $dayKey = 'paycard-resend-day:' . $tenant->id;
        if (RateLimiter::tooManyAttempts($gapKey, 1) || RateLimiter::tooManyAttempts($dayKey, self::RESENDS_PER_DAY)) {
            return false;
        }
        RateLimiter::hit($gapKey, self::RESEND_GAP_SECONDS);
        RateLimiter::hit($dayKey, 86400);

        $ownerId  = (int) $property->owner_user_id;
        $channels = $this->channels($ownerId);
        $url      = route('scan.pay', $tenant->ensurePayToken());
        $sent     = false;

        $phone = optional($tenant->user)->contact_number;
        if ($channels['sms'] && $phone) {
            // Owner's credits: SendSmsJob → AdvantaSmsService deducts one from this owner.
            SendSmsJob::dispatch([$phone], __('Your rent payment link for :property: :url', [
                'property' => $property->name,
                'url'      => $url,
            ]), $ownerId);
            $sent = true;
        }

        $email = optional($tenant->user)->email;
        if ($channels['email'] && $email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Mail::to($email)->queue(new PayLinkMail($property->name, $url));
            $sent = true;
        }

        return $sent;
    }

    // ── Invoices ─────────────────────────────────────────────────────────────

    /** A tenant's unpaid invoices that have something to pay, oldest due first. */
    public static function unpaidFor(int $tenantId): Collection
    {
        if ($tenantId < 1) {
            return collect();
        }

        // Only invoices with something to pay: a total of zero or less is a credit (negative lines are
        // fine as discounts, but a whole invoice <= 0 is never "owed" and can't take an M-Pesa push).
        return Invoice::where('tenant_id', $tenantId)
            ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $i) => (float) $i->amount > 0)
            ->values();
    }

    /** The invoice's instant-pay token, refreshed only when missing/expired (sent links keep working). */
    public static function liveToken(Invoice $invoice): string
    {
        $expired = empty($invoice->payment_token)
            || empty($invoice->payment_token_expires_at)
            || \Carbon\Carbon::parse($invoice->payment_token_expires_at)->isPast();

        if ($expired) {
            $invoice->payment_token = (string) Str::uuid();
            $invoice->payment_token_expires_at = invoicePayTokenExpiry($invoice->due_date);
            $invoice->save();
        }

        return $invoice->payment_token;
    }

    // ── How an invoice is named to the payer ──────────────────────────────────

    /**
     * How the total was arrived at, line by line, from the SAVED invoice items (never recomputed from
     * anything the payer sends). A pro-rated rent line ("Rent — pro-rated (6/31 days)", also "final")
     * shows its days, and the "9,500 a month ÷ 31 × 6" sum only when the tenancy's monthly rent
     * reproduces the saved amount exactly (a rent changed since, or an agreed figure, just shows the days).
     * `show` is false for a plain one-line invoice, where a breakdown would only repeat the total.
     *
     * @return array{show:bool, lines:array<int, array{label:string, note:?string, amount:float}>}
     */
    public static function breakdown(Invoice $invoice): array
    {
        $invoice->loadMissing(['invoiceItems.invoiceType', 'tenant']);
        $lines = [];
        $explained = false;

        foreach ($invoice->invoiceItems as $item) {
            $type   = trim((string) optional($item->invoiceType)->name);
            $desc   = trim((string) $item->description);
            $amount = round((float) $item->amount, 2);
            $label  = $type !== '' ? $type : ($desc !== '' ? $desc : __('Charge'));
            $note   = null;

            if (strcasecmp($type, \App\Services\DepositService::DEPOSIT_TYPE_NAME) === 0) {
                $label = __('Security deposit');
            } elseif (strcasecmp($type, 'rent') === 0 && preg_match('/\((\d+)\s*\/\s*(\d+)/', $desc, $m)
                && (int) $m[1] >= 1 && (int) $m[2] >= 28 && (int) $m[2] <= 31 && (int) $m[1] <= (int) $m[2]) {
                [$days, $dim] = [(int) $m[1], (int) $m[2]];
                $explained = true;
                $note = __(':days of :dim days', ['days' => $days, 'dim' => $dim]);
                foreach (self::monthlyRentCandidates($invoice) as $monthly) {
                    if (round($monthly / $dim * $days, 2) === $amount) {
                        $note .= ' · ' . __(':rent a month ÷ :dim × :days', [
                            'rent' => number_format($monthly, fmod($monthly, 1) == 0 ? 0 : 2), 'dim' => $dim, 'days' => $days,
                        ]);
                        break;
                    }
                }
            } elseif ($desc !== '' && strcasecmp($desc, $type) !== 0) {
                $note = $desc;
            }

            $lines[] = ['label' => $label, 'note' => $note, 'amount' => $amount];
        }

        return ['show' => count($lines) > 1 || $explained, 'lines' => $lines];
    }

    /** The tenancy's monthly rent figures a pro-rated line may have been worked from. */
    private static function monthlyRentCandidates(Invoice $invoice): array
    {
        $tenant = $invoice->tenant;
        $unitRent = $invoice->property_unit_id
            ? (float) \App\Models\PropertyUnit::whereKey($invoice->property_unit_id)->value('general_rent')
            : 0.0;

        return array_values(array_unique(array_filter([(float) optional($tenant)->general_rent, $unitRent], fn ($v) => $v > 0)));
    }

    /** What the invoice is FOR (its item types), e.g. ['Rent'] or ['Rent', 'Water']. */
    public static function typeNames(Invoice $invoice): array
    {
        return $invoice->invoiceItems->map(fn ($i) => optional($i->invoiceType)->name)
            ->filter()->map(fn ($n) => trim((string) $n))->unique()->values()->all();
    }

    /**
     * The pay button's words. The month alone can repeat (rent and water both "December"), so a
     * single-type invoice also names its type: "Pay December water · KES 1".
     */
    public static function payLabel(Invoice $invoice): string
    {
        $types = self::typeNames($invoice);
        $what = trim($invoice->month . (count($types) === 1 ? ' ' . mb_strtolower($types[0]) : ''));
        // The pay button sends an M-Pesa prompt: show what the prompt will charge (whole shillings).
        $amount = number_format(mpesaWholeShillings($invoice->amount));

        return __('Pay :what · KES :amount', ['what' => $what, 'amount' => $amount]);
    }

    /** Pill colours [background, text] per invoice type, stable for any custom type name. */
    public static function pillColors(string $type): array
    {
        $known = [
            'rent' => ['#E8F0F9', '#185FA5'], 'water' => ['#E0F4F8', '#0B6E85'], 'deposit' => ['#EFE9FB', '#5B3DB5'],
            'security deposit' => ['#EFE9FB', '#5B3DB5'], 'electricity' => ['#FEF3DC', '#92590A'],
            'repair' => ['#FDECE4', '#B54708'], 'late fee' => ['#FEE4E2', '#B42318'], 'service charge' => ['#E6F4EA', '#1E7B3A'],
        ];
        $palette = [['#E8F0F9', '#185FA5'], ['#E0F4F8', '#0B6E85'], ['#EFE9FB', '#5B3DB5'], ['#FEF3DC', '#92590A'],
            ['#E6F4EA', '#1E7B3A'], ['#FDECE4', '#B54708'], ['#F1F3F6', '#475467']];
        $key = mb_strtolower(trim($type));

        return $known[$key] ?? $palette[crc32($key) % count($palette)];
    }

    /** 07XX / 01XX / 7XXXXXXXX / +2547XX / 2547XX → 2547XXXXXXXX (digits only). */
    public function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '254' . substr($digits, 1);
        }
        if (strlen($digits) === 9 && (str_starts_with($digits, '7') || str_starts_with($digits, '1'))) {
            return '254' . $digits;
        }

        return $digits;
    }
}
