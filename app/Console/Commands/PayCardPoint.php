<?php

namespace App\Console\Commands;

use App\Models\PayCardCode;
use App\Models\Property;
use App\Services\PayCard\PayCardService;
use Illuminate\Console\Command;

/**
 * Issue or re-point a pay card / plate code (pay-card sitting, decision 5).
 *   paycard:point --new --property=12 --form=plate --paid-by=centresidence   issue a new plate code
 *   paycard:point ABC2345 --property=40                                        re-point a collected plate
 *   paycard:point ABC2345 --off                                                switch a code off
 */
class PayCardPoint extends Command
{
    protected $signature = 'paycard:point {code? : existing code to re-point} {--new} {--property=} {--off}
        {--form=plate : print|laminated|plate} {--paid-by=centresidence : owner|centresidence} {--note=}';

    protected $description = 'Issue, re-point or switch off a property pay card / plate code';

    public function handle(PayCardService $cards): int
    {
        $propertyId = $this->option('property');
        if ($propertyId !== null && ! Property::whereKey((int) $propertyId)->exists()) {
            $this->error("No property #{$propertyId}.");
            return self::FAILURE;
        }

        if ($this->option('new')) {
            $form = (string) $this->option('form');
            $paidBy = (string) $this->option('paid-by');
            if (! in_array($form, [PayCardCode::FORM_PRINT, PayCardCode::FORM_LAMINATED, PayCardCode::FORM_PLATE], true)
                || ! in_array($paidBy, [PayCardCode::PAID_BY_OWNER, PayCardCode::PAID_BY_CENTRESIDENCE], true)) {
                $this->error('Bad --form or --paid-by.');
                return self::FAILURE;
            }
            $card = PayCardCode::create([
                'code' => $cards->newCode(), 'property_id' => $propertyId ? (int) $propertyId : null,
                'form' => $form, 'paid_by' => $paidBy, 'note' => $this->option('note'),
            ]);
            $this->info("Issued {$card->code} → " . route('pay-card.show', $card->code));
            return self::SUCCESS;
        }

        $card = $this->argument('code') ? $cards->findCode((string) $this->argument('code')) : null;
        if (! $card) {
            $this->error('Give an existing code, or --new.');
            return self::FAILURE;
        }
        if (! $this->option('off') && $propertyId === null) {
            $this->error('Give --property=ID or --off.');
            return self::FAILURE;
        }

        $from = $card->property_id ?: 'nothing';
        $card->property_id = $this->option('off') ? null : (int) $propertyId;
        $card->save();
        $this->info("{$card->code}: property {$from} → " . ($card->property_id ?: 'off') . " ({$card->form}, paid by {$card->paid_by})");

        return self::SUCCESS;
    }
}
