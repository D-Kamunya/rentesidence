<?php

namespace App\Console\Commands;

use App\Centresidence\Services\OwnerBillingStandingService;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceRecurringSetting;
use App\Models\Property;
use App\Models\Tenant;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Jobs\SendSmsJob;
use App\Jobs\SendInvoiceNotificationAndEmailJob;
use Illuminate\Support\Str;

class GenerateInvoice extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'generate:invoice';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate invoice by invoice recurring setting';

    /**
     * Execute the console command.
     *
     * @return int
     */

    public function handle()
    {
        // Plug-and-play auto-recurring: before generating, make sure every active tenant on a
        // recurring (monthly/yearly) unit has an auto-recurring rent setting derived from the
        // unit — so rent bills even when the owner never configured "recurring settings".
        // Idempotent (ensureUnitRecurringSetting no-ops when a setting already exists).
        $recurringService = app(\App\Services\InvoiceRecurringService::class);
        Tenant::where('status', TENANT_STATUS_ACTIVE)->get()->each(function ($tenant) use ($recurringService) {
            $recurringService->ensureUnitRecurringSetting($tenant);
        });

        $invoiceRecurringSettings =  InvoiceRecurringSetting::query()
            ->with('items')
            ->where('status', ACTIVE)
            ->get();

        $standing     = app(OwnerBillingStandingService::class);
        $overdueCache = []; // owner_user_id => bool (computed once per owner per run)
        $pausedCache  = []; // owner_user_id => bool (OwnerStandingService, once per owner per run)
        $ownerInvoiceCounts = []; // owner_user_id => invoices generated this run (for the SMS pre-flight)

        foreach ($invoiceRecurringSettings as $invoiceRecurring) {
            // Enforcement: pause auto-invoicing for owners whose module-infra bill is
            // overdue — auto-invoicing is money-making too, so it mustn't keep earning
            // for an owner who's withholding infra (mirrors the readonly HTTP gate).
            // Fail-open: any evaluation error leaves invoicing untouched.
            $ownerUserId = Property::where('id', $invoiceRecurring->property_id)->value('owner_user_id');
            if ($ownerUserId) {
                if (! array_key_exists($ownerUserId, $overdueCache)) {
                    try {
                        $overdueCache[$ownerUserId] = $standing->infraStanding((int) $ownerUserId)['state'] === 'overdue';
                    } catch (\Throwable $e) {
                        $overdueCache[$ownerUserId] = false;
                    }
                }
                if ($overdueCache[$ownerUserId]) {
                    echo "Skipped (owner infrastructure bill overdue) \n";
                    continue;
                }
                // Lapsed plan, over the Free cap, grace over → PAUSED: no new invoices until they
                // renew (OwnerStandingService; during grace invoicing carries on). Resumes from the
                // current month on renewal — missed months are never back-billed.
                if (! array_key_exists($ownerUserId, $pausedCache)) {
                    $pausedCache[$ownerUserId] = app(\App\Services\OwnerStandingService::class)->isPaused((int) $ownerUserId);
                }
                if ($pausedCache[$ownerUserId]) {
                    echo "Skipped (owner account paused — plan not renewed) \n";
                    continue;
                }
            }

            $tenant = Tenant::where('unit_id', $invoiceRecurring->property_unit_id)->where('status', TENANT_STATUS_ACTIVE)->first();
            // Never bill before the lease begins (e.g. activated today, lease starts next month).
            if (!is_null($tenant) && $recurringService->leaseNotStarted($tenant, (int) $invoiceRecurring->recurring_type)) {
                echo "Skipped (lease not started) \n";
                continue;
            }
            if (!is_null($tenant)) {
                if ($invoiceRecurring->recurring_type == INVOICE_RECURRING_TYPE_MONTHLY) {
                    // Idempotency by billing_period (first-of-month) — unambiguous and year-safe,
                    // and shared with the on-demand advance-pay flow so they never double-bill.
                    // Billed on any unit (transfer), deleted = waived, or held by a hand-made rent invoice (2026-12-28).
                    $invoiceExist = $recurringService->monthBilled($tenant, now()->startOfMonth());
                    if (!$invoiceExist) {
                        // The lease's own month with no first-invoice choice: from the move-in day, never the whole month.
                        $this->generateInvoice($tenant, $invoiceRecurring,
                            $recurringService->leaseMonthProration($tenant, $invoiceRecurring, now()->startOfMonth()));
                        if ($ownerUserId) { $ownerInvoiceCounts[$ownerUserId] = ($ownerInvoiceCounts[$ownerUserId] ?? 0) + 1; }
                        echo "Created \n";
                    } else {
                        echo "Already Created \n";
                    }
                } elseif ($invoiceRecurring->recurring_type == INVOICE_RECURRING_TYPE_YEARLY) {
                    // This year's RENT (2026-12-28): by the period it bills, not the day it was made (a first invoice
                    // raised in December for a January lease is January's), on any unit, deleted = waived. A water or
                    // repair invoice carries no period, so it never stands in for the rent.
                    $invoiceExist = Invoice::withTrashed()
                        ->where('tenant_id', $tenant->id)
                        ->whereYear('billing_period', now()->year)
                        ->whereNotIn('id', $this->openingBalanceInvoiceIds((int) $tenant->owner_user_id))
                        ->exists();
                    if (!$invoiceExist) {
                        $this->generateInvoice($tenant,$invoiceRecurring);
                        if ($ownerUserId) { $ownerInvoiceCounts[$ownerUserId] = ($ownerInvoiceCounts[$ownerUserId] ?? 0) + 1; }
                        echo "Created \n";
                    } else {
                        echo "Already Created \n";
                    }
                } elseif ($invoiceRecurring->recurring_type == INVOICE_RECURRING_TYPE_CUSTOM) {
                    // RENT within the cycle (2026-12-28): only invoices that bill a period count, so a water or repair
                    // invoice never stops the rent; any unit; deleted = waived.
                    $invoiceExist = Invoice::withTrashed()
                        ->where('tenant_id', $tenant->id)
                        ->whereNotNull('billing_period')
                        ->whereDate('created_at', '>', now()->subDays($invoiceRecurring->cycle_day))
                        ->whereNotIn('id', $this->openingBalanceInvoiceIds((int) $tenant->owner_user_id))
                        ->exists();
                    if (!$invoiceExist) {
                        $this->generateInvoice($tenant,$invoiceRecurring);
                        if ($ownerUserId) { $ownerInvoiceCounts[$ownerUserId] = ($ownerInvoiceCounts[$ownerUserId] ?? 0) + 1; }
                        echo "Created \n";
                    } else {
                        echo "Already Created \n";
                    }
                }
            }

        }

        // SMS pre-flight: nudge any owner whose credit balance won't cover one invoice SMS per
        // tenant billed this run, so they top up and the blocked texts can be retried.
        try {
            \App\Services\Sms\SmsCreditsService::preflightInvoiceRun($ownerInvoiceCounts);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Invoice SMS pre-flight failed: ' . $e->getMessage());
        }
    }

    /**
     * An import's carried-over arrears are not rent: the yearly/custom "already billed this period?" checks look at
     * any invoice, so an Opening Balance raised this year stopped that tenant's yearly rent (2026-12-28).
     */
    private function openingBalanceInvoiceIds(int $ownerUserId)
    {
        return \App\Models\InvoiceItem::query()->select('invoice_id')
            ->whereIn('invoice_type_id', \App\Models\InvoiceType::where('owner_user_id', $ownerUserId)->where('name', 'Opening Balance')->select('id'));
    }

    /** @param array{amount:float,description:string}|null $prorated one pro-rated rent line instead of the setting's items */
    public function generateInvoice($tenant, $invoiceRecurring, ?array $prorated = null)
    {
        DB::beginTransaction();
        try {
            $now = now();
            $invoice = new Invoice();
            $invoice->name = ownerInvoicePrefix((int) $invoiceRecurring->owner_user_id); // the owner's ONE prefix setting
            $invoice->tenant_id = $tenant->id;
            $invoice->owner_user_id = $invoiceRecurring->owner_user_id;
            $invoice->invoice_recurring_setting_id = $invoiceRecurring->id;
            $invoice->property_id = $invoiceRecurring->property_id;
            $invoice->property_unit_id = $invoiceRecurring->property_unit_id;
            $invoice->month = month($now->format('n'));
            $invoice->billing_period = now()->startOfMonth()->toDateString();
            $invoice->due_date = $now->addDays($invoiceRecurring->due_day_after)->endOfDay();
            $invoice->payment_token = Str::uuid();
            $invoice->payment_token_expires_at = invoicePayTokenExpiry($invoice->due_date);
            $invoice->save();
            $totalAmount = 0;
            // Pro-rated: one rent line on the setting's rent type, exactly like the move-in pro-rate.
            $lines = $prorated
                ? [(object) ['invoice_type_id' => optional($invoiceRecurring->items->first())->invoice_type_id, 'amount' => $prorated['amount'], 'description' => $prorated['description']]]
                : $invoiceRecurring->items;
            foreach ($lines as $item) {
                $invoiceItem = new InvoiceItem();
                $invoiceItem->invoice_id = $invoice->id;
                $invoiceItem->invoice_type_id = $item->invoice_type_id;
                $invoiceItem->amount = $item->amount;
                $invoiceItem->description = InvoiceItem::descriptionOr($item->description, $invoice); // blank → "Billed for <month>"
                $invoiceItem->save();
                $totalAmount += $invoiceItem->amount;
            }
            $invoice->amount = $totalAmount;
            $invoice->save();
            DB::commit();

            $message = __('New :month invoice from :app, due :date. Pay instantly: :url', [
                'month' => $invoice->month,
                'app'   => getOption('app_name') ?: 'Centresidence',
                'date'  => $invoice->due_date,
                'url'   => route('instant.invoice.pay', ['token' => $invoice->payment_token]),
            ]);
            SendSmsJob::dispatch([$tenant->user->contact_number], $message, $invoice->owner_user_id);
            
            $emailData = (object) [
                'subject'   => __('Invoice') . ' ' . $invoice->invoice_no . ' ' . __('due on') . ' ' . $invoice->due_date,
                'title'     => __('A new invoice was generated!'),
                'message'   => __('You have a new invoice'),
            ];
            $notificationData = (object) [
                'title'   => __("You have a new invoice"),
                'body'    => __("Please check the invoice and respond as soon as possible."),
                'url'     => route('tenant.invoice.index')
            ];
            SendInvoiceNotificationAndEmailJob::dispatch($invoice,$emailData,$notificationData);
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            return false;
        }
    }
}
