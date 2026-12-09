<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EditUnitRequest extends FormRequest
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
            'property_id' => 'required',
            'unit_name' => 'required',
            'bedroom' => 'required',
            'bath' => 'required',
            'kitchen' => 'required',
            'amenity_keys' => 'nullable|array',
            'amenity_keys.*' => 'string|max:40',
            'amenities_other' => 'nullable|string|max:300',
            'condition' => 'nullable|string|max:191',
            'parking' => 'nullable|string|max:191',
        ];
    }
}
