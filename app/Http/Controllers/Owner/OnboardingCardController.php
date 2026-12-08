<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\Tenant;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Printable QR cards.
 *  - show():    the PROPERTY pay card (pay-card sitting, 2026-12-07). One QR for a common wall INSIDE
 *               the property: "Pay rent" (phone → the tenant's own pay link) + "New here?" (set up an
 *               account). It replaced the old onboarding card, so the building carries ONE inside QR.
 *               The QR holds a re-pointable short code (/r/{code}), never a property id.
 *  - payCard(): the per-tenant card, an owner opt-in for single homes; kept INSIDE the home.
 */
class OnboardingCardController extends Controller
{
    public function show($property, \App\Services\PayCard\PayCardService $cards)
    {
        $property = Property::where('owner_user_id', auth()->id())->findOrFail($property);

        $url = route('pay-card.show', $cards->printCodeFor($property)->code);
        // SVG needs no imagick/gd — safe on any host. Error correction H (30%): the CS mark sits over the
        // centre of the code and it still survives scuffs, fading or a pin through a corner.
        $qr  = QrCode::format('svg')->size(240)->margin(0)->errorCorrection('H')->generate($url);

        return view('owner.property.onboarding-card', [
            'property' => $property,
            'qrSvg'    => $qr,
            'url'      => $url,
            'appName'  => getOption('app_name') ?: 'Centresidence',
        ]);
    }

    /**
     * A printable scan-to-pay card for one tenant: their unit + a QR encoding the STABLE scan-to-pay
     * link. The tenant scans it to pay by M-Pesa, no login. Keep it INSIDE the home: scanning it shows
     * the tenant's name and what they owe. The QR never changes; it resolves what's due each time.
     */
    public function payCard($tenant)
    {
        $tenant = Tenant::with(['user', 'unit', 'property'])
            ->where('owner_user_id', auth()->id())
            ->findOrFail($tenant);

        $url = route('scan.pay', $tenant->ensurePayToken());
        $qr  = QrCode::format('svg')->size(240)->margin(0)->errorCorrection('H')->generate($url);

        return view('owner.tenant.scan-pay-card', [
            'tenant'  => $tenant,
            'qrSvg'   => $qr,
            'url'     => $url,
            'appName' => getOption('app_name') ?: 'Centresidence',
        ]);
    }
}
