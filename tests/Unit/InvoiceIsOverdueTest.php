<?php

namespace Tests\Unit;

use Carbon\Carbon;
use Tests\TestCase;

/** ONE "Overdue" rule for every badge (queue 2026-12-09 #6). */
class InvoiceIsOverdueTest extends TestCase
{
    private function inv(array $a): object
    {
        return (object) array_merge(['status' => INVOICE_STATUS_PENDING, 'amount' => 1000, 'due_date' => null], $a);
    }

    public function test_unpaid_and_past_due_is_overdue_even_with_status_still_pending(): void
    {
        $this->assertTrue(invoiceIsOverdue($this->inv(['due_date' => Carbon::yesterday()->toDateString()])));
        $this->assertTrue(invoiceIsOverdue($this->inv(['status' => INVOICE_STATUS_OVER_DUE, 'due_date' => Carbon::tomorrow()->toDateString()])));
    }

    public function test_due_today_later_or_with_no_date_is_not_overdue(): void
    {
        $this->assertFalse(invoiceIsOverdue($this->inv(['due_date' => Carbon::today()->toDateString()])));
        $this->assertFalse(invoiceIsOverdue($this->inv(['due_date' => Carbon::today()->endOfDay()->toDateTimeString()])));
        $this->assertFalse(invoiceIsOverdue($this->inv(['due_date' => Carbon::tomorrow()->toDateString()])));
        $this->assertFalse(invoiceIsOverdue($this->inv(['due_date' => null])));
    }

    public function test_paid_or_a_credit_is_never_overdue(): void
    {
        $past = Carbon::today()->subMonth()->toDateString();
        $this->assertFalse(invoiceIsOverdue($this->inv(['status' => INVOICE_STATUS_PAID, 'due_date' => $past])));
        $this->assertFalse(invoiceIsOverdue($this->inv(['amount' => -1, 'due_date' => $past])));
        $this->assertFalse(invoiceIsOverdue($this->inv(['amount' => 0, 'due_date' => $past])));
        $this->assertFalse(invoiceIsOverdue(null));
    }
}
