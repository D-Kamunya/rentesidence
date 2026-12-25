<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Facades\Http;

class ReCaptcha implements Rule
{
    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct()
    {
        //
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        // Switched off: nothing to check. (Callers add 'required' when it's on: this rule alone is
        // skipped by the validator when the field is missing, which is how bots used to get past it.)
        if (getOption('GOOGLE_RECAPTCHA_MAIL_STATUS', 0) != ACTIVE) {
            return true;
        }
        if (! is_string($value) || $value === '') {
            return false;
        }
        try {
            $response = Http::timeout(8)->asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret'   => getOption('GOOGLE_RECAPTCHA_SECRET'),
                'response' => $value,
                'remoteip' => request()->ip(),
            ]);

            return (bool) ($response->json('success') ?? false);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('reCAPTCHA check failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        return 'The recaptcha is required.';
    }
}
