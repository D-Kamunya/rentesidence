<?php

namespace App\Http\Controllers;

use App\Services\PayCard\PayCardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Public side of the inside PROPERTY pay card (/r/{code}). See PayCardService for the rules.
 * One QR, two doors: "Pay rent" (phone → we re-send the tenant's own pay link) and "New here?".
 */
class PayCardController extends Controller
{
    /** Phone-link requests per device (IP) per day, on top of the route's per-minute throttle. */
    private const DEVICE_REQUESTS_PER_DAY = 20;

    public function __construct(private PayCardService $cards)
    {
    }

    public function show(Request $request, string $code)
    {
        $card = $this->cards->findCode($code);
        $property = $this->cards->activeProperty($card);
        if (! $property) {
            return $this->inactive();
        }

        $isOwner = auth()->check() && (int) auth()->id() === (int) $property->owner_user_id;
        $isBot = (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit/i', (string) $request->userAgent());
        if (! $isOwner && ! $isBot) {
            $this->cards->recordScan($card);
        }

        // A signed-in tenant of this property, or a phone that opened its link before, goes straight in.
        $tenant = $this->cards->signedInTenant($property) ?? $this->cards->rememberedTenant($request, $property);
        if ($tenant) {
            return redirect()->route('scan.pay', $tenant->ensurePayToken());
        }

        return view('pay-card.landing', [
            'pageTitle' => __('Pay rent') . ' · ' . $property->name,
            'property'  => $property,
            'code'      => $card->code,
            'channels'  => $this->cards->channels((int) $property->owner_user_id),
            'sent'      => (bool) session('pay_card_sent', false),
        ]);
    }

    /**
     * "Send me my link". The reply is IDENTICAL whether or not the number matched, so the page can't
     * be used to test who lives here. Sending is capped per tenant (inside sendLink) and per device.
     */
    public function sendLink(Request $request, string $code)
    {
        $request->validate(['phone' => 'required|string|max:20']);

        $card = $this->cards->findCode($code);
        $property = $this->cards->activeProperty($card);
        if (! $property) {
            return $this->inactive();
        }

        $deviceKey = 'paycard-device:' . sha1((string) $request->ip());
        if (! RateLimiter::tooManyAttempts($deviceKey, self::DEVICE_REQUESTS_PER_DAY)) {
            RateLimiter::hit($deviceKey, 86400);
            $tenant = $this->cards->tenantByPhone($property, (string) $request->input('phone'));
            if ($tenant) {
                $this->cards->sendLink($tenant, $property);
            }
        }

        return redirect()->route('pay-card.show', $card->code)->with('pay_card_sent', true);
    }

    /** "Not you?" — this phone stops opening someone's pay page on the next scan. */
    public function forget()
    {
        return response()->view('scan-pay.notice', [
            'pageTitle' => __('Phone forgotten'),
            'heading'   => __('Done. This phone is forgotten'),
            'message'   => __('Scan the pay card again and enter your own phone number to get your payment link.'),
        ])->withCookie(cookie()->forget(PayCardService::REMEMBER_COOKIE));
    }

    private function inactive()
    {
        return response()->view('scan-pay.notice', [
            'pageTitle' => __('Payment code inactive'),
            'heading'   => __('This payment code isn’t active'),
            'message'   => __('Please contact your landlord for how to pay rent.'),
        ], 410);
    }
}
