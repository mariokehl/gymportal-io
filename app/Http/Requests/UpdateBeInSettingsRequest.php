<?php

namespace App\Http\Requests;

use App\Models\GymBeInIntegration;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBeInSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization is handled in the controller via the GymPolicy.
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'enabled' => $this->boolean('enabled'),
        ]);
    }

    public function rules(): array
    {
        return [
            'enabled' => 'required|boolean',
            // Optional on update: an empty value keeps the stored key.
            'api_key' => 'nullable|string|max:255',
            'location_id' => 'nullable|string|max:64|required_if:enabled,true',
            'pod_id' => 'nullable|string|max:64',
            // Empty leaves it to be-in (5 minutes).
            'validity_minutes' => 'nullable|numeric|decimal:0,2|min:'.GymBeInIntegration::MIN_VALIDITY_MINUTES.'|max:'.GymBeInIntegration::MAX_VALIDITY_MINUTES,
        ];
    }

    public function messages(): array
    {
        return [
            'location_id.required_if' => 'Bitte wählen Sie einen be-in-Standort aus.',
            'validity_minutes.min' => 'Die Gültigkeit muss mindestens :min Minuten betragen.',
            'validity_minutes.decimal' => 'Die Gültigkeit darf höchstens zwei Nachkommastellen haben.',
            'validity_minutes.max' => 'Die Gültigkeit darf höchstens :max Minuten betragen.',
        ];
    }
}
