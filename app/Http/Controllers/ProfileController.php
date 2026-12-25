<?php

namespace App\Http\Controllers;

use App\Models\FileManager;
use App\Models\Owner;
use App\Models\Tenant;
use App\Models\TenantDetails;
use App\Models\User;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class ProfileController extends Controller
{
    use ResponseTrait;
    public function myProfile()
    {
        $data['pageTitle'] = __('My Profile');
        if (auth()->user()->role == USER_ROLE_OWNER) {
            $data['owner'] = Owner::query()
                ->leftJoin('file_managers', 'owners.logo_id', '=', 'file_managers.id')
                ->where('user_id', auth()->id())
                ->select(['owners.print_name', 'owners.print_address', 'owners.print_contact', 'file_managers.folder_name', 'file_managers.file_name'])
                ->first();

            // Plug-and-play: pre-fill the Print Details form with the owner's own profile
            // (name + phone) when they haven't customised it, so invoices never default to the
            // platform with a blank contact. Saving persists these; the owner can edit anytime.
            if ($data['owner']) {
                [$data['owner']->print_name, $data['owner']->print_address, $data['owner']->print_contact] =
                    effectiveOwnerPrintDetails(
                        $data['owner']->print_name,
                        $data['owner']->print_address,
                        $data['owner']->print_contact,
                        auth()->user()
                    );
            }
        }

        if (auth()->user()->role == USER_ROLE_TENANT) {
            $data['tenant'] = Tenant::where('user_id', auth()->id())->first();
            // A freshly-onboarded tenant may have no tenant_details row yet — hand the view an
            // empty model so the profile fields render blank instead of throwing "…on null".
            $data['details'] = TenantDetails::where('tenant_id', optional($data['tenant'])->id)->first()
                ?? new TenantDetails();
        }
        return view('common.profile.my-profile', $data);
    }

    public function profileUpdate(Request $request)
    {
        $authId = auth()->id();
        $request->validate([
            'first_name' => 'required|max:191',
            'last_name' => 'required|max:191',
            'email' => 'required|email|max:191|unique:users,email,' . $authId,
            'contact_number' => ['bail', 'numeric', new \App\Rules\PhoneNotTaken(is_numeric($authId) ? (int) $authId : null)],
        ]);

        try {
            DB::beginTransaction();
            $user = User::find($authId);
            $user->first_name = $request->first_name;
            $user->last_name = $request->last_name;
            $user->contact_number = $request->contact_number;
            $user->date_of_birth = $request->date_of_birth;
            $user->nid_number = $request->nid_number;
            $user->email = $request->email;

            $user->save();
            $emailChanged = $user->wasChanged('email');
            if (auth()->user()->role == USER_ROLE_OWNER) {
                $owner = Owner::where('user_id', auth()->id())->first();
                $owner->print_name = $request->print_name;
                $owner->print_address = $request->print_address;
                $owner->print_contact = $request->print_contact;
                $owner->save();

                if ($request->hasFile('print_logo')) {
                    $existFile = FileManager::where('origin_type', 'App\Models\Owner')->where('id', $owner->logo_id)->first();
                    if ($existFile) {
                        $existFile->removeFile();
                        $upload = $existFile->updateUpload($existFile->id, 'Owner', $request->print_logo);
                    } else {
                        $newFile = new FileManager();
                        $upload = $newFile->upload('Owner', $request->print_logo);
                    }

                    if ($upload['status']) {
                        $owner->logo_id =  $upload['file']->id;
                        $owner->save();
                        $upload['file']->origin_id = $owner->id;
                        $upload['file']->origin_type = "App\Models\Owner";
                        $upload['file']->save();
                    } else {
                        throw new Exception($upload['message']);
                    }
                }
            }
            if (auth()->user()->role == USER_ROLE_TENANT) {
                $tenant = Tenant::where('user_id', auth()->id())->first();
                $tenant->job = $request->job;
                $tenant->family_member = $request->family_member;
                $tenant->age = $request->age;
                $tenant->save();

                $details = TenantDetails::where('tenant_id', $tenant->id)->first();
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
            }
            /*File Manager Call upload*/
            if ($request->hasFile('image')) {
                $new_file = FileManager::where('origin_type', 'App\Models\User')->where('origin_id', $user->id)->first();

                if ($new_file) {
                    $new_file->removeFile();
                    $upload = $new_file->updateUpload($new_file->id, 'User', $request->image);
                } else {
                    $new_file = new FileManager();
                    $upload = $new_file->upload('User', $request->image);
                }

                if ($upload['status']) {
                    $upload['file']->origin_id = $user->id;
                    $upload['file']->origin_type = "App\Models\User";
                    $upload['file']->save();
                } else {
                    throw new Exception($upload['message']);
                }
            }
            DB::commit();
            if ($emailChanged) {
                app(\App\Services\UserEmailVerifyService::class)->send($user->refresh());
            }
        } catch (\Throwable $e) {
            DB::rollback();
            // Was flashing errors as 'success' (green) — surface them as errors instead.
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->back()->with('success', __('Updated Successfully'));
    }

    public function changePassword()
    {
        $data['pageTitle'] = __('Change Password');
        return view('common.profile.change-password', $data);
    }

    public function changePasswordUpdate(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            // Force a genuinely new password — reusing the current one defeats the first-login change.
            'password' => 'required|confirmed|min:6|different:current_password'
        ], [
            'password.different' => __('Your new password must be different from your current one.'),
        ]);

        $hashedPassword = Auth::user()->password;
        if (Hash::check($request->current_password, $hashedPassword)) {
            $user = User::find(Auth::id());
            // Capture BEFORE saving: a forced first-login change lands the user on
            // their dashboard; a voluntary change from Profile stays on the page.
            $wasForced = (int) $user->must_change_password === 1;
            $user->password = Hash::make($request->password);
            $user->must_change_password = 0; // first-login requirement satisfied
            $user->save();

            if ($wasForced) {
                $dashboard = $this->dashboardRouteForRole($user->role);
                if ($dashboard) {
                    return redirect()->route($dashboard)->with('success', __('Updated Successfully'));
                }
            }
            return redirect()->back()->with('success', __('Updated Successfully'));
        } else {
            return redirect()->back()->with('error', 'Current password does not matched!');
        }
    }

    /** Map a user role to its dashboard route name (mirrors LoginController). */
    private function dashboardRouteForRole($role): ?string
    {
        return match ((int) $role) {
            USER_ROLE_OWNER           => 'owner.dashboard',
            USER_ROLE_TENANT          => 'tenant.dashboard',
            USER_ROLE_MAINTAINER      => 'maintainer.dashboard',
            USER_ROLE_ADMIN           => 'admin.dashboard',
            USER_ROLE_AFFILIATE       => 'affiliate.dashboard',
            USER_ROLE_FINANCE_PARTNER => 'finance-partner.dashboard',
            default                   => null,
        };
    }

    public function deleteMyAccount(Request $request)
    {
        $request->validate([
            'email' => 'email|required',
            'password' => 'required'
        ]);

        DB::beginTransaction();
        try {
            $authUser = Auth::user();
            if (!Hash::check($request->password, $authUser->password) || $authUser->email != $request->email) {
                throw new Exception(__('Information does not matched!'));
            }
            if ($authUser->role == USER_ROLE_ADMIN || $authUser->role == USER_ROLE_OWNER) {
                throw new Exception(__('This is admin account'));
            }
            $user = User::find($authUser->id);
            $user->status = USER_STATUS_DELETED;
            $user->save();
            DB::commit();
            auth()->logout();
            return $this->success([], __('Account Deleted Successfully'));
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([],  $message);
        }
    }
}
