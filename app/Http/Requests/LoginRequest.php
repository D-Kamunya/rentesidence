<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\ReCaptcha;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        $user = User::where('role', USER_ROLE_ADMIN)->where('email', $this->email)->first();
        return [
            'email' => 'required',
            'password' => 'required|string',
            // Admins skip it; everyone else must answer it when it's on (a missing answer used to pass).
            'g-recaptcha-response' => (isset($user) || getOption('GOOGLE_RECAPTCHA_MAIL_STATUS', 0) != ACTIVE) ? 'nullable' : ['required', new ReCaptcha]
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array
     */
    public function messages()
    {
        return [
            'email.required' => 'Email or Phone field is required.',
            'g-recaptcha-response.required' => ReCaptcha::missingMessage(),
        ];
    }

    public function failedValidation(Validator $validator)
    {
        if ($this->header('accept') == "application/json") {
            $error = '';
            if ($validator->fails()) {
                $error = $validator->errors()->first();
            }
            return $this->validationErrorApi($validator, $error);
        } else {
            throw (new ValidationException($validator))
                ->errorBag($this->errorBag)
                ->redirectTo($this->getRedirectUrl());
        }
    }
}
