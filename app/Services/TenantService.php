<?php

namespace App\Services;

use App\Models\EmailTemplate;
use App\Models\FileManager;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantDetails;
use App\Models\User;
use App\Jobs\SendTenantCredentialsJob;
use App\Services\SmsMail\MailService;
use App\Services\Sms\SmsCreditsService;
use Illuminate\Support\Str;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class TenantService
{
    use ResponseTrait;

    public function getAll()
    {
        $data = Tenant::query()
            ->leftJoin('users', 'tenants.user_id', '=', 'users.id')
            ->leftJoin('properties', 'tenants.property_id', '=', 'properties.id')
            ->leftJoin('property_units', 'tenants.unit_id', '=', 'property_units.id')
            ->leftJoin(DB::raw('(select tenant_id, SUM(amount) as due from invoices where status = 0 AND deleted_at IS NULL group By tenant_id) as inv'), ['inv.tenant_id' => 'tenants.id'])
            ->leftJoin(DB::raw('(select tenant_id, MAX(updated_at) as last_payment from invoices where status = 1 AND deleted_at IS NULL group By tenant_id) as inv_last'), ['inv_last.tenant_id' => 'tenants.id'])
            ->select(['tenants.*', 'inv.due', 'inv_last.last_payment', 'users.first_name', 'users.last_name', 'users.status as userStatus', 'users.contact_number', 'users.email', 'property_units.unit_name', 'properties.name as property_name'])
            ->where('tenants.owner_user_id', auth()->id())
            ->orderBy('properties.name', 'asc')  // Sort by property name first
            ->orderByRaw("REGEXP_REPLACE(property_units.unit_name, '[0-9]', '') ASC, CAST(REGEXP_REPLACE(property_units.unit_name, '[^0-9]', '') AS UNSIGNED) ASC")
            ->get();
            return $data?->makeHidden(['created_at', 'updated_at', 'deleted_at']);
    }


    public function getActiveAll(Request $request = null)
    {
        $query = Tenant::query()
            ->leftJoin('users', 'tenants.user_id', '=', 'users.id')
            ->leftJoin('properties', 'tenants.property_id', '=', 'properties.id')
            ->leftJoin('property_units', 'tenants.unit_id', '=', 'property_units.id')
            ->leftJoin(DB::raw('(select tenant_id, SUM(amount) as due from invoices where status = 0 AND deleted_at IS NULL group By tenant_id) as inv'), ['inv.tenant_id' => 'tenants.id'])
            ->leftJoin(DB::raw('(select tenant_id, MAX(updated_at) as last_payment from invoices where status = 1 AND deleted_at IS NULL group By tenant_id) as inv_last'), ['inv_last.tenant_id' => 'tenants.id'])
            ->select(['tenants.*', 'inv.due', 'inv_last.last_payment', 'users.first_name', 'users.last_name', 'users.status as userStatus', 'users.contact_number', 'users.email', 'users.must_change_password', 'users.last_login_at', 'property_units.unit_name', 'properties.name as property_name'])
            ->where('tenants.owner_user_id', auth()->id())
            ->where('tenants.status', TENANT_STATUS_ACTIVE);

        if ($request) {
            if ($request->filled('search')) {
                $term = $request->search;
                $query->where(function ($q) use ($term) {
                    $q->where('users.first_name', 'like', "%$term%")
                    ->orWhere('users.last_name', 'like', "%$term%")
                    ->orWhere('users.email', 'like', "%$term%")
                    ->orWhere('properties.name', 'like', "%$term%")
                    ->orWhere('property_units.unit_name', 'like', "%$term%");
                });
            }
            if ($request->filled('property_id') && $request->property_id != '0') {
                $query->where('tenants.property_id', $request->property_id);
            }
            if ($request->filled('unit_id') && $request->unit_id != '0') {
                $query->where('tenants.unit_id', $request->unit_id);
            }
        }

        return $query
            ->orderBy('properties.name', 'asc')
            ->orderByRaw("REGEXP_REPLACE(property_units.unit_name, '[0-9]', '') ASC, CAST(REGEXP_REPLACE(property_units.unit_name, '[^0-9]', '') AS UNSIGNED) ASC")
            ->paginate(50);
    }

    public function getAllData()
    {
        $tenants = Tenant::query()
            ->leftJoin('users', 'tenants.user_id', '=', 'users.id')
            ->leftJoin('properties', 'tenants.property_id', '=', 'properties.id')
            ->leftJoin('property_units', 'tenants.unit_id', '=', 'property_units.id')
            ->leftJoin(DB::raw('(select tenant_id, SUM(amount) as due from invoices where status = 0 AND deleted_at IS NULL group By tenant_id) as inv'), ['inv.tenant_id' => 'tenants.id'])
            ->leftJoin(DB::raw('(select tenant_id, MAX(updated_at) as last_payment from invoices where status = 1 AND deleted_at IS NULL group By tenant_id) as inv_last'), ['inv_last.tenant_id' => 'tenants.id'])
            ->select(['tenants.*', 'inv.due', 'inv_last.last_payment', 'users.first_name', 'users.last_name', 'users.status as userStatus', 'users.contact_number', 'users.email', 'property_units.unit_name', 'properties.name as property_name'])
            ->where('tenants.owner_user_id', auth()->id());

        return datatables($tenants)
            ->addIndexColumn()
            ->addColumn('name', function ($tenant) {
                return '<div class="tenants-tbl-info-object d-flex align-items-center">
                        <div class="flex-shrink-0">
                            <img src="' . $tenant->image . '"
                            class="rounded-circle avatar-md tbl-user-image"
                            alt="">
                        </div>
                        <div class="flex-grow-1 ms-3">
                            <h6>' . $tenant->first_name . ' ' . $tenant->last_name . '</h6>
                            <p class="font-13">' . $tenant->email . '</p>
                        </div>
                    </div>';
            })
            ->addColumn('property', function ($tenant) {
                return $tenant->property_name;
            })
            ->addColumn('contact', function ($tenant) {
                return $tenant->contact_number;
            })
            ->addColumn('last_payment', function ($tenant) {
                return $tenant->last_payment ? date('Y-m-d', strtotime($tenant->last_payment)) : 'N/A';
            })
            ->addColumn('due', function ($tenant) {
                return currencyPrice($tenant->due);
            })
            ->addColumn('general_rent', function ($tenant) {
                return currencyPrice($tenant->general_rent);
            })
            ->addColumn('unit', function ($tenant) {
                return $tenant->unit_name;
            })
            ->addColumn('status', function ($tenant) {
                $html = '';
                if ($tenant->userStatus == USER_STATUS_DELETED) {
                    $html = ' <div class="status-btn status-btn-orange font-13 radius-4">' . __('Deleted') . '</div>';
                } else {
                    if ($tenant->status == TENANT_STATUS_ACTIVE) {
                        $html = ' <div class="status-btn status-btn-green font-13 radius-4">' . __('Active') . '</div>';
                    } elseif ($tenant->status == TENANT_STATUS_INACTIVE) {
                        $html = ' <div class="status-btn status-btn-orange font-13 radius-4">' . __('Inactive') . '</div>';
                    } elseif ($tenant->status == TENANT_STATUS_DRAFT) {
                        $html = ' <div class="status-btn status-btn-blue font-13 radius-4">' . __('Draft') . '</div>';
                    } elseif ($tenant->status == TENANT_STATUS_CLOSE) {
                        $html = ' <div class="status-btn status-btn-red font-13 radius-4">' . __('Closed') . '</div>';
                    }
                }
                return $html;
            })
            ->addColumn('action', function ($tenant) {
                return '<div class="tbl-action-btns d-inline-flex">
                        <a href="' . route('owner.tenant.details', [$tenant->id, 'tab' => 'profile']) . '" class="p-1 tbl-action-btn" title="' . __('Edit') . '"><span class="iconify" data-icon="carbon:view-filled"></span></a>
                    </div>';
            })
            ->rawColumns(['name', 'property', 'status', 'action'])
            ->make(true);
    }

    public function getAllHistoryData()
    {
        $tenants = Tenant::query()
            ->leftJoin('users', 'tenants.user_id', '=', 'users.id')
            ->leftJoin('properties', 'tenants.property_id', '=', 'properties.id')
            ->leftJoin('property_units', 'tenants.unit_id', '=', 'property_units.id')
            ->select(['tenants.*', 'users.first_name', 'users.last_name', 'users.status as userStatus', 'users.contact_number', 'users.email', 'property_units.unit_name', 'properties.name as property_name'])
            ->where('tenants.owner_user_id', auth()->id());
    
        return datatables($tenants)
            ->addIndexColumn()
            ->addColumn('name', function ($tenant) {
                return '
                    <div style="display:flex;align-items:center;gap:12px;">
                        <img src="' . e($tenant->image) . '"
                            alt=""
                            style="width:36px;height:36px;border-radius:8px;border:2px solid #e0eaf5;object-fit:cover;flex-shrink:0;">
                        <div>
                            <div style="font-size:14px;font-weight:600;color:#185FA5;line-height:1.3;">
                                ' . e($tenant->first_name) . ' ' . e($tenant->last_name) . '
                            </div>
                            <div style="font-size:12px;color:#6b7280;margin-top:1px;">
                                ' . e($tenant->email) . '
                            </div>
                        </div>
                    </div>';
            })
            ->addColumn('property', function ($tenant) {
                return '<span style="font-size:13px;color:#374151;">' . e($tenant->property_name) . '</span>';
            })
            ->addColumn('unit', function ($tenant) {
                return '<span style="font-size:13px;color:#374151;">' . e($tenant->unit_name) . '</span>';
            })
            ->addColumn('status', function ($tenant) {
                if ($tenant->userStatus == USER_STATUS_DELETED) {
                    return '<span style="display:inline-flex;align-items:center;font-size:11px;font-weight:500;padding:3px 9px;border-radius:99px;background:#F3F4F6;color:#6b7280;border:0.5px solid #e5e7eb;white-space:nowrap;">'
                        . __('Deleted') . '</span>';
                }
    
                switch ($tenant->status) {
                    case TENANT_STATUS_ACTIVE:
                        return '<span style="display:inline-flex;align-items:center;font-size:11px;font-weight:500;padding:3px 9px;border-radius:99px;background:#E1F5EE;color:#0F6E56;white-space:nowrap;">'
                            . __('Active') . '</span>';
    
                    case TENANT_STATUS_INACTIVE:
                        return '<span style="display:inline-flex;align-items:center;font-size:11px;font-weight:500;padding:3px 9px;border-radius:99px;background:#FAEEDA;color:#854F0B;border:0.5px solid #F5D9A8;white-space:nowrap;">'
                            . __('Inactive') . '</span>';
    
                    case TENANT_STATUS_DRAFT:
                        return '<span style="display:inline-flex;align-items:center;font-size:11px;font-weight:500;padding:3px 9px;border-radius:99px;background:#E6F1FB;color:#0C447C;border:0.5px solid #B5D4F4;white-space:nowrap;">'
                            . __('Draft') . '</span>';
    
                    case TENANT_STATUS_CLOSE:
                        return '<span style="display:inline-flex;align-items:center;font-size:11px;font-weight:500;padding:3px 9px;border-radius:99px;background:#FAECE7;color:#993C1D;white-space:nowrap;">'
                            . __('Closed') . '</span>';
    
                    default:
                        return '—';
                }
            })
            ->addColumn('action', function ($tenant) {
                return '
                    <a class="th-view-btn" href="' . route('owner.tenant.details', [$tenant->id, 'tab' => 'profile']) . '"
                        title="' . __('View') . '"
                        style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:7px;background:#f0f4fa;color:#185FA5;border:0.5px solid #e5e7eb;transition:all .13s;text-decoration:none;"
                        onmouseover="this.style.background=\'#185FA5\';this.style.color=\'#fff\';"
                        onmouseout="this.style.background=\'#f0f4fa\';this.style.color=\'#185FA5\';">
                        <span class="iconify" data-icon="carbon:view-filled" style="font-size:13px;"></span>
                    </a>';
            })
            ->rawColumns(['name', 'property', 'unit', 'status', 'action'])
            ->make(true);
    }

    public function getById($id)
    {
        $data = Tenant::where('owner_user_id', auth()->id())->findOrFail($id);
        return $data?->makeHidden(['created_at', 'updated_at', 'deleted_at']);
    }

    public function getDetailsById($id)
    {
        if (auth()->user()->role == USER_ROLE_OWNER) {
            $userId = auth()->id();
        } else {
            $userId = auth()->user()->owner_user_id;
        }
        $data = Tenant::query()
            ->leftJoin('users', 'tenants.user_id', '=', 'users.id')
            ->leftJoin('tenant_details', 'tenants.id', '=', 'tenant_details.tenant_id')
            ->leftJoin('properties', 'tenants.property_id', '=', 'properties.id')
            ->leftJoin('property_details', 'properties.id', '=', 'property_details.property_id')
            ->leftJoin('property_units', 'tenants.unit_id', '=', 'property_units.id')
            ->select(['tenants.*', 'users.first_name', 'users.last_name', 'users.contact_number', 'users.email', 'property_units.unit_name', 'properties.name as property_name', 'property_details.address as property_address', 'tenant_details.previous_address', 'tenant_details.previous_country_id', 'tenant_details.previous_state_id', 'tenant_details.previous_city_id', 'tenant_details.previous_zip_code', 'tenant_details.permanent_address', 'tenant_details.permanent_country_id', 'tenant_details.permanent_state_id', 'tenant_details.permanent_city_id', 'tenant_details.permanent_zip_code'])
            ->where('tenants.owner_user_id', $userId)
            ->where('tenants.id', $id)
            ->firstOrFail();
        return $data?->makeHidden(['created_at', 'updated_at', 'deleted_at']);
    }

    public function closingStatusHistory($id)
    {
        return Tenant::query()->where('owner_user_id', auth()->id())->where('status', TENANT_STATUS_CLOSE)->findOrFail($id);
    }

    public function getPaymentByTenantId($id)
    {
        $data = Invoice::query()
            ->join('tenants', 'invoices.property_unit_id', '=', 'tenants.unit_id')
            ->select('invoices.*')
            ->where('tenants.owner_user_id', auth()->id())
            ->where('tenants.id', $id)
            ->get();
        return $data?->makeHidden(['created_at', 'updated_at', 'deleted_at']);
    }

    public function payment($id)
    {
        $invoices = Invoice::query()
            ->leftJoin('properties', 'invoices.property_id', '=', 'properties.id')
            ->leftJoin('property_units', 'invoices.property_unit_id', '=', 'property_units.id')
            ->select('invoices.*', 'property_units.unit_name', 'properties.name as property_name')
            ->where('invoices.owner_user_id', auth()->id())
            ->where('invoices.tenant_id', $id);

        return datatables($invoices)
            ->addIndexColumn()
            ->addColumn('created_at', function ($invoice) {
                return $invoice->created_at->format('Y-m-d h:m');
            })
            ->addColumn('invoice', function ($invoice) {
                return $invoice->created_at->format('Y') . $invoice->id;
            })
            ->addColumn('amount', function ($invoice) {
                return $invoice->amount ?? 0;
            })
            ->addColumn('status', function ($invoice) {
                // Match the Billing Center badge styling (ow-badge) for consistency; keep the
                // inline "change status" action for anything not yet paid.
                $btn = '<button type="button" class="p-1 tbl-action-btn payStatus" data-detailsurl="'
                     . route('owner.invoice.details', $invoice->id)
                     . '" title="' . __('Payment Status Change') . '"><span class="iconify" data-icon="ic:outline-payments"></span></button>';

                if ($invoice->status == INVOICE_STATUS_PAID) {
                    return '<span class="ow-badge ow-badge--paid">' . __('Paid') . '</span>';
                }
                if (invoiceIsOverdue($invoice)) {
                    return '<div class="d-flex justify-content-start align-items-center gap-1"><span class="ow-badge ow-badge--overdue">' . __('Overdue') . '</span>' . $btn . '</div>';
                }
                return '<div class="d-flex justify-content-start align-items-center gap-1"><span class="ow-badge ow-badge--pending">' . __('Unpaid') . '</span>' . $btn . '</div>';
            })
            ->rawColumns(['amount', 'created_at', 'status', 'invoice'])
            // Tint rows by status (matches the Billing Center) so paid/overdue read at a glance.
            ->setRowClass(function ($invoice) {
                $isOverdue = invoiceIsOverdue($invoice);
                if ($isOverdue) return 'ow-row--overdue';
                if ($invoice->status == INVOICE_STATUS_PAID) return 'ow-row--paid';
                return '';
            })
            ->make(true);
    }

    public function paymentDue($id)
    {
        return Invoice::query()
            ->select('invoices.*')
            ->join('tenants', 'invoices.property_unit_id', '=', 'tenants.unit_id')
            ->whereNot('invoices.status', INVOICE_STATUS_PAID)
            ->where('tenants.owner_user_id', auth()->id())
            ->where('tenants.id', $id)
            ->get();
    }

    public function documentDestroy($id)
    {
        $document = FileManager::where('origin_type', 'App\Models\Tenant')->where('id', $id)->first();
        $tenantExists = Tenant::where('id', $document->origin_id)->where('owner_user_id', auth()->id())->exists();
        if (!is_null($document) && $tenantExists) {
            $document->delete();
        } else {
            $message = __("Document not found");
            return $this->error([], $message);
        }
        return $this->success([], __(DELETED_SUCCESSFULLY));
    }

    public function step1(Request $request)
    {
        DB::beginTransaction();
        try {
            $id = $request->get('id', '');
            $isRelink = false; // true when a fresh add reconnects the owner's own returning tenant
            if ($id != '') {
                $tenant = Tenant::where('owner_user_id', auth()->id())->findOrFail($request->id);
                $user = User::where('owner_user_id', auth()->id())->findOrFail($tenant->user_id);
                $details = TenantDetails::firstOrNew(['tenant_id' => $tenant->id]);
            } else {
                if (!getOwnerLimit(RULES_TENANT) > 0) {
                    throw new Exception(__('Your Tenant Limit is Finished. Choose or Renew Package Plan'));
                }
                // Detect-and-link (Phase 1): the entered email/phone may already belong to a person.
                // Reconnect the owner's OWN returning tenant (closed/soft-deleted) rather than blocking;
                // block anything that belongs elsewhere (cross-owner claim-with-consent is Phase 2).
                [$relinkUser, $identityError, $askUser] = $this->resolveTenantIdentity($request->email, $request->contact_number);
                if ($identityError) {
                    DB::rollBack();
                    return $this->error([], $identityError);
                }
                if ($askUser) {
                    // Someone else's account (a Tenant Helper, or another landlord's moved-out tenant): nothing
                    // is created on it and nothing about it is shown. The owner finishes the whole setup (unit,
                    // rent, documents, first invoice), all held on the request; Save sends the holder a
                    // "confirm it's you" link on their OWN email and phone, and their yes makes the tenancy
                    // active (AccountClaimService::holdForOwnerAdd → finishHold → accept).
                    DB::rollBack();
                    $claim = app(\App\Services\AccountClaimService::class)->holdForOwnerAdd((int) auth()->id(), $askUser,
                        $request->only([
                            'first_name', 'last_name', 'job', 'age', 'family_member',
                            'permanent_country_id', 'permanent_state_id', 'permanent_city_id', 'permanent_address', 'permanent_zip_code',
                            'previous_country_id', 'previous_state_id', 'previous_city_id', 'previous_address', 'previous_zip_code',
                        ]), $request->filled('claim_id') ? (int) $request->claim_id : null);
                    return $this->success([
                        'id'         => '',
                        'claim_id'   => $claim->id,
                        'claim_name' => $claim->typedName(),
                        'step'       => 'nextStep1',
                    ], __('This person already has a Centresidence account. Finish the setup and we’ll ask them to confirm; they become your tenant the moment they accept.'));
                }
                // The owner went back and typed someone without an account: an earlier held request is void.
                if ($request->filled('claim_id')) {
                    $old = \App\Models\AccountClaim::pending()->where('owner_user_id', auth()->id())
                        ->where('kind', \App\Models\AccountClaim::KIND_OWNER_ADD)->find((int) $request->claim_id);
                    if ($old) {
                        app(\App\Services\AccountClaimService::class)->cancel($old);
                    }
                }
                if ($relinkUser) {
                    if ($relinkUser->trashed()) {
                        $relinkUser->restore();
                    }
                    $user = $relinkUser;   // reuse the existing account; a NEW tenancy is created below
                    $isRelink = true;
                } else {
                    $user = new User();
                }
                $tenant = new Tenant();
                $details = new TenantDetails();
            }

            // User. The account is the person's; the tenancy is what comes and goes (2026-12-28). A reconnected
            // account, or one that joined with consent or has any other tenancy, keeps its OWN name, email, phone
            // and password: never the owner's to change. (The phone is where "resend login details" texts a new
            // password, so an owner editing it could take the account.) Reconnecting simply ignores what was typed.
            $selfManaged = $id != '' && app(\App\Services\AccountClaimService::class)->isPersonsOwnAccount((int) $user->id, (int) auth()->id(), (int) $tenant->id);
            // Reconnecting an account this owner made that was never used: it's the owner's typing, so what they
            // type now corrects it (user 2026-12-28). Any used account is kept exactly as it is.
            $correctable = $isRelink && app(\App\Services\AccountClaimService::class)->isNeverUsedAccountOf((int) $user->id, (int) auth()->id());
            if ($isRelink && ! $correctable) {
                // Keep the account exactly as it is.
            } elseif ($selfManaged) {
                $changed = trim((string) $request->first_name) !== trim((string) $user->first_name)
                    || trim((string) $request->last_name) !== trim((string) $user->last_name)
                    || strcasecmp(trim((string) $request->email), trim((string) $user->email)) !== 0
                    || (! \App\Support\PhoneNumber::sameLine($request->contact_number, $user->contact_number)
                        && trim((string) $request->contact_number) !== trim((string) $user->contact_number));
                if ($changed) {
                    throw new Exception(__(':name manages their own name, email and phone number. Ask them to update these in their profile.', ['name' => $user->first_name]));
                }
                if ($request->password) {
                    throw new Exception(__(':name manages their own login. They can reset their password from the sign-in page.', ['name' => $user->first_name]));
                }
            } else {
                $user->first_name = $request->first_name;
                $user->last_name = $request->last_name;
                $user->email = $request->email;
                $user->contact_number = $request->contact_number;
            }

            // New tenants get a SYSTEM-generated password and must set their own on first login.
            // The plaintext is captured here (the only moment we hold it) so we can send it, then
            // it's never recoverable again. An owner-supplied reset on edit also forces a change.
            $plainPassword = null;
            // A corrected never-used account gets a fresh login too: the first one went to the details being corrected.
            if ($id == '' && (! $isRelink || $correctable)) {
                // Brand-new account: system password, sent + forced-changed on first login. A relink
                // reuses an existing account, so we keep their current login (owner can "resend
                // login details" if the returning tenant forgot it) — never silently reset it.
                $plainPassword = Str::random(10);
                $user->password = Hash::make($plainPassword);
                $user->must_change_password = 1;
            } elseif ($request->password) {
                $plainPassword = $request->password;
                $user->password = Hash::make($request->password);
                $user->must_change_password = 1;
            }
            $user->role = USER_ROLE_TENANT;
            $user->status = ACTIVE;
            $user->owner_user_id = auth()->id();
            $user->save();

            // Tenant
            $tenant->user_id = $user->id;
            $tenant->owner_user_id = auth()->id();
            $tenant->job = $request->job;
            $tenant->age = $request->age;
            $tenant->family_member = $request->family_member;
            // Only a BRAND-NEW tenancy starts as a draft. step1 also runs on edit, so setting this
            // unconditionally used to revert a live ACTIVE tenant to DRAFT the moment their info was
            // edited — making them vanish from "All Tenants" (they kept their unit, invoices, and
            // login, so it looked like data loss). Editing must never downgrade an existing status.
            if ($id == '') {
                $tenant->status = TENANT_STATUS_DRAFT;
            }
            $tenant->save();

            // Detail
            $details->tenant_id = $tenant->id;
            $details->permanent_country_id = $request->permanent_country_id;
            $details->permanent_state_id = $request->permanent_state_id;
            $details->permanent_city_id = $request->permanent_city_id;
            $details->permanent_address = $request->permanent_address;
            $details->permanent_zip_code = $request->permanent_zip_code;
            $details->previous_country_id = $request->previous_country_id;
            $details->previous_state_id = $request->previous_state_id;
            $details->previous_city_id = $request->previous_city_id;
            $details->previous_address = $request->previous_address;
            $details->previous_zip_code = $request->previous_zip_code;
            $details->save();

            /*File Manager Call upload for Thumbnail Image*/
            if ($request->image) {
                $new_file = FileManager::where('origin_type', 'App\Models\Tenant')->where('id', $tenant->image_id)->first();
                if ($new_file) {
                    $new_file->removeFile();
                    $upload = $new_file->updateUpload($new_file->id, 'Tenant', $request->image);
                } else {
                    $new_file = new FileManager();
                    $upload = $new_file->upload('Tenant', $request->image);
                }

                if ($upload['status']) {
                    $tenant->image_id = $upload['file']->id;
                    $tenant->save();

                    $upload['file']->origin_type = "App\Models\Tenant";
                    $upload['file']->save();
                } else {
                    throw new Exception($upload['message']);
                }
            }
            /*End*/

            DB::commit();
            session(['tenant_id' => $tenant->id]);

            // Deliver login credentials over email + SMS. This is the tenant's only way in, so it
            // is NOT gated behind the global send_email_status toggle — a password they can't
            // receive is a locked-out tenant. Fires only on first creation (when we hold the
            // plaintext) and only when they actually have a channel to reach.
            if ($id == '' && $plainPassword && ($user->email || $user->contact_number)) {
                SendTenantCredentialsJob::dispatch($user->id, $plainPassword, 'both');
                SmsCreditsService::warnIfExhausted(auth()->id(), ! empty($user->contact_number));
            }
            // DEV ONLY: keep the generated password in the session so the owner can copy it from
            // the tenant's profile to test the login flow. Never stored in the DB; never in prod.
            if ($id == '' && $plainPassword && config('app.debug')) {
                session()->put('dev_pw_' . $tenant->id, $plainPassword);
            }
            $data = $tenant;
            $data->step = 'nextStep1';
            if ($isRelink && ! $correctable) {
                // The wizard shows the account's own details (what was typed is not used).
                $data->account = $user->only(['first_name', 'last_name', 'email', 'contact_number']);
            }
            $message = $isRelink
                ? ($correctable
                    ? __(':name already had an account you made, never used: reconnected it with the details you typed.', ['name' => $user->first_name])
                    : __(':name already had an account — reconnected it and started a new tenancy. Their own name, email, phone and login are kept, and their history carries over.', ['name' => $user->first_name]))
                : ($request->id ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY));
            return $this->success($data, $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    /**
     * Detect-and-link onboarding, Phase 1. A fresh tenant's email/phone may already belong to a
     * person in the system. Resolve what to do instead of the old hard "already taken" wall (which,
     * because unique: ignores the soft-delete scope, also let a deleted tenant permanently burn an
     * identity):
     *   - RELINK  : the OWNER'S OWN returning tenant (closed or soft-deleted) → reconnect the account
     *               (restored by the caller) and create a NEW tenancy against it, so their payment /
     *               screening history carries over ([[global-tenant-id-vision]]).
     *   - BLOCK   : a non-tenant account, someone else's tenant, an unclaimed self-registered Helper,
     *               or a person who is ALREADY an active tenant with this owner. Cross-owner / Helper
     *               linking needs the tenant's consent (OTP/claim) and is Phase 2.
     *
     * Returns [User|null $relinkTarget, string|null $errorMessage]. A neutral message is used for
     * "belongs elsewhere" so this can't become an email/phone enumeration oracle.
     */
    private function resolveTenantIdentity(?string $email, ?string $contact): array
    {
        $claims  = app(\App\Services\AccountClaimService::class);
        $matches = $claims->matchAccounts($email, $contact);

        if ($matches->isEmpty()) {
            return [null, null, null]; // brand-new person — create fresh
        }

        $neutral = __('An account already exists with this email or phone number.');

        // The email and the phone are two different people's: never guess which one is meant.
        if ($matches->count() > 1) {
            return [null, __('This email and phone number belong to two different accounts. Check the details with the tenant.'), null];
        }
        $existing = $matches->first();

        // Only tenant accounts can ever be reconnected here; owners/admins/affiliates/etc. are off-limits.
        if ((int) $existing->role !== USER_ROLE_TENANT) {
            return [null, $neutral, null];
        }

        // Is this the CURRENT owner's own person? Lineage is kept on both the user and tenancy rows,
        // so a released (closed) tenant of mine still resolves to me.
        $tenancy   = Tenant::withTrashed()->where('user_id', $existing->id)->latest('id')->first();
        $ownedByMe = $claims->ownedBy($existing, (int) auth()->id());

        if (! $ownedByMe) {
            // Another owner's tenant, or a self-registered Helper: only with THEIR consent (claim with
            // consent, 2026-12-28). Still refused while they hold a live tenancy elsewhere.
            if ($reason = $claims->notLinkableReason($existing, (int) auth()->id())) {
                return [null, $reason, null];
            }
            return [null, null, $existing];
        }

        // Their own person: never create a duplicate ACTIVE tenancy; otherwise reconnect.
        if (! $existing->trashed() && $tenancy && (int) $tenancy->status === TENANT_STATUS_ACTIVE) {
            return [null, __(':name is already an active tenant with you.', ['name' => $existing->first_name]), null];
        }

        // Nor a second tenancy beside an unfinished one (user 2026-12-28: re-adding a person whose booking was
        // still waiting on its move-in payment made a new tenancy on the same unit; the booking's invoice and the
        // new tenancy's rent were both left open, and the next run billed the month again).
        $draft = Tenant::where('user_id', $existing->id)->where('owner_user_id', auth()->id())
            ->where('status', TENANT_STATUS_DRAFT)->latest('id')->first();
        if ($draft) {
            $booking = app(\App\Services\TenantApplicationService::class)->openBookingForTenancy((int) $draft->id);
            return [null, $booking
                ? __(':name has a booking with you waiting on their :step. Finish it or drop it in Tenant Applications.', [
                    'name' => $existing->first_name,
                    'step' => $booking->isAwaitingPayment() ? __('move-in payment') : __('agreement signature'),
                ])
                : __(':name already has an unfinished setup with you. Finish it or discard it from the drafts on the Tenants page.', ['name' => $existing->first_name]),
                null];
        }

        return [$existing, null, null]; // relink target
    }

    // The old cross-owner rating lookup (broken — queried non-existent columns and leaked a
    // single owner's raw record) has been removed. Screening is now the aggregated, consented
    // TenantCreditProfile (App\Services\Screening) — no per-landlord declarations.


    public function step2(Request $request)
    {
        if ($request->filled('claim_id') && ! $request->filled('id')) {
            return $this->heldStep2($request);
        }
        DB::beginTransaction();
        try {
            // SECURITY: the tenant can only be placed in one of THIS owner's properties/units
            // (a posted id used to seat them in another owner's unit, marking it occupied).
            \App\Support\OwnerScope::assertPlacement($request->property_id, $request->unit_id, (int) auth()->id());
            if (!empty($request->unit_id)) {
                $unitExist = Tenant::where('owner_user_id', auth()->id())->where('unit_id', $request->unit_id)->where('status', TENANT_STATUS_ACTIVE)->whereNot('id', $request->id)->first();
                if (!is_null($unitExist)) {
                    throw new Exception(__('Unit already Used'));
                }
                // Only when PLACING a tenancy on this unit: one already on it (editing its details) isn't moved.
                $alreadyHere = $request->filled('id') && Tenant::where('owner_user_id', auth()->id())->where('id', $request->id)
                    ->where('unit_id', $request->unit_id)->exists();
                if (! $alreadyHere && ($booked = app(\App\Services\TenantApplicationService::class)->openBookingOnUnitMessage((int) $request->unit_id, $request->filled('id') ? (int) $request->id : null))) {
                    throw new Exception($booked);
                }
                // Soft hold: the unit is waiting for someone who already has an account to confirm. The owner
                // is warned first; going ahead withdraws that request (its link stops working).
                $claims = app(\App\Services\AccountClaimService::class);
                if ($warning = $claims->unitHoldWarning((int) $request->unit_id, (int) auth()->id())) {
                    if (! $request->boolean('release_hold')) {
                        DB::rollBack();
                        return $this->error(['hold_warning' => $warning], $warning);
                    }
                    $claims->releaseUnitHold((int) $request->unit_id, (int) auth()->id());
                }
            }
            $tenant = Tenant::where('owner_user_id', auth()->id())->findOrFail($request->id);
            $tenant->property_id = $request->property_id;
            $tenant->unit_id = $request->unit_id;
            $tenant->lease_start_date = $request->lease_start_date;
            $tenant->lease_end_date = $request->lease_end_date;
            $tenant->general_rent = $request->general_rent;
            $tenant->security_deposit_type = $request->security_deposit_type;
            $tenant->security_deposit = $request->security_deposit;
            $tenant->late_fee_type = $request->late_fee_type;
            $tenant->late_fee = $request->late_fee;
            $tenant->incident_receipt = $request->incident_receipt;
            $tenant->due_date = $request->due_date;
            $tenant->save();

            // Keep the UNIT as the single source of truth for rent. The create form pre-fills rent
            // from the unit but lets the owner set a move-in rate; if they changed it, push that back
            // to the unit so All Units + the recurring setting agree from day one (no "rent reverts"
            // divergence). Update the unit column DIRECTLY — never via updateUnitTenant(), which would
            // also rewrite CLOSED tenants' historical rent on this unit. Only one active tenant per
            // unit (enforced above), so this touches just this tenancy.
            if (!empty($request->unit_id) && $request->filled('general_rent')) {
                // Scope through the owner's properties (units have no owner_user_id) — this also
                // ensures we never write rent onto a unit that isn't this owner's.
                $unit = \App\Models\PropertyUnit::where('id', $request->unit_id)
                    ->whereHas('property', fn ($q) => $q->where('owner_user_id', auth()->id()))
                    ->first();
                if ($unit && (float) $unit->general_rent !== (float) $request->general_rent) {
                    $unit->general_rent = $request->general_rent;
                    $unit->save();
                }
            }

            DB::commit();
            $data = $tenant;
            $data->step = 'nextStep2';
            $message = __(UPDATED_SUCCESSFULLY);
            return $this->success($data, $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    /** Step 2 for someone who already has an account: the unit and terms are HELD on the request. */
    private function heldStep2(Request $request)
    {
        DB::beginTransaction();
        try {
            $claim = $this->ownHeldClaim($request);
            \App\Support\OwnerScope::assertPlacement($request->property_id, $request->unit_id, (int) auth()->id());
            if (Tenant::where('owner_user_id', auth()->id())->where('unit_id', $request->unit_id)->where('status', TENANT_STATUS_ACTIVE)->exists()) {
                throw new Exception(__('Unit already Used'));
            }
            if ($booked = app(\App\Services\TenantApplicationService::class)->openBookingOnUnitMessage((int) $request->unit_id)) {
                throw new Exception($booked);
            }
            $r = app(\App\Services\AccountClaimService::class)->holdPlacement($claim, (int) $request->property_id, (int) $request->unit_id,
                $request->only(\App\Services\AccountClaimService::PLACEMENT_FIELDS), $request->boolean('release_hold'));
            if (! $r['ok']) {
                DB::rollBack();
                return $this->error(['hold_warning' => $r['warning']], $r['warning']);
            }
            DB::commit();
            return $this->success(['id' => '', 'claim_id' => $claim->id, 'step' => 'nextStep2'], __(UPDATED_SUCCESSFULLY));
        } catch (Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /** Step 3 (Save) for someone who already has an account: keep the document, send the request. */
    private function heldStep3(Request $request)
    {
        try {
            $claim = $this->ownHeldClaim($request);
            $r = app(\App\Services\AccountClaimService::class)->finishHold($claim, $request->file('file'));
            $name = $claim->typedName() ?: __('They');
            $unit = $claim->unit_id ? \App\Models\PropertyUnit::find($claim->unit_id) : null;
            return $this->success(['id' => '', 'claim_id' => $claim->id, 'step' => 'lastStep', 'claim_sent' => $r['sent']], $r['sent']
                ? ($unit
                    ? __('Request sent to :name. They become your tenant in :unit the moment they accept.', ['name' => $name, 'unit' => $unit->unit_name ?: __('the unit')])
                    : __('Request sent to :name. They appear under Tenants once they accept.', ['name' => $name]))
                : __('Saved, but we couldn’t send the request to :name just now. Use “Send” under Tenants later.', ['name' => $name]));
        } catch (\App\Exceptions\AccountClaimRefused $e) {
            return $this->error([], $e->getMessage());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error([], __('This request has ended. Start again from Add Tenant.'));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Held add-tenant save failed', ['claim' => $request->claim_id, 'error' => $e->getMessage()]);
            return $this->error([], __('Something went wrong. Please try again.'));
        }
    }

    /** The owner's own pending add request named by the wizard (another owner's id is not found). */
    private function ownHeldClaim(Request $request): \App\Models\AccountClaim
    {
        return \App\Models\AccountClaim::pending()->where('owner_user_id', auth()->id())
            ->where('kind', \App\Models\AccountClaim::KIND_OWNER_ADD)->findOrFail((int) $request->claim_id);
    }

    public function step3(Request $request)
    {
        if ($request->filled('claim_id') && ! $request->filled('id')) {
            return $this->heldStep3($request);
        }
        DB::beginTransaction();
        try {
            $tenant = Tenant::where('owner_user_id', auth()->id())->findOrFail($request->id);
            // A tenancy goes live only with a home: an active tenant without a unit can't be billed and
            // breaks their dashboard. The screens show this step only after step 2, but the server decides.
            if (empty($tenant->unit_id) && (int) $tenant->status !== TENANT_STATUS_ACTIVE) {
                throw new Exception(__('Choose the unit and rent first (step 2), then save.'));
            }
            $tenant->status = TENANT_STATUS_ACTIVE;
            $tenant->save();
            /*File Manager Call upload*/
            if ($request->file('file')) {
                $new_file = new FileManager();
                $upload = $new_file->upload('Tenant', $request->file);

                if ($upload['status']) {
                    $upload['file']->origin_id = $tenant->id;
                    $upload['file']->origin_type = "App\Models\Tenant";
                    $upload['file']->save();
                } else {
                    throw new Exception($upload['message']);
                }
            }
            /*End*/
            DB::commit();

            // Plug-and-play: create the unit's auto-recurring rent setting the moment the tenant
            // goes active (immediate; the generate:invoice cron backfill is the safety net).
            app(\App\Services\InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant, true);

            $data = $tenant;
            $data->step = 'lastStep';;
            $message = __(UPDATED_SUCCESSFULLY);
            return $this->success($data, $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    public function closeHistoryStore($request, $id)
    {
        DB::beginTransaction();
        try {
            $tenant = Tenant::where('owner_user_id', auth()->id())->findOrFail($id);
            $tenant->status = TENANT_STATUS_CLOSE;
            $tenant->close_refund_amount = $request->close_refund_amount;
            $tenant->close_charge = $request->close_charge;
            $tenant->close_date = $request->close_date;
            $tenant->close_reason = $request->close_reason;
            $tenant->rent_payment_rating = $request->rent_payment_rating;
            $tenant->discipline_rating = $request->discipline_rating;
            $tenant->closing_remarks = $request->closing_remarks;
            $tenant->save();

            DB::commit();
            $message = __(UPDATED_SUCCESSFULLY);
            return $this->success([], $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    public function delete($request)
    {
        DB::beginTransaction();
        try {
            $tenant = Tenant::where('owner_user_id', auth()->id())->findOrFail($request->tenant_id);
            if ($tenant->user->email != $request->email) {
                throw new Exception(__('Tenant Not Found'));
            }
            $userId = $tenant->user_id;

            // The tenancy is disposable, the PERSON is not (user 2026-12-28): an owner only ever deletes a tenancy,
            // never the account, even a mistaken entry. Deleting an account is Centresidence's call (admin).

            // Remove the tenancy + its owner-scoped detail (soft delete — invoices stay linked and
            // still feed the person's profile via withTrashed()).
            TenantDetails::where('tenant_id', $tenant->id)->delete();
            $tenant->delete();

            // The person keeps their login.
            $this->releaseAccount((int) $userId, (int) auth()->id());

            DB::commit();
            $message = __(DELETED_SUCCESSFULLY);
            return $this->success([], $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }


    /**
     * An owner removes a tenancy, never the account (user 2026-12-28); sign-in heals it to the standalone
     * baseline. An account its holder brought (joined with consent) is unlinked once nothing of theirs is left
     * here. One this owner made keeps its lineage, so re-adding a mistaken entry reconnects without a request.
     */
    private function releaseAccount(int $userId, int $ownerId): void
    {
        if (! app(\App\Services\AccountClaimService::class)->isConsentLinked($userId, $ownerId)) {
            return;
        }
        if (! Tenant::where('user_id', $userId)->where('owner_user_id', $ownerId)->exists()) {
            User::where('id', $userId)->where('owner_user_id', $ownerId)->update(['owner_user_id' => null]);
        }
    }
    /**
     * Discard a half-built DRAFT tenant (the owner started adding one but decided not to proceed —
     * e.g. after screening showed they're unsuitable). Scoped strictly to the owner's own DRAFT
     * rows so it can never touch a live tenancy. A draft has no financial history, so its person
     * account is removed with it — this is exactly the cleanup that stops drafts piling up.
     */
    public function discardDraft($id)
    {
        DB::beginTransaction();
        try {
            $tenant = Tenant::where('owner_user_id', auth()->id())
                ->where('status', TENANT_STATUS_DRAFT)
                ->findOrFail($id);

            // A draft created by an application approval is managed there (it owns the agreement
            // + unit hold); discarding it here would leave that application dangling.
            if (\App\Models\HouseHuntApplication::where('tenant_id', $tenant->id)
                ->whereIn('status', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])->exists()) {
                throw new Exception(__('This tenant is awaiting their agreement signature or move-in payment. Manage it from Tenant Applications.'));
            }

            $userId = $tenant->user_id;

            TenantDetails::where('tenant_id', $tenant->id)->delete();
            $tenant->forceDelete();

            // Only the draft goes: the account stays (user 2026-12-28).
            $this->releaseAccount((int) $userId, (int) auth()->id());

            DB::commit();
            return $this->success([], __('Draft discarded.'));
        } catch (Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /**
     * Reset ONE tenant's password and re-send their login details (email + SMS). The original
     * password is hashed and unrecoverable, so "resend" necessarily means "reset + send new".
     * Forces a first-login change on the new password.
     */
    public function resendLogin($tenantId): array
    {
        $tenant = Tenant::where('owner_user_id', auth()->id())->with('user')->findOrFail($tenantId);
        $user = $tenant->user;
        if (! $user) {
            return ['ok' => false, 'message' => __('Tenant account not found.')];
        }
        // The person's OWN account (joined with consent, or reconnected / with any other tenancy): the owner never
        // resets its password; they reset it themselves from the sign-in page (their own email or phone).
        if (app(\App\Services\AccountClaimService::class)->isPersonsOwnAccount((int) $user->id, (int) auth()->id(), (int) $tenant->id)) {
            return ['ok' => false, 'message' => __(':name manages their own login. They can reset their password from the sign-in page.', ['name' => $user->first_name])];
        }
        if (empty($user->email) && empty($user->contact_number)) {
            return ['ok' => false, 'message' => __('This tenant has no email or phone number to send login details to.')];
        }

        // Pre-flight the SMS balance so the owner learns NOW, on this page, that a text
        // can't go out — instead of seeing "sent" and finding it blocked later on the SMS
        // page (the deduction happens in a queued job). Email is never gated by SMS credits.
        $hasEmail  = ! empty($user->email);
        $hasPhone  = ! empty($user->contact_number);
        $smsFunded = SmsCreditsService::hasCredits(auth()->id());

        // SMS is the only way to reach this tenant and there are no credits: don't burn a
        // password reset that can't be delivered — ask the owner to top up first.
        if ($hasPhone && ! $hasEmail && ! $smsFunded) {
            return ['ok' => false, 'message' => __(':name can only be reached by SMS, and your SMS credit balance is 0 — nothing was sent. Top up SMS credits, then resend.', ['name' => $user->first_name])];
        }

        // Website sign-up, email not confirmed yet, past the first few tenants: say so honestly instead of
        // "on their way". It goes out by itself once the owner confirms (TenantLoginHold).
        $loginHold = app(\App\Services\TenantLoginHold::class);
        if ($loginHold->shouldHold((int) auth()->id(), (int) $user->id)) {
            $loginHold->hold((int) $user->id);
            return ['ok' => true, 'message' => __(':name\'s login will go out as soon as you confirm your email (we sent you a link).', ['name' => $user->first_name]), 'warning' => null, 'password' => null];
        }

        $plain = Str::random(10);
        $user->password = Hash::make($plain);
        $user->must_change_password = 1;
        $user->save();

        SendTenantCredentialsJob::dispatch($user->id, $plain, 'both');

        // DEV ONLY: persist for copy from the profile header (never DB, never prod).
        if (config('app.debug')) {
            session()->put('dev_pw_' . $tenant->id, $plain);
        }

        // The email is on its way, but warn if the SMS half couldn't go (no credits), so the
        // owner isn't misled into thinking the text was delivered.
        $warning = ($hasPhone && ! $smsFunded)
            ? __('Login details were emailed to :name, but your SMS credit balance is 0, so the text was not sent. Top up SMS credits to also deliver it by SMS.', ['name' => $user->first_name])
            : null;

        return [
            'ok'       => true,
            'message'  => __('New login details are on their way to :name.', ['name' => $user->first_name]),
            'warning'  => $warning,
            'password' => $plain, // surfaced to the owner ONLY in debug (see controller) for local testing
        ];
    }

    /**
     * Send login details to every ACTIVE tenant of this owner who hasn't onboarded yet (never set
     * their own password → must_change_password is still on). Never touches a tenant who already
     * signed in and set their own password. Each send regenerates a password + queues the invite.
     */
    public function bulkResendLogins(): array
    {
        $tenants = Tenant::where('owner_user_id', auth()->id())
            ->where('status', TENANT_STATUS_ACTIVE)
            ->whereHas('user', fn ($q) => $q->where('must_change_password', 1))
            ->with('user')
            ->get();

        $balance     = SmsCreditsService::balance(auth()->id());
        $count       = 0;
        $held        = 0; // waiting for the owner to confirm their email (TenantLoginHold)
        $smsAttempts = 0; // how many of these need a text (have a phone)
        $loginHold   = app(\App\Services\TenantLoginHold::class);
        foreach ($tenants as $tenant) {
            $user = $tenant->user;
            if (! $user || (empty($user->email) && empty($user->contact_number))) {
                continue;
            }
            if ($loginHold->shouldHold((int) auth()->id(), (int) $user->id)) {
                $loginHold->hold((int) $user->id);
                $held++;
                continue;
            }
            $plain = Str::random(10);
            $user->password = Hash::make($plain);
            $user->must_change_password = 1;
            $user->save();

            SendTenantCredentialsJob::dispatch($user->id, $plain, 'both');
            if (! empty($user->contact_number)) {
                $smsAttempts++;
            }
            $count++;
        }

        // If credits can't cover every text, warn the owner now: the shortfall is paused
        // (retryable from the SMS page after a top-up); tenants with an email still get it.
        $shortfall = max(0, $smsAttempts - $balance);
        $warning = $shortfall > 0
            ? __('Your SMS balance (:balance) can\'t cover all :attempts tenants who need a text — :short were paused for lack of credits. Top up, then retry the paused messages from the SMS Credits page. Tenants with an email still received it there.', [
                'balance' => $balance, 'attempts' => $smsAttempts, 'short' => $shortfall,
            ])
            : null;
        if ($held > 0) {
            $warning = trim(($warning ? $warning . ' ' : '') . trans_choice(':count more will go out as soon as you confirm your email.|:count more will go out as soon as you confirm your email.', $held, ['count' => $held]));
        }

        return ['ok' => true, 'count' => $count, 'warning' => $warning, 'held' => $held];
    }

    public function updateUnitTenant($unit)
    {
        // Only the CURRENT tenancy follows the unit's new terms (active, or a draft about to move
        // in). Closed tenancies are history: their rent/deposit stay what they actually were —
        // rewriting them corrupted past rent on every unit edit.
        $tenants = Tenant::where('unit_id', $unit->id)
            ->whereIn('status', [TENANT_STATUS_ACTIVE, TENANT_STATUS_DRAFT])
            ->get();

        if ($tenants->isEmpty()) {
            return;
        }

        // No recognised rent type on the unit → keep each tenant's own due date (was an
        // undefined-variable crash that failed the whole unit save).
        $due_date = null;
        if ($unit->rent_type == PROPERTY_UNIT_RENT_TYPE_MONTHLY) {
            $due_date = $unit->monthly_due_day;
        } elseif ($unit->rent_type == PROPERTY_UNIT_RENT_TYPE_YEARLY) {
            $due_date = $unit->yearly_due_day;
        } elseif ($unit->rent_type == PROPERTY_UNIT_RENT_TYPE_CUSTOM) {
            $due_date = $unit->lease_payment_due_date;
        }

        foreach ($tenants as $tenant) {
            $tenant->update([
                'property_id' => $unit->property_id,
                'unit_id' => $unit->id,
                'rent_type' => $unit->rent_type,
                'due_date' => $due_date ?? $tenant->due_date,
                'lease_start_date' => $unit->lease_start_date,
                'lease_end_date' => $unit->lease_end_date,
                'general_rent' => $unit->general_rent,
                'security_deposit_type' => $unit->security_deposit_type,
                'security_deposit' => $unit->security_deposit,
                'late_fee_type' => $unit->late_fee_type,
                'late_fee' => $unit->late_fee,
                'incident_receipt' => $unit->incident_receipt,
            ]);
        }
    }

    /**
     * IN-PLACE unit transfer: move an ACTIVE tenant to a different VACANT unit in the SAME property
     * WITHOUT closing the tenancy (preserves continuity + rental-score history — the old
     * close-and-reassign lost both). The new unit's terms (rent/deposit/due) apply going forward and
     * recurring rent re-points to it; the old unit frees automatically. Standing/unpaid invoices stay
     * with the tenant (they still owe them) — the owner decides how to handle those (settle / carry /
     * off-system), we only surface + snapshot the total. Returns the transfer record.
     */
    public function transferUnit(\App\Models\Tenant $tenant, \App\Models\PropertyUnit $newUnit, ?string $note = null): \App\Models\TenantUnitTransfer
    {
        if ((int) $tenant->status !== TENANT_STATUS_ACTIVE) {
            throw new Exception(__('Only an active tenant can be transferred.'));
        }
        if ((int) $newUnit->property_id !== (int) $tenant->property_id) {
            throw new Exception(__('You can only transfer within the same property.'));
        }
        if ((int) $newUnit->id === (int) $tenant->unit_id) {
            throw new Exception(__('The tenant is already in that unit.'));
        }
        $occupied = \App\Models\Tenant::where('unit_id', $newUnit->id)
            ->where('status', TENANT_STATUS_ACTIVE)->exists();
        if ($occupied) {
            throw new Exception(__('That unit already has an active tenant.'));
        }
        if ($booked = app(\App\Services\TenantApplicationService::class)->openBookingOnUnitMessage((int) $newUnit->id, (int) $tenant->id)) {
            throw new Exception($booked);
        }

        // Snapshot what's outstanding NOW (informed-decision record; not auto-settled). Matches the
        // canonical "due" used across TenantService = SUM(amount) of pending invoices.
        $outstanding = (float) \App\Models\Invoice::where('tenant_id', $tenant->id)
            ->where('status', INVOICE_STATUS_PENDING)->sum('amount');

        $fromUnitId = (int) $tenant->unit_id;

        if ($newUnit->rent_type == PROPERTY_UNIT_RENT_TYPE_MONTHLY) {
            $dueDate = $newUnit->monthly_due_day;
        } elseif ($newUnit->rent_type == PROPERTY_UNIT_RENT_TYPE_YEARLY) {
            $dueDate = $newUnit->yearly_due_day;
        } else {
            $dueDate = $newUnit->lease_payment_due_date ?? $tenant->due_date;
        }

        DB::beginTransaction();
        try {
            $tenant->update([
                'unit_id'               => $newUnit->id,
                'property_id'           => $newUnit->property_id,
                'rent_type'             => $newUnit->rent_type,
                'due_date'              => $dueDate,
                'lease_start_date'      => $newUnit->lease_start_date,
                'lease_end_date'        => $newUnit->lease_end_date,
                'general_rent'          => $newUnit->general_rent,
                'security_deposit_type' => $newUnit->security_deposit_type,
                'security_deposit'      => $newUnit->security_deposit,
                'late_fee_type'         => $newUnit->late_fee_type,
                'late_fee'              => $newUnit->late_fee,
                'incident_receipt'      => $newUnit->incident_receipt,
            ]);

            $transfer = \App\Models\TenantUnitTransfer::create([
                'tenant_id'            => $tenant->id,
                'property_id'          => $newUnit->property_id,
                'from_unit_id'         => $fromUnitId,
                'to_unit_id'           => $newUnit->id,
                'outstanding_snapshot' => $outstanding,
                'note'                 => $note,
                'transferred_by'       => auth()->id(),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }

        // Point recurring rent at the new unit (safe/idempotent), then notify the tenant in-app.
        try {
            app(\App\Services\InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant->fresh(), true);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Transfer: recurring setting refresh failed: ' . $e->getMessage(), ['tenant_id' => $tenant->id]);
        }
        if ($tenant->user_id) {
            addNotification(
                __('You\'ve moved units'),
                __('Your unit has been updated to :unit.', ['unit' => $newUnit->unit_name ?? ('#' . $newUnit->id)]),
                route('tenant.dashboard'),
                null,
                $tenant->user_id,
                auth()->id()
            );
        }

        return $transfer;
    }

}

       