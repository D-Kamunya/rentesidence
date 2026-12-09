<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UnitRequest extends FormRequest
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
            'multiple.unit_name.*' => 'required',
            'multiple.bedroom.*' => 'required',
            'multiple.bath.*' => 'required',
            'multiple.kitchen.*' => 'required',
            'multiple.amenity_keys' => 'nullable|array',
            'multiple.amenity_keys.*' => 'nullable|array',
            'multiple.amenity_keys.*.*' => 'string|max:40',
            'multiple.amenities_other.*' => 'nullable|string|max:300',
            'multiple.condition.*' => 'nullable|string|max:191',
            'multiple.parking.*' => 'nullable|string|max:191',
        ];
    }
}
