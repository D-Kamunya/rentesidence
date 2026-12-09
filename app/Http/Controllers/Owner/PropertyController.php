<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\Property\LocationRequest;
use App\Http\Requests\Owner\Property\PropertyInformationRequest;
use App\Http\Requests\Owner\Property\RentChargeRequest;
use App\Http\Requests\UnitRequest;
use App\Http\Requests\EditUnitRequest;
use App\Services\PropertyService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Models\PropertyUnitImage; 
use Illuminate\Support\Facades\Storage;

class PropertyController extends Controller
{
    use ResponseTrait;
    public $propertyService;

    public function __construct()
    {
        $this->propertyService = new PropertyService;
    }

    public function allProperty(Request $request)
    {
        $data['pageTitle'] = __("All Property");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavAllPropertyMMActiveClass'] = 'mm-active';
        $data['subNavAllPropertyActiveClass'] = 'active';
        $cardMode = getOption('app_card_data_show', 1) == 1;

        if ($request->ajax()) {
            if ($cardMode) {
                // Card view: server-side search — return the re-rendered cards + pagination.
                $data['properties'] = $this->propertyService->getAll(true, $request);
                return response()->json([
                    'cards' => view('owner.property.partials.property-cards', $data)->render(),
                ]);
            }
            return $this->propertyService->getAllData(); // table view: serverSide datatable
        }

        $data['properties'] = $this->propertyService->getAll(true, $cardMode ? $request : null);

        // Just finished the property wizard → offer to make its public page ready, if it's thin.
        $data['addedProperty'] = $data['addedStrength'] = null;
        if ($request->filled('added')
            && ($added = \App\Models\Property::with('fileAttachThumbnail')->where('owner_user_id', auth()->id())->find((int) $request->added))) {
            $strength = app(\App\Services\PropertyPageService::class)->strength([$added])[$added->id];
            if (! $strength['strong']) {
                $data['addedProperty'] = $added;
                $data['addedStrength'] = $strength;
            }
        }

        return view('owner.property.all-property-list')->with($data);
    }

    public function allUnit(Request $request)
    {
        if ($request->ajax()) {
            return $this->propertyService->getUnitDatatable();
        }
        $data['pageTitle'] = __("All Unit");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavAllUnitMMActiveClass'] = 'mm-active';
        $data['subNavAllUnitActiveClass'] = 'active';
        $data['properties'] = $this->propertyService->getAll(false);
        return view('owner.property.all-unit-list')->with($data);
    }

    public function ownProperty(Request $request)
    {
        $data['pageTitle'] = __("Own Property");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavOwnPropertyMMActiveClass'] = 'mm-active';
        $data['subNavOwnPropertyActiveClass'] = 'active';
        $data['propertiesCount'] = $this->propertyService->getByTypeCount(PROPERTY_TYPE_OWN);
        if (getOption('app_card_data_show', 1) == 1) {
            $data['properties'] = $this->propertyService->getByType(PROPERTY_TYPE_OWN);
        }
        if ($request->ajax()) {
            return $this->propertyService->getByTypeData(PROPERTY_TYPE_OWN);
        }
        return view('owner.property.own-property-list')->with($data);
    }

    public function leaseProperty(Request $request)
    {
        $data['pageTitle'] = __("Lease Property");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavLeasePropertyMMActiveClass'] = 'mm-active';
        $data['subNavLeasePropertyActiveClass'] = 'active';
        $data['propertiesCount'] = $this->propertyService->getByTypeCount(PROPERTY_TYPE_LEASE);
        if (getOption('app_card_data_show', 1) == 1) {
            $data['properties'] = $this->propertyService->getByType(PROPERTY_TYPE_LEASE);
        }
        if ($request->ajax()) {
            return $this->propertyService->getByTypeData(PROPERTY_TYPE_LEASE);
        }
        return view('owner.property.lease-property-list')->with($data);
    }

    public function add()
    {
        if (getOwnerLimit(RULES_PROPERTY) < 1) {
            return back()->with('error',  __("Your Property Limit is Finished. Choose or Renew Package Plan"));
        }

        $data['pageTitle'] = __("Add Property");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavPropertyIndexMMActiveClass'] = 'mm-active';
        $data['subNavPropertyIndexActiveClass'] = 'active';
        return view('owner.property.add')->with($data);
    }

    public function show($id)
    {
        $data['pageTitle'] = __("Property Details");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavAllPropertyMMActiveClass'] = 'mm-active';
        $data['subNavAllPropertyActiveClass'] = 'active';

        // Get property details
        $data['property'] = $this->propertyService->getDetailsById($id);

        // Occupancy from REAL units: units with at least one active tenant (never negative, and
        // consistent with "Total Unit", which counts the unit rows — not the declared number).
        $unitIds = \App\Models\PropertyUnit::where('property_id', $data['property']->id)->pluck('id');
        $data['occupiedUnits'] = \App\Models\Tenant::whereIn('unit_id', $unitIds)->where('status', TENANT_STATUS_ACTIVE)
            ->distinct('unit_id')->count('unit_id');
        $data['activeTenants'] = \App\Models\Tenant::whereIn('unit_id', $unitIds)->where('status', TENANT_STATUS_ACTIVE)->count();
        $data['availableUnits'] = max(0, $unitIds->count() - $data['occupiedUnits']);

        // Extract unit data from JSON response
        $unitsResponse = $this->propertyService->getUnitsByPropertyId($id);
        $units = collect($unitsResponse->getData()->data);

        /**
         * 🔥 Attach images for each unit
         */
        $unitIds = $units->pluck('id')->toArray();

        // Load all images for all units in one query
        $images = \App\Models\PropertyUnitImage::whereIn('unit_id', $unitIds)
        ->select('id', 'unit_id', 'folder_name', 'file_name')
        ->get()
        ->groupBy('unit_id');
        
        // Assign relation-like structure for each unit
        $units = $units->map(function ($unit) use ($images) {
            $unitImages = $images[$unit->id] ?? collect([]);
            $unit->images = $unitImages;
            $unit->first_image = $unitImages->first();
            return $unit;
        });

        /**
         * Pagination
         */
        $perPage = 10;
        $currentPage = request()->get('page', 1);

        $paginator = new LengthAwarePaginator(
            $units->slice(($currentPage - 1) * $perPage, $perPage)->values(),
            $units->count(),
            $perPage,
            $currentPage,
            ['path' => url()->current()]
        );

        $data['units'] = $paginator;

        return view('owner.property.show', $data);
    }


    
    public function deleteUnitImage($id)
    {
        $image = PropertyUnitImage::find($id);

        if (!$image || !$image->unit || !$image->unit->property) {
            return response()->json(['status' => 'error', 'message' => 'Image or unit not found'], 404);
        }

        if ($image->unit->property->owner_user_id !== auth()->id()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        Storage::disk('public')->delete($image->folder_name . '/' . $image->file_name);

        $image->delete();

        return response()->json(['status' => 'success']);
    }

    public function edit($id)
    {
        $data['pageTitle'] = __("Edit Property");
        $data['navPropertyMMShowClass'] = 'mm-show';
        $data['subNavPropertyIndexMMActiveClass'] = 'mm-active';
        $data['subNavPropertyIndexActiveClass'] = 'active';
        $data['property'] = $this->propertyService->getById($id);;
        return view('owner.property.add')->with($data);
    }

    public function propertyInformationStore(PropertyInformationRequest $request)
    {
        return $this->propertyService->propertyInformationStore($request);
    }

    public function locationStore(LocationRequest $request)
    {
        return $this->propertyService->locationStore($request);
    }

    public function unitStore(UnitRequest $request)
    {
        return $this->propertyService->unitStore($request);
    }

    public function unitEdit(EditUnitRequest $request)
    {
        return $this->propertyService->unitEdit($request);
    }

    public function unitDelete($id)
    {
        return $this->propertyService->unitDelete($id);
    }

    public function unitDetails($id)
    {
        $unit = $this->propertyService->getUnitById($id);
        $data['unit'] = $unit['unit'];
        $data['property'] = $unit['property'];
        $data['amenities'] = $unit['amenities'] ?? ['keys' => [], 'other' => ''];
        $data['choices'] = $unit['choices'] ?? ['condition' => null, 'parking' => null];

        return $this->success($data);
    }

    public function rentChargeStore(RentChargeRequest $request)
    {
        return $this->propertyService->rentChargeStore($request);
    }

    public function imageStore(Request $request, $id)
    {
        return $this->propertyService->imageStore($request, $id);
    }

    public function imageDelete($id)
    {
        return $this->propertyService->imageDelete($id);
    }

    public function thumbnailImageUpdate(Request $request, $id)
    {
        return $this->propertyService->thumbnailImageUpdate($request, $id);
    }

    public function getPropertyInformation(Request $request)
    {
        return $this->propertyService->getPropertyInformation($request);
    }

    public function getLocation(Request $request)
    {
        return $this->propertyService->getLocation($request);
    }

    public function getUnitByPropertyId(Request $request)
    {
        return $this->propertyService->getUnitByPropertyId($request);
    }

    public function getUnitByPropertyIds(Request $request)
    {
        return $this->propertyService->getUnitByPropertyIds($request);
    }

    public function getRentCharge(Request $request)
    {
        return $this->propertyService->getRentCharge($request);
    }

    public function destroy($id)
    {
        return $this->propertyService->destroy($id);
    }

    public function getPropertyUnits(Request $request)
    {
        return $this->propertyService->getUnitsByPropertyId($request->property_id,filter_var($request->active_tenants, FILTER_VALIDATE_BOOLEAN));
    }

    public function getPropertyWithUnitsById(Request $request)
    {
        return $this->propertyService->getPropertyWithUnitsById($request->property_id);
    }
}
