<?php

namespace App\Services;

use App\Models\InvoiceType;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\DB;

class InvoiceTypeService
{
    use ResponseTrait;

    public function getAll()
    {
        ensureOwnerDefaults(auth()->id(), InvoiceType::class, 'setOwnerInvoiceType');

        return InvoiceType::where('owner_user_id', auth()->id())->get();
    }

    public function store($request)
    {
        DB::beginTransaction();
        try {
            $id = $request->get('id', '');
            if ($id != '') {
                // SECURITY: own types only (a posted id used to take over another owner's type + tax).
                $invoiceType = InvoiceType::where('owner_user_id', auth()->id())->findOrFail($request->id);
            } else {
                $invoiceType = new InvoiceType();
            }
            $invoiceType->name = $request->name;
            $invoiceType->tax = $request->tax;
            $invoiceType->owner_user_id = auth()->id();
            $invoiceType->status = $request->status ?? ACTIVE;
            $invoiceType->save();
            DB::commit();
            
            // Fetch all invoice types for the current user
            $invoiceTypes = InvoiceType::where('owner_user_id', auth()->id())
                ->where('status', ACTIVE)
                ->orderBy('name')
                ->get();
            
            $message = $request->id ? __(UPDATED_SUCCESSFULLY) : __(CREATED_SUCCESSFULLY);
            
            // Return the data needed for the frontend
            return $this->success([
                'invoiceTypes' => $invoiceTypes,
                'newInvoiceType' => $invoiceType
            ], $message);
            
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }

    public function delete($id)
    {
        DB::beginTransaction();
        try {
            $invoiceType = InvoiceType::where('owner_user_id', auth()->id())->findOrFail($id);

            if ((int) $invoiceType->is_default === 1) {
                DB::rollBack();
                return $this->error([], __('Default invoice types cannot be deleted.'));
            }

            $invoiceType->delete();
            DB::commit();
            $message = __(DELETED_SUCCESSFULLY);
            return $this->success([], $message);
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }
}
