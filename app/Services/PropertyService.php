<?php

namespace App\Services;

use App\Support\UnitFeatures;
use App\Models\FileManager;
use App\Models\Property;
use App\Models\PropertyDetail;
use App\Models\PropertyImage;
use App\Models\PropertyUnit;
use App\Models\PropertyUnitImage;
use App\Models\Tenant;
use App\Models\InvoiceRecurringSetting;
use App\Models\InvoiceRecurringSettingItem;
use App\Models\InvoiceType;
use App\Services\TenantService;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class PropertyService
{
    use ResponseTrait;
    public $tenantService;

    public function __construct()
    {
        $this->tenantService = new TenantService();
    }

    public function getAll($paginate=true, $request=null)
    {
        $data = Property::query()
            ->leftJoin('tenants', ['properties.id' => 'tenants.property_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->leftJoin('users', function ($q) {
                $q->on('tenants.user_id', 'users.id')->whereNull('users.deleted_at');
            })
            ->selectRaw('properties.number_of_unit - (COUNT(users.id)) as available_unit,properties.*')
            ->groupBy('properties.id')
            ->where('properties.owner_user_id', auth()->id());

        // Optional server-side search (All Property card view) — owner scope already applied.
        if ($request && $request->filled('search')) {
            $data->where('properties.name', 'like', '%' . $request->search . '%');
        }

        if ($paginate){
            // 12 per page keeps the All Property card grid evenly balanced (2/3/4-col rows).
            return $data->paginate(12);
        }else{
            return $data->get();
        }
    }

    /**
     * Server-side (Yajra) datatable for the All Units page. Search + pagination run on the
     * server across the whole owner's unit set — the old page paginated with Laravel and then
     * ran a client-side DataTable over the DOM, so search only ever saw the current page.
     */
    public function getUnitDatatable()
    {
        $query = PropertyUnit::query()
            ->join('properties', ['property_units.property_id' => 'properties.id'])
            ->leftJoin('tenants', ['property_units.id' => 'tenants.unit_id', 'tenants.status' => DB::raw(TENANT_STATUS_ACTIVE)])
            ->leftJoin('users', function ($q) {
                $q->on('tenants.user_id', 'users.id')->whereNull('users.deleted_at');
            })
            ->where('properties.owner_user_id', auth()->id())
            ->select('property_units.*', 'properties.name as property_name', 'users.first_name', 'users.last_name')
            ->orderBy('properties.id', 'asc');

        return datatables($query)
            ->addIndexColumn()
            ->addColumn('name', function ($u) {
                return '<span style="font-weight:600;color:#1f2937;">' . e($u->unit_name) . '</span>';
            })
            ->addColumn('image', function ($u) {
                $placeholder = asset('assets/images/unit.png');
                return '<img class="ul-unit-thumb" src="' . e($u->first_image_url) . '" alt="'
                    . '" onerror="this.onerror=null;this.src=\'' . $placeholder . '\';">';
            })
            ->addColumn('property', function ($u) {
                return e($u->property_name);
            })
            ->addColumn('tenant', function ($u) {
                return $u->first_name
                    ? '<span class="ow-badge ow-badge--paid">' . e(trim($u->first_name . ' ' . $u->last_name)) . '</span>'
                    : '<span class="ow-badge ow-badge--grey">' . __('Vacant') . '</span>';
            })
            ->addColumn('action', function ($u) {
                $edit = '<button type="button" class="ul-action-btn ul-action-btn--edit unit-edit" data-detailsurl="'
                    . route('owner.property.unit.details', $u->id) . '" title="' . __('Edit') . '">'
                    . '<span class="iconify" data-icon="clarity:note-edit-solid"></span></button>';
                $delete = '';
                if (is_null($u->first_name)) {
                    $delete = '<button class="ul-action-btn ul-action-btn--delete deleteItem" data-formid="delete_row_form_'
                        . $u->id . '" title="' . __('Delete') . '"><span class="iconify" data-icon="ep:delete-filled"></span></button>'
                        . '<form action="' . route('owner.property.unit.delete', [$u->id]) . '" method="post" id="delete_row_form_'
                        . $u->id . '">' . method_field('DELETE') . csrf_field() . '</form>';
                }
                return '<div class="ul-actions">' . $delete . $edit . '</div>';
            })
            ->filterColumn('tenant', function ($q, $keyword) {
                // Group the OR so it can't break out of the owner_user_id scope (data-leak guard).
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('users.first_name', 'like', "%{$keyword}%")
                        ->orWhere('users.last_name', 'like', "%{$keyword}%");
                });
            })
            ->rawColumns(['name', 'image', 'tenant', 'action'])
            ->make(true);
    }

    public function getAllData()
    {
        $properties = $this->getAll();

        return datatables($properties)
            ->addIndexColumn()
            ->addColumn('image', function ($property) {
                return '<img src="' . $property->thumbnail_image . '"
                class="rounded-circle avatar-md tbl-user-image"
                alt="">';
            })
            ->addColumn('name', function ($property) {
                return $property->name;
            })
            ->addColumn('address', function ($property) {
                return $property->propertyDetail?->address;
            })
            ->addColumn('unit', function ($property) {
                return $property->number_of_unit;
            })
            ->addColumn('rooms', function ($property) {
                return propertyTotalRoom($property->id);
            })
            ->addColumn('available', function ($property) {
                return $property->available_unit;
            })

            ->addColumn('action', function ($property) {
                return '<div class="tbl-action-btns d-inline-flex">
                            <a type="button" class="p-1 tbl-action-btn" href="' . route('owner.property.edit', $property->id) . '" title="' . __('Edit') . '"><span class="iconify" data-icon="clarity:note-edit-solid"></span></a>
                            <a type="button" class="p-1 tbl-action-btn" href="' . route('owner.property.show', $property->id) . '" title="' . __('View') . '"><span class="iconify" data-icon="carbon:view-filled"></span></a>
                            <button onclick="deleteItem(\'' . route('owner.property.delete', $property->id) . '\', \'allDataTable\')" class="p-1 tbl-action-btn"   title="' . __('Delete') . '"><span class="iconify" data-icon="ep:delete-filled"></span></button>
                        </div>';
            })
            ->rawColumns(['name', 'address', 'unit', 'rooms', 'image', 'available', 'action'])
            ->make(true);
    }

    public function allUnit($paginate=true)
    {
        $data = PropertyUnit::query()
            ->join('properties', ['property_units.property_id' => 'properties.id'])
            ->leftJoin('tenants', ['property_units.id' => 'tenants.unit_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->leftJoin('users', function ($q) {
                $q->on('tenants.user_id', 'users.id')->whereNull('users.deleted_at');
            })
            ->leftJoin('file_managers', ['property_units.id' => 'file_managers.origin_id', 'file_managers.origin_type' => (DB::raw("'App\\\Models\\\PropertyUnit'"))])
            ->select('property_units.*', 'properties.name as property_name', 'users.first_name', 'users.last_name', 'file_managers.file_name', 'file_managers.folder_name')
            ->orderBy('properties.id', 'asc')
            ->where('properties.owner_user_id', auth()->id());

        if ($paginate){
            return $data->paginate(10);
        }else{
            return $data->get();
        }
    }

    public function getEmptyUnitsGroupedByProperty($paginate = true)
    {
        $data = PropertyUnit::query()
            ->join('properties', 'property_units.property_id', '=', 'properties.id')
     
            ->leftJoin('tenants', function ($join) {
                $join->on('property_units.id', '=', 'tenants.unit_id')
                     ->where('tenants.status', DB::raw(TENANT_STATUS_ACTIVE));
            })
            ->leftJoin('users as tenants_users', function ($q) {
                $q->on('tenants.user_id', '=', 'tenants_users.id')
                  ->whereNull('tenants_users.deleted_at');
            })
            ->leftJoin('file_managers', function ($join) {
                $join->on('properties.thumbnail_image_id', '=', 'file_managers.id')
                     ->where('file_managers.origin_type', '=', 'App\\Models\\Property');
            })
            ->leftJoin('users as owners', 'properties.owner_user_id', '=', 'owners.id')
            ->leftJoin('property_details', 'properties.id', '=', 'property_details.property_id')
     
            ->whereNull('tenants.id')
            ->whereNotNull('properties.id')
            // Paused owners' homes stay listed: applications wait for the owner's renewal.
            // Units the owner marked "taken" (hidden) stay off until the hide expires.
            ->where(fn ($q) => PropertyUnit::whereListable($q))
     
            ->select(
                'properties.id as property_id',
                'properties.name as property_name',
                'owners.first_name as owner_first_name',
                'owners.last_name as owner_last_name',
                'file_managers.file_name',
                'file_managers.folder_name',
                DB::raw('COUNT(property_units.id) as empty_units_count'),
                // ↓ NEW: rent range columns — no extra query needed in the controller
                DB::raw('MIN(property_units.general_rent) as min_rent'),
                DB::raw('MAX(property_units.general_rent) as max_rent'),
                'property_details.country_id as country',
                'property_details.state_id as state',
                'property_details.city_id as city',
                'property_details.map_link',
                DB::raw("CONCAT('/storage/', file_managers.folder_name, '/', file_managers.file_name) as thumbnail_url")
            )
     
            ->groupBy(
                'properties.id',
                'properties.name',
                'owners.first_name',
                'owners.last_name',
                'file_managers.file_name',
                'file_managers.folder_name',
                'property_details.country_id',
                'property_details.state_id',
                'property_details.city_id',
                'property_details.map_link'
            )
            ->orderBy('properties.id', 'asc');
     
        return $paginate ? $data->paginate(10) : $data->get();
    }

    /**
     * Vacant units for the public Vacancy Storefront, scoped to ONE owner, eager-loaded and
     * grouped by property for the owner-level share page ("what vacancies do you have?").
     * Reuses the same "no active tenant" vacancy definition as House Hunt — same engine, scoped.
     */
    public function getVacantUnitsGroupedForOwner($ownerUserId, bool $publicOnly = true)
    {
        return PropertyUnit::query()
            ->with(['images', 'property.propertyDetail', 'property.fileAttachThumbnail', 'holdingApplication'])
            ->whereHas('property', fn ($q) => $q->where('owner_user_id', $ownerUserId))
            ->whereDoesntHave('activeTenant')
            ->listable($publicOnly)
            ->orderBy('property_id')
            ->orderBy('id')
            ->get()
            ->groupBy('property_id');
    }

    /**
     * Vacant units for a single property's public storefront. Unlike House Hunt's viewProperty
     * (which 404s on no vacancies), the storefront returns an empty collection so the permanent
     * QR can still render a "No vacancies right now → notify me" funnel.
     */
    public function getVacantUnitsForProperty($propertyId, bool $publicOnly = true)
    {
        return PropertyUnit::query()
            ->with(['images', 'property.propertyDetail', 'property.fileAttachThumbnail', 'holdingApplication'])
            ->where('property_id', $propertyId)
            ->whereDoesntHave('activeTenant')
            ->listable($publicOnly)
            ->orderBy('id')
            ->get();
    }

    public function getEmptyUnitsByProperty($propertyId)
    {
        return PropertyUnit::query()
            ->where('property_units.property_id', $propertyId)
            ->join('properties', 'property_units.property_id', '=', 'properties.id')

            ->leftJoin('users as owners', 'properties.owner_user_id', '=', 'owners.id')

            ->leftJoin('tenants', function ($join) {
                $join->on('property_units.id', '=', 'tenants.unit_id')
                    ->where('tenants.status', DB::raw(TENANT_STATUS_ACTIVE));
            })

            ->leftJoin('users as tenants_users', function ($q) {
                $q->on('tenants.user_id', '=', 'tenants_users.id')
                    ->whereNull('tenants_users.deleted_at');
            })

            ->leftJoin('file_managers as unit_images', function ($join) {
                $join->on('property_units.id', '=', 'unit_images.origin_id')
                    ->where('unit_images.origin_type', '=', DB::raw("'App\\\\Models\\\\PropertyUnit'"));
            })

            ->leftJoin('file_managers as property_thumbnails', function ($join) {
                $join->on('properties.thumbnail_image_id', '=', 'property_thumbnails.id')
                    ->where('property_thumbnails.origin_type', '=', DB::raw("'App\\\\Models\\\\Property'"));
            })
            ->leftJoin('property_details', 'properties.id', '=', 'property_details.property_id')
            ->whereNull('tenants.id') // Only unoccupied units
            ->select(
                'property_units.*',
                'properties.id as property_id',
                'properties.name as property_name',
                'owners.first_name as owner_first_name',
                'property_details.state_id as state',
                'property_details.city_id as city',
                'owners.last_name as owner_last_name',
                'unit_images.file_name as unit_image_file',
                'unit_images.folder_name as unit_image_folder',
                'property_thumbnails.file_name as thumbnail_file',
                'property_thumbnails.folder_name as thumbnail_folder',
                DB::raw("CONCAT('/storage/', property_thumbnails.folder_name, '/', property_thumbnails.file_name) as thumbnail_url")
            )
            ->orderBy('property_units.id', 'asc')
            ->get();
    }

    public function getAllCount()
    {
        $data = Property::query()
            ->leftJoin('tenants', ['properties.id' => 'tenants.property_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->leftJoin('property_details', 'properties.id', '=', 'property_details.property_id')
            ->leftJoin('maintainers', 'properties.id', '=', 'maintainers.property_id')
            ->selectRaw('COUNT(DISTINCT tenants.id) as total_tenant,COUNT(DISTINCT maintainers.id) as total_maintainers,properties.*,property_details.address')
            ->groupBy('properties.id')
            ->orderBy('properties.id')
            ->where('properties.owner_user_id', auth()->id())
            ->get();
        return $data?->makeHidden(['updated_at', 'created_at', 'deleted_at']);
    }

    public function getById($id)
    {
        return Property::where('owner_user_id', auth()->id())->findOrFail($id);
    }

    /** The logged-in owner's property, with its detail columns (owner pages). */
    public function getDetailsById($id)
    {
        return $this->detailsQuery($id, (int) auth()->id());
    }

    /** Any property's details, for PUBLIC pages that already decided the property may be shown. */
    public function getPublicDetailsById($id)
    {
        return $this->detailsQuery($id, null);
    }

    private function detailsQuery($id, ?int $ownerUserId)
    {
        $data = Property::query()
            ->leftJoin('property_details', 'properties.id', '=', 'property_details.property_id')
            ->leftJoin('users', 'properties.maintainer_id', '=', 'users.id')
            ->leftJoin('users as owners', 'properties.owner_user_id', '=', 'owners.id')
            ->leftJoin('tenants', ['properties.id' => 'tenants.property_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->selectRaw('properties.number_of_unit - (COUNT(tenants.id)) as available_unit,
            (avg(tenants.general_rent)) as avg_general_rent,
            sum(tenants.security_deposit) as total_security_deposit,
            sum(tenants.late_fee) as total_late_fee,properties.*,
            property_details.lease_amount,
            property_details.lease_start_date,
            property_details.lease_end_date,
            property_details.country_id,
            property_details.state_id,
            property_details.city_id,
            property_details.zip_code,
            property_details.address,
            property_details.map_link,
            users.first_name,
            users.last_name,
            owners.first_name as owner_first_name,
            owners.last_name as owner_last_name')
            ->when($ownerUserId !== null, fn ($q) => $q->where('properties.owner_user_id', $ownerUserId))
            ->groupBy('properties.id')
            ->findOrFail($id);
        return $data?->makeHidden(['updated_at', 'created_at', 'deleted_at']);
    }

    public function getByType($type, $paginate=true)
    {
        $data = Property::query()
            ->leftJoin('tenants', ['properties.id' => 'tenants.property_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->leftJoin('users', function ($q) {
                $q->on('tenants.user_id', 'users.id')->whereNull('users.deleted_at');
            })
            ->selectRaw('properties.number_of_unit - (COUNT(users.id)) as available_unit,properties.*')
            ->groupBy('properties.id')
            ->where('properties.property_type', $type)
            ->where('properties.owner_user_id', auth()->id());

        if ($paginate){
            // 12 per page keeps the Own/Lease property card grid evenly balanced.
            return $data->paginate(12);
        }else{
            return $data->get();
        }
    }

    public function getByTypeCount($type)
    {
        return Property::query()
            ->where('property_type', $type)
            ->where('owner_user_id', auth()->id())
            ->count();
    }

    public function getByTypeData($type)
    {
        $properties = Property::query()
            ->leftJoin('tenants', ['properties.id' => 'tenants.property_id', 'tenants.status' => (DB::raw(TENANT_STATUS_ACTIVE))])
            ->selectRaw('properties.number_of_unit - (COUNT(tenants.id)) as available_unit,properties.*')
            ->groupBy('properties.id')
            ->where('properties.property_type', $type)
            ->where('properties.owner_user_id', auth()->id());

        return datatables($properties)
            ->addIndexColumn()
            ->addColumn('image', function ($property) {
                return '<img src="' . $property->thumbnail_image . '"
                class="rounded-circle avatar-md tbl-user-image"
                alt="">';
            })
            ->addColumn('name', function ($property) {
                return $property->name;
            })
            ->addColumn('address', function ($property) {
                return $property->propertyDetail?->address;
            })
            ->addColumn('unit', function ($property) {
                return $property->number_of_unit;
            })
            ->addColumn('rooms', function ($property) {
                return propertyTotalRoom($property->id);
            })
            ->addColumn('available', function ($property) {
                return $property->available_unit;
            })
            ->addColumn('action', function ($property) {
                return '<div class="tbl-action-btns d-inline-flex">
                            <a type="button" class="p-1 tbl-action-btn" href="' . route('owner.property.edit', $property->id) . '" title="' . __('Edit') . '"><span class="iconify" data-icon="clarity:note-edit-solid"></span></a>
                            <a type="button" class="p-1 tbl-action-btn" href="' . route('owner.property.show', $property->id) . '" title="' . __('View') . '"><span class="iconify" data-icon="carbon:view-filled"></span></a>
                            <button onclick="deleteItem(\'' . route('owner.property.delete', $property->id) . '\', \'allDataTable\')" class="p-1 tbl-action-btn"   title="' . __('Delete') . '"><span class="iconify" data-icon="ep:delete-filled"></span></button>
                        </div>';
            })
            ->rawColumns(['name', 'address', 'unit', 'rooms', 'image', 'available', 'action'])
            ->make(true);
    }

    public function getPropertyIdsByMaintainerIds($id)
    {
        return Property::query()
            ->where('maintainer_id', $id)
            ->pluck('id')
            ->toArray();
    }

    public function getPropertyWithUnitsById($id)
    {
        try {
            $property = Property::query()
                ->join('property_details', 'properties.id', '=', 'property_details.property_id')
                ->select('properties.name', 'properties.id', 'properties.thumbnail_image_id', 'property_details.address')
                ->where('properties.owner_user_id', auth()->id())
                ->findOrFail($id);

            $propertyUnits = PropertyUnit::query()
                ->select('id', 'unit_name as name', 'general_rent', 'security_deposit', 'late_fee', 'security_deposit_type', 'late_fee_type', 'incident_receipt', 'rent_type', 'monthly_due_day', 'yearly_due_day')
                ->where('property_id', $id)
                ->get()
                ->map(function ($unit) {
                    // Mark unit as occupied if it has an active tenant attached.
                    // Mirrors the same logic used in getEmptyUnitsByProperty (whereNull tenants.id).
                    $unit->is_occupied = \App\Models\Tenant::where('unit_id', $unit->id)
                        ->where('status', TENANT_STATUS_ACTIVE)
                        ->exists();
                    // Soft hold (claim with consent): held for someone who still has to confirm.
                    $held = app(\App\Services\AccountClaimService::class)->heldClaimForUnit((int) $unit->id, (int) auth()->id());
                    $unit->held_for = $held ? __('waiting for :name to confirm', ['name' => $held->typedName() ?: __('a tenant')]) : null;
                    return $unit;
                });

            $data = $property;
            $data->units = $propertyUnits;
            $data->image = $property->thumbnail_image;
            return $this->success($data);
        } catch (\Exception $e) {
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([], $message);
        }
    }

    public function propertyInformationStore($request)
    {
        DB::beginTransaction();
        try {
            if ($request->property_id) {
                $property = Property::with('propertyDetail')->where('owner_user_id', auth()->id())->where('id', $request->property_id)->firstOrFail();
            } else {
                if (getOwnerLimit(RULES_PROPERTY) < 1) {
                    throw new Exception(__('Your Property Limit is Finished. Choose or Renew Package Plan'));
                }
                $property = new Property();
            }

            // ── Server-side UNIT-LIMIT enforcement (mirrors the client's editableUnits) ──
            // The add/edit form disables over-limit input client-side, but nothing enforced
            // it here — a direct POST (or re-enabling the field) could exceed the plan cap.
            // Enforce only when a real cap exists (total>0); a no-plan/unseeded owner is not
            // blocked, so this can't misfire before the plan catalog is seeded.
            $unitLimit = (new \App\Services\SubscriptionService())->getUnitLimit();
            $planTotal = (int) ($unitLimit['total'] ?? 0);
            if ($planTotal > 0) {
                $requestedUnits = (int) ($request->property_type == PROPERTY_TYPE_OWN
                    ? $request->own_number_of_unit
                    : $request->lease_number_of_unit);
                $remaining = (int) ($unitLimit['remaining'] ?? 0);
                // When editing, this property's already-counted units are re-addable.
                $currentPropertyUnits = $request->property_id ? (int) ($property->number_of_unit ?? 0) : 0;
                $editableUnits = $remaining + $currentPropertyUnits;
                if ($requestedUnits > $editableUnits) {
                    throw new Exception(__('This exceeds your plan’s unit limit. You can add up to :n more unit(s) on your current plan — upgrade to add more.', ['n' => max(0, $editableUnits)]));
                }
            }

            $property->property_type = $request->property_type;
            // Residential | commercial | mixed (per-unit) — drives tax treatment. Unknown → residential.
            $clearUnitUsage = false;
            if (\Illuminate\Support\Facades\Schema::hasColumn('properties', 'usage')) {
                $property->usage = in_array($request->usage, ['residential', 'commercial', 'mixed'], true)
                    ? $request->usage : ($property->usage ?: 'residential');
                // No longer "both" → per-unit choices no longer apply; clear them.
                $clearUnitUsage = $property->exists && $property->usage !== 'mixed';
            }
            $property->owner_user_id = auth()->id();
            $property->name = ($request->property_type == PROPERTY_TYPE_OWN) ? $request->own_property_name : $request->lease_property_name;
            $property->number_of_unit = ($request->property_type == PROPERTY_TYPE_OWN) ? $request->own_number_of_unit : $request->lease_number_of_unit;
            $property->description = ($request->property_type == PROPERTY_TYPE_OWN) ? $request->own_description : $request->lease_description;
            $property->save();
            if (! empty($clearUnitUsage) && \Illuminate\Support\Facades\Schema::hasColumn('property_units', 'usage')) {
                \App\Models\PropertyUnit::where('property_id', $property->id)->whereNotNull('usage')->update(['usage' => null]);
            }

            $propertyDetail = PropertyDetail::wherePropertyId($property->id)->first();
            if (!$propertyDetail) {
                $propertyDetail = new PropertyDetail();
            }
            $propertyDetail->property_id = $property->id;
            $propertyDetail->lease_amount = ($request->property_type == PROPERTY_TYPE_LEASE) ? $request->lease_amount : 0;
            $propertyDetail->lease_start_date = ($request->property_type == PROPERTY_TYPE_LEASE && !empty($request->lease_start_date)) ? date('Y-m-d', strtotime($request->lease_start_date)) : null;
            $propertyDetail->lease_end_date = ($request->property_type == PROPERTY_TYPE_LEASE && !empty($request->lease_end_date)) ? date('Y-m-d', strtotime($request->lease_end_date)) : null;
            $propertyDetail->save();
            DB::commit();

            $locationService = new LocationService;
            $response['countries'] = $locationService->getCountry()->getData()->data;
            $response['property'] = $property;
            $response['message'] = $request->property_id ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY);
            $response['step'] = LOCATION_ACTIVE_CLASS;
            $response['view'] = view('owner.property.partial.render-location', $response)->render();
            return $this->success($response);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function locationStore($request)
    {
        DB::beginTransaction();
        try {
            $property = Property::where('owner_user_id', auth()->id())->findOrFail($request->property_id);
            $propertyDetail = PropertyDetail::wherePropertyId($property->id)->first();
            if (!$propertyDetail) {
                $propertyDetail = new PropertyDetail();
            }
            $propertyDetail->country_id = $request->country_id;
            $propertyDetail->state_id = $request->state_id;
            $propertyDetail->city_id = $request->city_id;
            $propertyDetail->zip_code = $request->zip_code;
            $propertyDetail->address = $request->address;
            $propertyDetail->map_link = $request->map_link;
            $propertyDetail->save();

            DB::commit();
            $response['property'] = $property;
            $response['message'] = __(UPDATED_SUCCESSFULLY);
            $response['propertyUnits'] = PropertyUnit::where('property_id', $property->id)->get();
            $response['step'] = UNIT_ACTIVE_CLASS;
            $response['view'] = view('owner.property.partial.render-unit', $response)->render();
            return $this->success($response);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function unitEdit($request)
    {
        DB::beginTransaction();

        try {
            $property = Property::where('owner_user_id', auth()->id())
                ->findOrFail($request->property_id);

            // Validate unit data presence
            if (empty($request->unit_name)) {
                throw new \Exception(__('Please provide unit data before proceeding.'));
            }

            // SECURITY: an existing unit must be one of this property's own units (a posted id
            // used to load ANY owner's unit and move it into this property).
            $property_unit = isset($request->unit_id)
                ? PropertyUnit::where('property_id', $property->id)->find((int) $request->unit_id)
                : new PropertyUnit();

            if (!$property_unit && isset($request->unit_id)) {
                throw new \Exception(__('Selected Unit not found'));
            }

            if (!$request->unit_id && getOwnerLimit(RULES_UNIT) < 1) {
                throw new \Exception(__('Your Unit Limit is Finished. Choose or Renew Package Plan'));
            }

            // Fill fields
            $property_unit->property_id = $property->id;
            $property_unit->unit_name = $request->unit_name;
            $property_unit->bedroom = $request->bedroom;
            $property_unit->bath = $request->bath;
            $property_unit->kitchen = $request->kitchen;
            $property_unit->square_feet = $request->square_feet;
            $property_unit->amenities = $request->has('amenities_other')
                ? UnitFeatures::compose($request->input('amenity_keys', []), $request->input('amenities_other'))
                : $request->amenities;
            $property_unit->condition = UnitFeatures::matchChoice('condition', $request->condition);
            $property_unit->parking = UnitFeatures::matchChoice('parking', $request->parking);
            $property_unit->description = $request->description;
            $property_unit->general_rent = $request->general_rent ?? 0;
            // '' = follow the property's use; residential/commercial override it (mixed buildings).
            if (\Illuminate\Support\Facades\Schema::hasColumn('property_units', 'usage')) {
                // A unit's own use only means something in a property used for BOTH.
                $property_unit->usage = (($property->usage ?? 'residential') === 'mixed'
                    && in_array($request->usage, ['residential', 'commercial'], true)) ? $request->usage : null;
            }
            $property_unit->security_deposit_type = $request->security_deposit_type ?? 0;
            $property_unit->security_deposit = $request->security_deposit ?? 0;
            $property_unit->late_fee_type = $request->late_fee_type ?? 0;
            $property_unit->late_fee = $request->late_fee ?? 0;
            $property_unit->incident_receipt = $request->incident_receipt ?? null;
            $property_unit->rent_type = $request->rent_type ?? null;
            $property_unit->monthly_due_day = $request->rent_type == PROPERTY_UNIT_RENT_TYPE_MONTHLY ? $request->monthly_due_day : null;
            $property_unit->yearly_due_day = $request->rent_type == PROPERTY_UNIT_RENT_TYPE_YEARLY ? $request->yearly_due_day : null;
            $property_unit->lease_start_date = $request->rent_type == PROPERTY_UNIT_RENT_TYPE_CUSTOM ? date('Y-m-d', strtotime($request->lease_start_date)) : null;
            $property_unit->lease_end_date = $request->rent_type == PROPERTY_UNIT_RENT_TYPE_CUSTOM ? date('Y-m-d', strtotime($request->lease_end_date)) : null;
            $property_unit->lease_payment_due_date = $request->rent_type == PROPERTY_UNIT_RENT_TYPE_CUSTOM ? date('Y-m-d', strtotime($request->lease_payment_due_date)) : null;

            $property_unit->save();

            // Recurring rent and tenant update
            $this->updateRecurringRentAmounts($property_unit->id, $property_unit->general_rent);
            $this->tenantService->updateUnitTenant($property_unit);
            $this->startRentScheduleFor($property_unit);

            // Handle single image upload
            if (!empty($request->unit_image)) {
                $existingFile = FileManager::where('origin_type', 'App\Models\PropertyUnit')
                    ->where('origin_id', $property_unit->id)
                    ->first();

                if ($existingFile) {
                    $existingFile->removeFile();
                    $upload = $existingFile->updateUpload($existingFile->id, 'PropertyUnit', $request->unit_image, $property_unit->id);
                } else {
                    $newFile = new FileManager();
                    $upload = $newFile->upload('PropertyUnit', $request->unit_image, $property_unit->id);
                }

                if (!$upload['status']) {
                    throw new \Exception($upload['message']);
                }
            }

            // Increment property unit count if new
            if (!isset($request->unit_id)) {
                $property->number_of_unit++;
                $property->save();
            }

            DB::commit();

            $message = isset($request->unit_id) ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY);
            return $this->success([], $message);

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }


    public function unitStore($request)
    {
        DB::beginTransaction();

        try {
            $property = Property::where('owner_user_id', auth()->id())
                ->findOrFail($request->property_id);

            $property->unit_type = $request->unit_type;
            $property->save();

            $notDeletedIds = [];

            // Determine units array
            $unitsData = $request->unit_type == PROPERTY_UNIT_TYPE_SINGLE
                ? $request->single
                : $request->multiple;

            if (empty($unitsData['unit_name']) || count($unitsData['unit_name']) < 1) {
                throw new \Exception(__('Please provide at least one unit before proceeding.'));
            }

            for ($i = 0; $i < count($unitsData['unit_name']); $i++) {
                $unitId = $unitsData['id'][$i] ?? null;
                // SECURITY: only this property's own units can be edited from its form.
                $property_unit = $unitId ? PropertyUnit::where('property_id', $property->id)->find($unitId) : new PropertyUnit();

                if (!$property_unit && $unitId) {
                    throw new \Exception(__('Selected Unit not found'));
                }

                if (!$unitId && getOwnerLimit(RULES_UNIT) < 1) {
                    throw new \Exception(__('Your Unit Limit is Finished. Choose or Renew Package Plan'));
                }

                // Fill unit fields
                $property_unit->property_id = $property->id;
                $property_unit->unit_name = $unitsData['unit_name'][$i];
                $property_unit->bedroom = $unitsData['bedroom'][$i] ?? 0;
                $property_unit->bath = $unitsData['bath'][$i] ?? 0;
                $property_unit->kitchen = $unitsData['kitchen'][$i] ?? 0;
                $property_unit->square_feet = $unitsData['square_feet'][$i] ?? null;
                // Amenities checklist (ticked keys + "Other" words) → the stored comma list. A form
                // without the checklist (older page in a browser cache) still posts the plain text.
                $property_unit->amenities = array_key_exists('amenities_other', $unitsData ?? [])
                    ? UnitFeatures::compose($unitsData['amenity_keys'][$i] ?? [], $unitsData['amenities_other'][$i] ?? null)
                    : ($unitsData['amenities'][$i] ?? null);
                $property_unit->condition = UnitFeatures::matchChoice('condition', $unitsData['condition'][$i] ?? null);
                $property_unit->parking = UnitFeatures::matchChoice('parking', $unitsData['parking'][$i] ?? null);
                $property_unit->description = $unitsData['description'][$i] ?? null;
                $property_unit->save();

                $notDeletedIds[] = $property_unit->id;

                // Handle multiple images per unit
                if (isset($unitsData['images'][$i]) && is_array($unitsData['images'][$i])) {
                    foreach ($unitsData['images'][$i] as $image) {
                        if (!$image) continue;

                        // Security: accept real images only. The extension is otherwise
                        // attacker-controlled and the file lands in a web-served path
                        // (storage/app/public → public/storage), so an unchecked upload
                        // (e.g. shell.php) would be remote code execution. Require both a
                        // whitelisted extension AND a sniffed image/* MIME.
                        $extension = strtolower($image->getClientOriginalExtension());
                        if (! in_array($extension, imageExtensionList(), true)
                            || strpos((string) $image->getMimeType(), 'image/') !== 0) {
                            continue;
                        }

                        $folder = "PropertyUnit/{$property_unit->id}";
                        // Downscale + re-encode before storing (storage hygiene); fall back to the
                        // original if GD can't process it, so an upload is never lost.
                        $stored = storeResizedImage($image, $folder);
                        if (! $stored) {
                            $filename = uniqid() . '-' . time() . '.' . $extension;
                            $image->storeAs("public/$folder", $filename);
                            $stored = ['folder_name' => $folder, 'file_name' => $filename];
                        }

                        PropertyUnitImage::create([
                            'unit_id' => $property_unit->id,
                            'folder_name' => $stored['folder_name'],
                            'file_name' => $stored['file_name'],
                        ]);
                    }
                }
            }

            // Units left out of the form are removed — but never one with an active tenant (same rule as
            // deleting a unit or a property), and only SOFT-deleted, so invoices, payments and history
            // that point at it stay intact. This used to forceDelete with no tenant check: switching the
            // unit type or dropping a row wiped occupied units and left tenants with no unit (and no rent).
            // Throwing here rolls back the whole save, units added above included.
            $unitsToDelete = PropertyUnit::whereNotIn('id', $notDeletedIds)
                ->where('property_id', $property->id)
                ->get();

            // Any active tenant blocks (whoever the row says owns it): fail safe, like unitDelete.
            $occupied = $unitsToDelete->isEmpty() ? collect() : Tenant::whereIn('unit_id', $unitsToDelete->pluck('id'))
                ->where('status', TENANT_STATUS_ACTIVE)
                ->pluck('unit_id');
            if ($occupied->isNotEmpty()) {
                $names = $unitsToDelete->whereIn('id', $occupied->all())->pluck('unit_name')->filter()->join(', ');
                throw new \Exception(trans_choice(
                    'Unit :names has a tenant, so it can\'t be removed. Move or close the tenant first, then save again.|Units :names have tenants, so they can\'t be removed. Move or close the tenants first, then save again.',
                    $occupied->count(),
                    ['names' => $names ?: '#' . $occupied->join(', #')]
                ));
            }

            foreach ($unitsToDelete as $unit) {
                $unit->delete(); // soft delete; the model's deleting hook still clears the unit's images
            }

            DB::commit();

            $response['property'] = $property;
            $response['propertyUnits'] = PropertyUnit::where('property_id', $property->id)->get();
            $response['propertyUnitIds'] = PropertyUnit::where('property_id', $property->id)->pluck('id')->toArray();
            $response['message'] = __(UPDATED_SUCCESSFULLY);
            $response['step'] = RENT_CHARGE_ACTIVE_CLASS;
            $response['view'] = view('owner.property.partial.render-rent-charge', $response)->render();

            return $this->success($response);

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }


    public function rentChargeStore($request)
    {
        DB::beginTransaction();
        try {
            $property = Property::where('owner_user_id', auth()->id())->findOrFail($request->property_id);

            for ($i = 0; $i < count($request->propertyUnit['id']); $i++) {
                // SECURITY: rent terms can only be set on this property's own units.
                $property_unit = PropertyUnit::where('property_id', $property->id)->findOrFail($request->propertyUnit['id'][$i]);
                $property_unit->general_rent = $request->propertyUnit['general_rent'][$i] ?? 0;
                $property_unit->security_deposit_type = $request->propertyUnit['security_deposit_type'][$i] ?? 0;
                $property_unit->security_deposit = $request->propertyUnit['security_deposit'][$i] ?? 0;
                $property_unit->late_fee_type = $request->propertyUnit['late_fee_type'][$i] ?? 0;
                $property_unit->late_fee = $request->propertyUnit['late_fee'][$i] ?? 0;
                $property_unit->incident_receipt = $request->propertyUnit['incident_receipt'][$i] ?? 0;
                $property_unit->rent_type = $request->propertyUnit['rent_type'][$i];
                $property_unit->monthly_due_day = ($request->propertyUnit['rent_type'][$i] == PROPERTY_UNIT_RENT_TYPE_MONTHLY) ? $request->propertyUnit['monthly_due_day'][$i] : null;
                $property_unit->yearly_due_day = ($request->propertyUnit['rent_type'][$i] == PROPERTY_UNIT_RENT_TYPE_YEARLY) ? $request->propertyUnit['yearly_due_day'][$i] : null;
                $property_unit->lease_start_date = ($request->propertyUnit['rent_type'][$i] == PROPERTY_UNIT_RENT_TYPE_CUSTOM) ? date('Y-m-d', strtotime($request->propertyUnit['lease_start_date'][$i])) : null;
                $property_unit->lease_end_date = ($request->propertyUnit['rent_type'][$i] == PROPERTY_UNIT_RENT_TYPE_CUSTOM) ? date('Y-m-d', strtotime($request->propertyUnit['lease_end_date'][$i])) : null;
                $property_unit->lease_payment_due_date = ($request->propertyUnit['rent_type'][$i] == PROPERTY_UNIT_RENT_TYPE_CUSTOM) ? date('Y-m-d', strtotime($request->propertyUnit['lease_payment_due_date'][$i])) : null;
                $property_unit->save();
                $this->updateRecurringRentAmounts($property_unit->id, $property_unit->general_rent);
                $this->tenantService->updateUnitTenant($property_unit);
                $this->startRentScheduleFor($property_unit);
            }
            DB::commit();
            $response['property'] = $property;
            $response['message'] = __(UPDATED_SUCCESSFULLY);
            $response['step'] = IMAGE_ACTIVE_CLASS;
            $response['view'] = view('owner.property.partial.render-image', $response)->render();
            return $this->success($response);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function imageStore($request, $id)
    {
        DB::beginTransaction();
        try {
            $property = Property::where('owner_user_id', auth()->id())->findOrFail($id);
            /*File Manager Call upload*/
            if ($request->hasFile('file') && $request->file('file')->isValid()) {
                $new_file = new FileManager();
                $upload = $new_file->upload('PropertyImage', downscaledUpload($request->file('file')));

                if ($upload['status']) {
                    $propertyImage = new PropertyImage();
                    $propertyImage->property_id = $property->id;
                    $propertyImage->file_id = $upload['file']->id;
                    $propertyImage->save();

                    $upload['file']->origin_id = $propertyImage->id;
                    $upload['file']->origin_type = "App\Models\PropertyImage";
                    $upload['file']->save();
                } else {
                    throw new Exception($upload['message']);
                }
            }
            DB::commit();
            return $this->success($property, __(UPLOADED_SUCCESSFULLY));
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function imageDelete($id)
    {
        DB::beginTransaction();
        try {
            $existsImage = PropertyImage::query()
                ->join('properties', 'property_images.property_id', '=', 'properties.id')
                ->where('property_images.id', $id)
                ->where('properties.owner_user_id', auth()->id())
                ->exists();
            if ($existsImage) {
                $propertyImage = PropertyImage::findOrFail($id);
                $file = FileManager::where('origin_type', 'App\Models\PropertyImage')->where('origin_id', $id)->first();
                if ($file) {
                    $file->removeFile();
                    $file->delete();
                    $propertyImage->delete();
                }
                DB::commit();
                return $this->success([], __(DELETED_SUCCESSFULLY));
            } else {
                throw new Exception(__(SOMETHING_WENT_WRONG));
            }
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function thumbnailImageUpdate($request, $id)
    {
        DB::beginTransaction();
        try {
            /*File Manager Call upload for Thumbnail Image*/
            $property = Property::where('owner_user_id', auth()->id())->findOrFail($id);
            if ($request->file) {
                $new_file = new FileManager();
                // Downscale the building photo before it goes to the FileManager store (degrades to
                // the original if GD can't process it).
                $upload = $new_file->upload('Property', downscaledUpload($request->file));

                if ($upload['status']) {
                    $property->thumbnail_image_id = $upload['file']->id;
                    $property->save();

                    $upload['file']->origin_type = "App\Models\Property";
                    $upload['file']->save();
                } else {
                    throw new Exception($upload['message']);
                }
            }
            /*End*/
            DB::commit();
            return $this->success([], __(UPLOADED_SUCCESSFULLY));
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getPropertyInformation($request)
    {
        DB::beginTransaction();
        try {
            $response = [];
            if ($request->property_id) {
                $response['property'] = Property::where('owner_user_id', auth()->id())->findOrFail($request->property_id);
            }

            $view = view('owner.property.partial.render-property-information', $response)->render();
            DB::commit();
            return $this->success($view);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getLocation($request)
    {
        try {
            $propertyId = $request->property_id;
            
            if (!$propertyId) {
                throw new \Exception('Property ID is required');
            }            
            // Eager load the propertyDetail relationship
            $property = Property::where('owner_user_id', auth()->id())
                ->with(['propertyDetail' => function($query) {
                    $query->select('property_id', 'country_id', 'state_id', 'city_id', 
                                'zip_code', 'address', 'map_link');
                }])
                ->select('id', 'name', 'property_type', 'owner_user_id')
                ->findOrFail($propertyId);
            
            $response['property'] = $property;
            $response['view'] = view('owner.property.partial.render-location', $response)->render();            
            return $this->success($response);
            
        } catch (\Exception $e) {
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getUnitByPropertyId($request)
    {
        try {
            $response['property'] = Property::where('owner_user_id', auth()->id())->findOrFail($request->property_id);
            $response['propertyUnits'] = PropertyUnit::where('property_id', $response['property']->id)->get();
            $response['view'] = view('owner.property.partial.render-unit', $response)->render();
            return $this->success($response);
        } catch (\Exception $e) {
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getUnitById($id)
    {
        try {
            $data=[];
            // SECURITY: only the logged-in owner's own units (was readable by any owner via the id).
            $unit = PropertyUnit::query()
                        ->select('property_units.*')
                        ->where('property_units.id', $id)
                        ->whereHas('property', fn ($q) => $q->where('owner_user_id', auth()->id()))
                        ->firstOrFail();

            // Unit images live in property_unit_images (the same source the listing uses via
            // first_image_url). The edit modal reads folder_name/file_name off the unit, so
            // surface the first/oldest image from there. The previous file_managers join
            // looked in the wrong table and always returned an empty picture in the modal.
            $firstImage = $unit->images()->oldest()->first();
            $unit->folder_name = $firstImage->folder_name ?? null;
            $unit->file_name = $firstImage->file_name ?? null;

            $data['unit'] = $unit;
            // The edit modal ticks its amenities checklist from these (same split the wizard uses).
            $data['amenities'] = UnitFeatures::split($unit->amenities);
            $data['choices'] = ['condition' => UnitFeatures::matchChoice('condition', $unit->condition), 'parking' => UnitFeatures::matchChoice('parking', $unit->parking)];
            $data['property'] = Property::findOrFail($unit->property_id);
            return $data;
        } catch (\Exception $e) {
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getUnitByPropertyIds($request)
    {
        try {
            $propertiesIds = Property::query()
                ->when(!in_array('all', $request->property_ids ?? []), function ($q) use ($request) {
                    $q->whereIn('id', $request->property_ids ?? []);
                })
                ->where('owner_user_id', auth()->id())
                ->select('id')
                ->pluck('id')
                ->toArray();
            $data['units'] = PropertyUnit::whereIn('property_id', $propertiesIds ?? [])->get();
            return $this->success($data);
        } catch (\Exception $e) {
            return $this->error([], getErrorMessage($e));
        }
    }

    public function getRentCharge($request)
    {
        try {
            $response['property'] = Property::where('owner_user_id', auth()->id())->findOrFail($request->property_id);
            $response['propertyUnits'] = PropertyUnit::where('property_id', $response['property']->id)->get();
            $response['propertyUnitIds'] = PropertyUnit::where('property_id', $response['property']->id)->pluck('id')->toArray();
            $response['view'] = view('owner.property.partial.render-rent-charge', $response)->render();
            return $this->success($response);
        } catch (\Exception $e) {
            return $this->error([], getErrorMessage($e));
        }
    }

    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $tenant = Tenant::where('property_id', $id)->where('status', TENANT_STATUS_ACTIVE)->first();
            if ($tenant) {
                throw new Exception('Tenant Available! You can\'t delete');
            }
            $property = Property::where('owner_user_id', auth()->id())->findOrFail($id);
            if ($property) {
                foreach (@$property->propertyImages as $propertyImage) {
                    $propertyImage = PropertyImage::find($propertyImage->id);
                    $fileManager = FileManager::find($propertyImage->file_id);
                    if ($propertyImage && $fileManager) {
                        $fileManager->removeFile();
                        $fileManager->delete();
                        $propertyImage->delete();
                    }
                }
                if ($property->propertyDetail) {
                    $property->propertyDetail->delete();
                }
                PropertyUnit::where('property_id', $property->id)->delete();
                $property->delete();
            }
            DB::commit();
            return redirect()->back()->with('success', __(DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function getUnitsByPropertyId($id,$activeTenants=False)
    {
        $propertyUnits = PropertyUnit::query()
            ->leftJoin('tenants', function ($q) {
                // Only an ACTIVE tenancy occupies a unit — a released/closed (CLOSE) tenant must not
                // keep the unit marked "Not Available" (availability is derived from this join in the
                // property view). Filtering in the JOIN keeps vacant units in the list (leftJoin).
                $q->on('property_units.id', '=', 'tenants.unit_id')
                  ->where('tenants.status', TENANT_STATUS_ACTIVE);
            })
            ->leftJoin('users', function ($q) {
                $q->on('tenants.user_id', 'users.id')->whereNull('users.deleted_at');
            })
            ->leftJoin('file_managers', function ($q) {
                $q->on('property_units.id', '=', 'file_managers.origin_id')
                ->where('file_managers.origin_type', '=', 'App\\Models\\PropertyUnit');
            })
            ->select(
                'property_units.*',
                'tenants.status as tenant_status',
                'tenants.user_id',
                'users.first_name',
                'users.last_name',
                'users.email',
                'file_managers.file_name',
                'file_managers.folder_name'
            )
            ->where('property_units.property_id', $id)
            // SECURITY: only the caller's own property (its tenants' names/emails are in this payload).
            ->whereIn('property_units.property_id', Property::where('owner_user_id', auth()->id())->select('id'));

        if ($activeTenants) {
            $propertyUnits->where('tenants.status', TENANT_STATUS_ACTIVE);
        }

        $propertyUnits = $propertyUnits
            ->groupBy('property_units.id')
            ->get();

        return $this->success($propertyUnits);
    }

    public function unitDelete($id)
    {
        try {
            $tenant = Tenant::where('unit_id', $id)->where('status', TENANT_STATUS_ACTIVE)->first();
            if ($tenant) {
                throw new Exception('Tenant Available! You can\'t delete');
            }

            $propertyIds = Property::query()
                ->where('owner_user_id', auth()->id())
                ->withTrashed()
                ->select('id')
                ->get()
                ->pluck('id')
                ->toArray();

            $unit = PropertyUnit::query()
                ->whereIn('property_id', $propertyIds)
                ->find($id);

            if ($unit) {
                $unit->delete();
                $property = Property::findOrFail($unit->property_id);
                $property->number_of_unit = $property->number_of_unit-1;
                $property->save();
            } else {
                throw new Exception(__('No Data Found'));
            }
            return redirect()->back()->with('success', __(DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * The owner just saved this unit's rent terms: if it has an active tenant with no rent schedule yet
     * (e.g. the unit had no rent type until now), start it now instead of at the 06:00 run. No-op when
     * a schedule exists or the unit still can't be billed. Never adopts a rent type: that's the owner's.
     */
    private function startRentScheduleFor(PropertyUnit $unit): void
    {
        $tenant = Tenant::where('unit_id', $unit->id)->where('status', TENANT_STATUS_ACTIVE)
            ->where('owner_user_id', auth()->id())->first();
        if ($tenant) {
            app(\App\Services\InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant);
        }
    }

    public function updateRecurringRentAmounts($unitId, $newRent)
    {
        $rentType = InvoiceType::where('name', 'Rent')
                    ->where('owner_user_id', auth()->id())
                    ->first();
        if (!$rentType) return;

        // Fetch ALL recurring settings for the given unit
        $recurringSettings = InvoiceRecurringSetting::where('property_unit_id', $unitId)->get();

        foreach ($recurringSettings as $setting) {
            $rentItems = $setting->items()
                ->where('invoice_type_id', $rentType->id)
                ->get();

            if ($rentItems->isEmpty()) {
                continue;
            }

            $totalOldAmount = $rentItems->sum('amount');
            $totalNewAmount = $rentItems->count() * $newRent;

            foreach ($rentItems as $item) {
                $item->amount = $newRent;
                $item->save();
            }

            $setting->amount = $setting->amount - $totalOldAmount + $totalNewAmount;
            $setting->save();
        }
    }

    public function updateUnitTenant($unit)
    {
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
    }

}
