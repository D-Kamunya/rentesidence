<?php

namespace Tests\Feature\Tenant;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceType;
use App\Models\Tenant;
use App\Services\InvoiceRecurringService;
use App\Services\PayCard\PayCardService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * The pro-rated first rent divides by THAT month's real length (28, 29 in a leap year, 30 or 31), and the
 * tenant's "How this is worked out" line shows the same days and sum (user check, 2026-12-26).
 */
class ProrationDaysTest extends TestCase
{
    public static function months(): array
    {
        return [
            'February (28)'      => ['2027-02-26', 3, 28, 1017.86],
            'February leap (29)' => ['2028-02-26', 4, 29, 1310.34],
            'April (30)'         => ['2027-04-26', 5, 30, 1583.33],
            'December (31)'      => ['2026-12-26', 6, 31, 1838.71],
            'move in on the 1st' => ['2027-04-01', 30, 30, 9500.00],
            'move in on the last day' => ['2027-01-31', 1, 31, 306.45],
        ];
    }

    /** @dataProvider months */
    public function test_the_days_follow_the_months_real_length(string $moveIn, int $days, int $dim, float $amount): void
    {
        $pr = app(InvoiceRecurringService::class)->proratedRent(9500, Carbon::parse($moveIn));
        $this->assertSame([$dim, $days, $amount], [$pr['days_in_month'], $pr['days_remaining'], $pr['amount']]);

        // The line as createMoveInInvoice saves it → what the tenant reads on the pay page.
        \Illuminate\Database\Eloquent\Model::unguard();
        $tenant = new Tenant(['general_rent' => 9500]);
        $item = new InvoiceItem(['amount' => $pr['amount'], 'description' => 'Rent — pro-rated (' . $days . '/' . $dim . ' days)']);
        $item->setRelation('invoiceType', new InvoiceType(['name' => 'Rent']));
        $invoice = new Invoice(['amount' => $pr['amount']]);
        $invoice->setRelation('invoiceItems', collect([$item]));
        $invoice->setRelation('tenant', $tenant);

        \Illuminate\Database\Eloquent\Model::reguard();
        $line = PayCardService::breakdown($invoice)['lines'][0];
        $this->assertSame("$days of $dim days · 9,500 a month ÷ $dim × $days", $line['note']);
    }
}
