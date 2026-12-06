<?php

namespace App\Services;

use App\Models\Bank;
use App\Models\MpesaAccount;
use App\Models\Gateway;
use App\Models\GatewayCurrency;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GatewayService
{
    use ResponseTrait;

    public function getAll()
    {
        return Gateway::where('owner_user_id', auth()->id())->get();
    }

    public function getActiveAll($ownerUserId)
    {
        $gateway = Gateway::where('owner_user_id', $ownerUserId)->where('status', ACTIVE)->get();
        return $gateway?->makeHidden(['created_at', 'deleted_at', 'updated_at', 'owner_user_id']);
    }

    public function getActiveAllWithCurrencies($ownerUserId)
    {
        $gateways = Gateway::where('owner_user_id', $ownerUserId)->where('status', ACTIVE)->get();
        foreach ($gateways as $gateway) {
            $gateway->image = asset($gateway->image);
            $gateway->currencies = GatewayCurrency::where('gateway_id', $gateway->id)->get();
        }
        return $gateways?->makeHidden(['created_at', 'deleted_at', 'updated_at', 'owner_user_id']);
    }

    public function getActiveBanks()
    {
        $data = Bank::where('owner_user_id', auth()->user()->owner_user_id)->where('status', ACTIVE)->get();
        return $data?->makeHidden(['created_at', 'deleted_at', 'updated_at', 'owner_user_id']);
    }

    public function getActiveMpesaAccounts()
    {
        $data = MpesaAccount::where('owner_user_id', auth()->user()->owner_user_id)->where('status', ACTIVE)->get();
        return $data?->makeHidden(['created_at', 'deleted_at', 'updated_at', 'owner_user_id']);
    }

    public function getInfo($id)
    {
        // SECURITY: own gateways only — the row carries the M-Pesa key/secret.
        return Gateway::where('owner_user_id', auth()->id())->findOrFail($id);
    }

    public function getCurrenciesByGatewayId($id)
    {
        $data['gateway'] = $this->getInfo($id);
        if ($data['gateway']->slug == 'bank') {
            $data['banks'] = $this->banks();
        }elseif ($data['gateway']->slug == 'mpesa') {
            $data['mpesaAccounts'] = $this->mpesaAccounts();
            // Owners scope accounts to properties ("Use for"); the admin's platform accounts have none,
            // so an empty list hides that control.
            $data['mpesaProperties'] = \App\Models\Property::where('owner_user_id', auth()->id())
                ->orderBy('name')->get(['id', 'name']);
            $data['mpesaCoverage'] = app(MpesaAccountResolver::class)->coverage((int) auth()->id());
            // Owners' labels are shown to tenants on "Paying to"; the admin's platform accounts are
            // picked by the separate rent / marketplace / SMS account settings, so the label is internal.
            $data['mpesaLabelForTenants'] = (int) auth()->user()->role === USER_ROLE_OWNER;
            // Self-heal: guarantee the locked KES = 1.00 row exists so the shilling-only gateway
            // always carries its fixed rate (covers owners who activated M-Pesa before the lock).
            GatewayCurrency::firstOrCreate(
                ['gateway_id' => $id, 'owner_user_id' => auth()->id(), 'currency' => 'KES'],
                ['conversion_rate' => 1],
            );
        }
        $data['image'] = $data['gateway']->icon;
        $currencies = GatewayCurrency::where('owner_user_id', auth()->id())->where('gateway_id', $id)->get();
        foreach ($currencies as $currency) {
            $currency->symbol;
        }
        $data['currencies'] = $currencies;
        return $this->success($data);
    }

    public function banks()
    {
        return Bank::where('owner_user_id', auth()->id())->get();
    }

    public function mpesaAccounts()
    {
        return MpesaAccount::with('properties:id')->where('owner_user_id', auth()->id())->get()
            ->map(function (MpesaAccount $a) {
                $a->setAttribute('property_ids', $a->properties->pluck('id')->values());
                return $a->makeHidden('properties');
            });
    }

    /**
     * Normalise the settings repeater (parallel arrays) into one row per account. Property IDs are
     * kept only when they belong to this owner, so a tampered form can't link someone else's property.
     *
     * @return array<int, array{id:mixed, account_type:string, label:?string, applies_to_all:bool, property_ids:array<int,int>, status:mixed, paybill:?string, account_name:?string, till_number:?string, display:string}>
     */
    private function mpesaRowsFromRequest($request, int $ownerUserId): array
    {
        $in = $request->mpesaAccount ?? [];
        if (! isset($in['account_type']) || ! is_array($in['account_type'])) {
            return [];
        }
        $owned = \App\Models\Property::where('owner_user_id', $ownerUserId)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $rows = [];
        foreach (array_values($in['account_type']) as $i => $accountType) {
            $isPaybill = $accountType === 'PAYBILL';
            $isTill    = $accountType === 'TILLNUMBER';
            $label     = mb_substr(trim((string) ($in['label'][$i] ?? '')), 0, 40);
            $specific  = ($in['use_for'][$i] ?? 'all') === 'specific';
            $ids       = array_values(array_unique(array_intersect(
                array_map('intval', array_filter(explode(',', (string) ($in['property_ids'][$i] ?? '')))),
                $owned
            )));

            $row = [
                'id'             => $in['id'][$i] ?? null,
                'account_type'   => $accountType,
                'label'          => $label !== '' ? $label : null,
                'applies_to_all' => ! $specific,
                'property_ids'   => $specific ? $ids : [],
                'status'         => $in['status'][$i] ?? ACTIVE,
                'paybill'        => $isPaybill ? ($in['paybill_number'][$i] ?? null) : null,
                'account_name'   => $isPaybill ? ($in['account_name'][$i] ?? null) : null,
                'till_number'    => $isTill ? ($in['till_number'][$i] ?? null) : null,
            ];
            $row['display'] = (new MpesaAccount($row))->payingToLabel();

            if ($specific && empty($ids)) {
                throw new Exception(__('Pick at least one property for :acc, or set it to All properties.', ['acc' => $row['display']]));
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public function store($request)
    {
        DB::beginTransaction();
        try {
            $ownerUserId = auth()->id();
            $id = $request->get('id', '');
            if ($id != '') {
                $gateway = Gateway::where('owner_user_id', $ownerUserId)->findOrFail($request->id);
            } else {
                $gateway = new Gateway();
            }
            if ($gateway->slug == 'bank') {
                $bankIds = [];
                if (isset($request->bank['name']) && is_array($request->bank['name'])) {
                    for ($i = 0; $i < count($request->bank['name']); $i++) {
                        $bank = Bank::updateOrCreate([
                            'id' => $request->bank['id'][$i],
                            'owner_user_id' => $ownerUserId
                        ], [
                            'gateway_id' => $gateway->id,
                            'owner_user_id' => $ownerUserId,
                            'gateway_id' => $gateway->id,
                            'name' => $request->bank['name'][$i],
                            'details' => $request->bank['details'][$i],
                            'status' => $request->bank['status'][$i],

                        ]);
                        array_push($bankIds, $bank->id);
                    }
                }
                Bank::where('owner_user_id', $ownerUserId)->whereNotIn('id', $bankIds)->delete();
            }elseif ($gateway->slug == 'mpesa') {
                $rows = $this->mpesaRowsFromRequest($request, $ownerUserId);

                // Keep checkout picker-free: no two ACTIVE accounts may serve the same property.
                $ownedNames = \App\Models\Property::where('owner_user_id', $ownerUserId)->pluck('name', 'id')->all();
                $activeRows = array_map(fn ($r) => [
                    'all' => $r['applies_to_all'], 'property_ids' => $r['property_ids'], 'name' => $r['display'],
                ], array_values(array_filter($rows, fn ($r) => (int) $r['status'] === ACTIVE)));
                // Owners only: the admin's platform accounts (rent, marketplace, …) are picked by
                // explicit settings keys, not by property, so several may be active at once.
                $isOwner = (int) auth()->user()->role === USER_ROLE_OWNER;
                if ($isOwner && $error = MpesaAccountResolver::overlapError($activeRows, $ownedNames)) {
                    throw new Exception($error);
                }

                $mpesaAccountIds = [];
                foreach ($rows as $r) {
                    $mpesaAccount = MpesaAccount::updateOrCreate(
                        [
                            'id' => $r['id'],
                            'owner_user_id' => $ownerUserId
                        ],
                        [
                            'gateway_id' => $gateway->id,
                            'owner_user_id' => $ownerUserId,
                            'account_type' => $r['account_type'],
                            'label' => $r['label'],
                            'applies_to_all' => $r['applies_to_all'],
                            'status' => $r['status'],
                            'paybill' => $r['paybill'],
                            'account_name' => $r['account_name'],
                            'till_number' => $r['till_number'],
                        ]
                    );
                    $mpesaAccount->properties()->sync(
                        $r['applies_to_all'] ? [] : array_fill_keys($r['property_ids'], ['owner_user_id' => $ownerUserId])
                    );
                    $mpesaAccountIds[] = $mpesaAccount->id;
                }

                // Delete removed MpesaAccount records (and their property links)
                $removed = MpesaAccount::where('owner_user_id', $ownerUserId)->whereNotIn('id', $mpesaAccountIds)->pluck('id');
                if ($removed->isNotEmpty()) {
                    DB::table('mpesa_account_property')->whereIn('mpesa_account_id', $removed)->delete();
                    MpesaAccount::whereIn('id', $removed)->delete();
                }
            } else {
                $gateway->url = $request->url;
                $gateway->key = $request->key;
                $gateway->secret = $request->secret;
            }
            $gateway->mode = $request->mode;
            $gateway->status = $request->status;
            $gateway->owner_user_id = $ownerUserId;
            $gateway->save();

            // M-Pesa settles in Kenyan Shillings only, so its conversion is LOCKED at KES = 1.00 and
            // enforced server-side — never taken from the request. This can't be an owner setting: a
            // mistyped rate would silently scale every rent/credit amount. We overwrite whatever was
            // posted with the single fixed currency, and the owner-facing form shows it read-only.
            if ($gateway->slug == 'mpesa') {
                $locked = GatewayCurrency::updateOrCreate(
                    ['gateway_id' => $gateway->id, 'owner_user_id' => $ownerUserId, 'currency' => 'KES'],
                    ['conversion_rate' => 1],
                );
                GatewayCurrency::where('owner_user_id', $ownerUserId)
                    ->where('gateway_id', $gateway->id)
                    ->where('id', '!=', $locked->id)
                    ->delete();

                DB::commit();
                $message = $request->id ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY);
                // Saved, but say so if a property is left with no account (tenants there can't pay by M-Pesa).
                $uncovered = app(MpesaAccountResolver::class)->coverage($ownerUserId)['uncovered'];
                if ($gateway->status == ACTIVE && $uncovered->isNotEmpty()) {
                    $message .= ' ' . __('Note: no active M-Pesa account covers :list, so tenants there can\'t pay by M-Pesa.', [
                        'list' => $uncovered->implode(', '),
                    ]);
                }
                return $this->success([], $message);
            }

            if (is_null($request->currency)) {
                throw new Exception('Please Add one currency at least');
            }
            $gatewayCurrencyIds = [];
            foreach ($request->currency as $key => $currency) {
                $gatewayCurrency =   GatewayCurrency::updateOrCreate([
                    'id' => $request->currency_id[$key],
                    'owner_user_id' => $ownerUserId
                ], [
                    'gateway_id' => $gateway->id,
                    'owner_user_id' => $ownerUserId,
                    'currency' => $currency,
                    'conversion_rate' => $request->conversion_rate[$key],
                ]);
                array_push($gatewayCurrencyIds, $gatewayCurrency->id);
            }
            GatewayCurrency::where('owner_user_id', $ownerUserId)->whereNotIn('id', $gatewayCurrencyIds)->where('gateway_id', $gateway->id)->delete();

            DB::commit();
            $message = $request->id ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY);
            return $this->success([], $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    /**
     * One-shot inline M-Pesa activation from the dashboard checklist: ensure the owner's M-Pesa
     * gateway exists and is ACTIVE, store the single Till/Paybill as an ACTIVE account, and lock the
     * KES = 1.00 currency. Additive and idempotent — it never deletes the owner's other accounts
     * (unlike the full settings form), so an owner who later adds more in Settings keeps them.
     *
     * @param  array{account_type:string,till_number?:?string,paybill_number?:?string,account_name?:?string}  $data
     */
    public function quickMpesaSetup(array $data)
    {
        DB::beginTransaction();
        try {
            $ownerUserId = auth()->id();

            // Ensure the M-Pesa gateway row exists (owners are seeded one at signup; firstOrCreate
            // self-heals a bare/legacy account) and flip it ACTIVE so rent can actually be collected.
            $gateway = Gateway::firstOrCreate(
                ['owner_user_id' => $ownerUserId, 'slug' => 'mpesa'],
                ['title' => 'Mpesa', 'mode' => GATEWAY_MODE_LIVE, 'image' => 'assets/images/gateway-icon/mpesa.jpg']
            );
            $gateway->status = ACTIVE;
            if (empty($gateway->mode)) {
                $gateway->mode = GATEWAY_MODE_LIVE;
            }
            $gateway->save();

            $accountType = $data['account_type'];
            $paybill     = $accountType === 'PAYBILL' ? ($data['paybill_number'] ?? null) : null;
            $accountName = $accountType === 'PAYBILL' ? ($data['account_name'] ?? null) : null;
            $tillNumber  = $accountType === 'TILLNUMBER' ? ($data['till_number'] ?? null) : null;

            // The quick form makes an "All properties" account. If the owner ALREADY has an active one,
            // refuse and send them to Settings — a quick form must never silently change where rent is
            // paid (it used to overwrite the existing same-type row's number, live payout included).
            $activeAll = MpesaAccount::where('owner_user_id', $ownerUserId)->where('status', ACTIVE)
                ->where('applies_to_all', true)->first();
            if ($activeAll) {
                DB::rollBack();
                return $this->error([], __('You already get paid to :acc for all properties. To change it or add another account, open Settings → Gateway → M-Pesa.', [
                    'acc' => $activeAll->payingToLabel(),
                ]));
            }

            // Re-running after a half-finished setup re-uses an INACTIVE All-properties row of the same
            // type (no duplicates); an account scoped to specific properties is never touched. Saved
            // ACTIVE so the checklist's "get paid" step ticks immediately.
            $row = MpesaAccount::where('owner_user_id', $ownerUserId)->where('account_type', $accountType)
                ->where('applies_to_all', true)->first() ?? new MpesaAccount(['owner_user_id' => $ownerUserId, 'account_type' => $accountType]);
            $row->forceFill([
                'owner_user_id'  => $ownerUserId,
                'account_type'   => $accountType,
                'applies_to_all' => true,
                'gateway_id'     => $gateway->id,
                'status'         => ACTIVE,
                'paybill'        => $paybill,
                'account_name'   => $accountName,
                'till_number'    => $tillNumber,
            ])->save();

            // M-Pesa moves Kenyan Shillings only — lock the conversion at 1:1, never owner-set.
            GatewayCurrency::updateOrCreate(
                ['gateway_id' => $gateway->id, 'owner_user_id' => $ownerUserId, 'currency' => 'KES'],
                ['conversion_rate' => 1],
            );

            DB::commit();

            return $this->success([], __('You\'re set up to get paid on M-Pesa.'));
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('quickMpesaSetup failed: ' . $e->getMessage());

            return $this->error([], __('Could not save your M-Pesa details. Please try again.'));
        }
    }

    public function getCurrencyByGatewayId($id)
    {
        $currencies = GatewayCurrency::where('gateway_id', $id)->get();
        foreach ($currencies as $currency) {
            $currency->symbol =  $currency->symbol;
        }
        return $currencies;
    }
}
