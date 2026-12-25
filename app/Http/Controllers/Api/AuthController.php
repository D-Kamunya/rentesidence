<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\EmailTemplate;
use App\Models\Owner;
use App\Models\Package;
use App\Models\User;
use App\Services\SmsMail\MailService;
use App\Services\UserEmailVerifyService;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    use SendsPasswordResetEmails;
    use ResponseTrait;

    // The inherited mobile app's owner sign-up + OTP routes were removed 2026-12-25: Centresidence has no
    // native app, and that path skipped every sign-up guard (no trap field, no reCAPTCHA, no password, no
    // admin notice) while still granting the welcome SMS. Owners sign up on the website only.

    public function login(LoginRequest $request)
    {
        try {
            $field = 'email';
            if (filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
                $field = 'email';
            } elseif (is_numeric($request->input('email'))) {
                $field = 'contact_number';
            }

            if (auth()->attempt([$field => $request->email, 'password' => $request->password])) {
                $user = auth()->user();
                if (app(UserEmailVerifyService::class)->neverOpened($user)) {
                    app(UserEmailVerifyService::class)->open($user);
                }
                if (isset($user) && ($user->status == USER_STATUS_INACTIVE)) {
                    throw new Exception(__('Your account is inactive. Please contact with admin'));
                } elseif (isset($user) && ($user->status == USER_STATUS_DELETED)) {
                    throw new Exception(__('Your account has been deleted.'));
                } elseif (isset($user) && ($user->status == USER_STATUS_ACTIVE)) {
                    if (isset($user) && ($user->role == USER_ROLE_TENANT)) {
                        if (!is_null($user->tenant->property_id) && !is_null($user->tenant->property_id)) {
                            $response['access_token'] = $user->createToken(Str::random(40))->accessToken;
                            $response['user'] = $user->only(['id', 'first_name', 'last_name', 'email', 'contact_number', 'role', 'owner_user_id']);
                            $response['user']['image'] = $user->image;
                            $message = __(LOGIN_SUCCESSFUL);
                        } else {
                            throw new Exception(__('Your account is inactive. Please contact with admin'));
                        }
                    } else {
                        $response['access_token'] = $user->createToken(Str::random(40))->accessToken;
                        $response['user'] = $user->only(['id', 'first_name', 'last_name', 'email', 'contact_number', 'role', 'owner_user_id']);
                        $response['user']['image'] = $user->image;
                        $message = __(LOGIN_SUCCESSFUL);
                    }
                }
                return $this->success($response, $message);
            } else {
                throw new Exception(__('Email or password is incorrect'));
            }
        } catch (Exception $e) {
            return $this->error([], $e->getMessage());
        }
    }

    public function forgotPassword(Request $request)
    {
        try {
            if (env('MAIL_STATUS') == ACTIVE && env('MAIL_USERNAME')) {
                $this->validateEmail($request);
                $response = $this->broker()->sendResetLink(
                    $this->credentials($request)
                );
                $response == Password::RESET_LINK_SENT
                    ? $this->sendResetLinkResponse($request, $response)
                    : $this->sendResetLinkFailedResponse($request, $response);
                return $this->success([], __($response));
            } else {
                throw new Exception(__('Mail credentials is off now. Please try again later'));
            }
        } catch (Exception $e) {
            return $this->error([], $e->getMessage());
        }
    }
}
