<?php

namespace App\Console\Commands;

use App\Mail\Concerns\SendsCsMail;
use App\Models\HouseHuntApplication;
use App\Models\PropertyUnit;
use App\Models\User;
use App\Services\OwnerStandingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * "Still waiting? Here are similar homes." (twin/placard sitting, 2026-12-05)
 *
 * An application to a PAUSED owner waits, locked, until they renew. If a week passes and the
 * applicant OPTED IN ("tell me about similar homes if this one doesn't work out"), we send ONE
 * email: their application stays open, plus a few similar vacancies nearby from other owners and,
 * for guests, a free-account offer. Never more than one per application; never to non-opt-ins;
 * never anything about the owner's billing.
 */
class ApplicationsSimilarHomes extends Command
{
    use SendsCsMail;

    protected $signature = 'applications:similar-homes {--dry-run : List who would be emailed without sending}';
    protected $description = 'Email opted-in applicants still waiting on a paused owner after a week, with similar homes';

    public const WAIT_DAYS = 7;

    public function handle(OwnerStandingService $standing): int
    {
        if (! Schema::hasColumn('house_hunt_applications', 'similar_homes_opt_in')) {
            $this->warn('Columns not migrated yet — nothing to do.');
            return self::SUCCESS;
        }
        $dry = (bool) $this->option('dry-run');

        $apps = HouseHuntApplication::with('propertyUnit.property.propertyDetail')
            ->where('status', HOUSE_HUNT_APPLICATION_PENDING)
            ->where('similar_homes_opt_in', true)
            ->whereNull('similar_homes_sent_at')
            ->whereNotNull('email')
            ->where('created_at', '<=', now()->subDays(self::WAIT_DAYS))
            ->orderBy('id')
            ->get();

        $sent = 0;
        foreach ($apps as $app) {
            $property = $app->propertyUnit?->property;
            if (! $property || ! $standing->isApplicationLocked($app, (int) $property->owner_user_id)) {
                continue; // the owner can see it (active, or it predates the pause) — they're on it
            }

            $similar = $this->similarHomes($property);
            $this->line("#{$app->id} {$app->email}: " . count($similar) . ' similar home(s)');
            if ($dry) {
                continue;
            }

            $this->sendCs([$app->email], __('Still waiting? Here are similar homes'), $this->mail($app, $property, $similar));
            $app->similar_homes_sent_at = now();
            $app->save();
            $sent++;
        }

        $this->info(($dry ? '[dry-run] ' : '') . "Done. {$sent} applicant(s) emailed.");
        return self::SUCCESS;
    }

    /**
     * Up to 3 vacant units at OTHER owners' properties in the same city (else the same state).
     *
     * @return list<array{label:string, rent:float, url:string}>
     */
    public function similarHomes($property, int $limit = 3): array
    {
        $detail = $property->propertyDetail;
        foreach ([['city_id', $detail?->city_id], ['state_id', $detail?->state_id]] as [$col, $val]) {
            if (! $val) {
                continue;
            }
            $units = PropertyUnit::with('property')
                ->whereDoesntHave('activeTenant')
                ->listable()
                ->whereHas('property', fn ($q) => $q->where('owner_user_id', '!=', $property->owner_user_id))
                ->whereHas('property.propertyDetail', fn ($d) => $d->whereRaw("LOWER({$col}) = ?", [strtolower((string) $val)]))
                ->orderBy('general_rent')
                ->limit($limit)->get();
            if ($units->isNotEmpty()) {
                return $units->map(fn ($u) => [
                    'label' => trim(($u->unit_name ?? __('Unit')) . ' · ' . ($u->property->name ?? '')),
                    'rent'  => (float) $u->general_rent,
                    'url'   => route('house-hunt.view', $u->property_id),
                ])->values()->all();
            }
        }
        return [];
    }

    private function mail(HouseHuntApplication $app, $property, array $similar): array
    {
        $unitLabel = $app->propertyUnit?->unit_name ?? __('the home');
        $blocks = [
            ['type' => 'text', 'html' => __('Hi :name, you applied for <strong>:unit</strong> at <strong>:property</strong> a week ago. The owner hasn\'t responded yet. Your application stays open, and they\'ll see it as soon as they\'re back.', [
                'name' => e($app->first_name ?: __('there')), 'unit' => e($unitLabel), 'property' => e($property->name ?? ''),
            ])],
        ];
        if ($similar) {
            $blocks[] = ['type' => 'text', 'html' => __('Meanwhile, here are similar homes nearby:')];
            foreach ($similar as $h) {
                $blocks[] = ['type' => 'text', 'html' => '<a href="' . e($h['url']) . '">' . e($h['label']) . '</a> — KES ' . number_format($h['rent']) . ' ' . __('a month')];
            }
        }
        $blocks[] = ['type' => 'button', 'label' => __('Browse more homes'), 'url' => route('house.hunt')];
        if (! User::where('email', $app->email)->exists()) {
            $blocks[] = ['type' => 'note', 'text' => __('Create a free account to track your applications and get homes like these as they open up.')];
            $blocks[] = ['type' => 'button', 'label' => __('Create a free account'), 'url' => route('tenant.join', ['for' => 'moving', 'email' => $app->email])];
        }

        return [
            'eyebrow'   => __('Your application'),
            'title'     => __('Still waiting? Here are similar homes'),
            'preheader' => __('Your application for :unit is still open.', ['unit' => $unitLabel]),
            'blocks'    => $blocks,
            'footnote'  => __('You\'re getting this one email because you asked us to suggest similar homes if your application didn\'t work out. We won\'t send another.'),
        ];
    }
}
