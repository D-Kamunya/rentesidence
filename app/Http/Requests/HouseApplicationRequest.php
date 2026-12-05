<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class HouseApplicationRequest extends FormRequest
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
        return [
            'property_unit_id' => 'required',
            'first_name' => 'required|string',
            'last_name' => 'required|string',
            'email' => 'required|email',
            'contact_number' => 'required|string',
            // Auto-booking: the lease (and the first rent) starts here. Up to 90 days ahead.
            'preferred_move_in' => 'nullable|date|after_or_equal:today|before_or_equal:' . now()->addDays(90)->toDateString(),
            // Parity with the onboarding flow: these are OPTIONAL at apply time (the owner collects
            // what's needed at move-in). Zip stays in the schema/form for ZIP-code markets — just not
            // required here (don't drop it; re-require per-market when we expand to ZIP markets).
            'permanent_address' => 'nullable|string',
            'permanent_country_id' => 'nullable|string',
            'permanent_state_id' => 'nullable|string',
            'permanent_city_id' => 'nullable|string',
            'permanent_zip_code' => 'nullable|string',
            // Internal attribution + the applicant's marketing opt-in (twin/placard sitting).
            'source' => 'nullable|in:storefront,house_hunt',
            'similar_homes_opt_in' => 'nullable|boolean',
        ];
    }

    public function messages()
    {
        return [
            'property_unit_id.required' => 'Please select unit.',
            'first_name.required' => 'First name field is required.',
            'last_name.required' => 'Last name field is required.',
            'email.required' => 'Email is required.',
            'contact_number.required' => 'Contact Number field is required.',
            'preferred_move_in.after_or_equal' => 'Choose a move-in date from today onwards.',
            'preferred_move_in.before_or_equal' => 'Choose a move-in date within the next 90 days.',
            'permanent_address.required' => 'Address field is required.',
            'permanent_country_id.required' => 'Country field is required.',
            'permanent_state_id.required' => 'State field is required.',
            'permanent_city_id.required' => 'City field is required.',
            'permanent_zip_code.required' => 'Zip Code is required.',
        ];
    }
}

