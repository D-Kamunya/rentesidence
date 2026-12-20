<?php

namespace Database\Seeders;

use App\Models\AcademyModule;
use Illuminate\Database\Seeder;

/**
 * Puts the opening modules (the ones that open the dashboard and first leads, see AcademyAccess) first:
 * Welcome, Plans & pricing, Finding leads. That's how you earn, what it costs, how to register someone.
 *
 * Only moves the last two up behind the first module; every other module keeps its relative order.
 * Content, quizzes and progress are untouched (progress keys on module id). Its own seeder so a live
 * install can run it without AffiliateAcademySeeder, which may rebuild the course. Runs once, so an
 * admin's later reordering sticks; does nothing if either title was changed.
 *
 *   php artisan db:seed --class=AcademyOpeningOrderSeeder
 */
class AcademyOpeningOrderSeeder extends Seeder
{
    private const DONE = 'affiliate_academy_opening_order_v1';

    private const UP = [
        'Plans & pricing — Free, Trial, Transaction & Subscription',
        'Finding, qualifying & owning your leads',
    ];

    public function run(): void
    {
        if (! getOption(self::DONE)) {
            $this->reorder();
        }
    }

    public function reorder(): void
    {
        $modules = AcademyModule::orderBy('module_order')->orderBy('id')->get();
        $moved   = collect(self::UP)->map(fn ($title) => $modules->firstWhere('title', $title))->filter();
        if ($moved->count() !== count(self::UP)) {
            return;
        }

        $rest = $modules->whereNotIn('id', $moved->pluck('id'))->values();
        $rest->take(1)->concat($moved)->concat($rest->slice(1))->values()
            ->each(fn ($m, $i) => $m->update(['module_order' => $i + 1]));

        setOption(self::DONE, '1');
    }
}
