<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoadBeInLocationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization is handled in the controller via the GymPolicy.
        return true;
    }

    public function rules(): array
    {
        return [
            // Optional: falls back to the stored key.
            'api_key' => 'nullable|string|max:255',
        ];
    }
}
