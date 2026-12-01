<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The seeded default agreement said "The Tenant has paid a deposit of {{deposit_amount}}" — wrong
 * when the agreement is signed BEFORE move-in (application pipeline) and it printed "—" when no
 * deposit was set. Clause 4 now renders {{deposit_clause}}, a full sentence for both cases.
 *
 * Only templates that still carry the ORIGINAL clause text verbatim are upgraded — an owner's own
 * wording is never touched. Unsigned agreements pick the new wording up on their next view
 * (AgreementService::refreshUnsigned); signed ones are frozen and never change.
 */
return new class extends Migration {
    private string $old = "<p><strong>4. Deposit.</strong> The Tenant has paid a deposit of {{deposit_amount}}, refundable at the\nend of the tenancy less any lawful deductions for unpaid rent, utilities or damage beyond fair wear and tear.</p>";
    private string $new = "<p><strong>4. Deposit.</strong> {{deposit_clause}}</p>";

    public function up(): void
    {
        if (! Schema::hasTable('agreement_templates')) {
            return;
        }
        foreach ([$this->old, str_replace("\n", "\r\n", $this->old)] as $old) {
            DB::table('agreement_templates')->where('body', 'like', '%' . $old . '%')->orderBy('id')
                ->each(function ($t) use ($old) {
                    DB::table('agreement_templates')->where('id', $t->id)
                        ->update(['body' => str_replace($old, $this->new, $t->body), 'updated_at' => now()]);
                });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('agreement_templates')) {
            return;
        }
        DB::table('agreement_templates')->where('body', 'like', '%' . $this->new . '%')->orderBy('id')
            ->each(function ($t) {
                DB::table('agreement_templates')->where('id', $t->id)
                    ->update(['body' => str_replace($this->new, $this->old, $t->body)]);
            });
    }
};
