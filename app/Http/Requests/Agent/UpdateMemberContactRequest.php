<?php

namespace App\Http\Requests\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Contact data an agent may change for a member.
 *
 * Stricter than the portal form on purpose: an agent that hallucinates an
 * empty value must not wipe master data. A given field must hold a value;
 * emptying one is only possible by naming it in `clear`, and only for the
 * optional fields. Address, postal code, city and country cannot be emptied.
 */
class UpdateMemberContactRequest extends FormRequest
{
    /**
     * Countries the member form of the portal offers.
     */
    public const COUNTRIES = ['DE', 'AT', 'CH'];

    /**
     * Fields an agent may empty, and only by naming them in `clear`.
     */
    public const CLEARABLE = ['phone', 'address_addition', 'emergency_contact_name', 'emergency_contact_phone'];

    /**
     * Digits with an optional leading +, spaces, slashes, dots, dashes and
     * brackets; 4 to 20 characters as in the portal.
     */
    private const PHONE = 'regex:/^\+?[0-9][0-9 ()\/.\-]{3,19}$/';

    public function authorize(): bool
    {
        // The token and its ability are checked by AuthenticateAgent.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirm' => ['nullable', 'boolean'],
            'phone' => ['sometimes', 'filled', 'string', 'max:20', self::PHONE],
            'address' => ['sometimes', 'filled', 'string', 'max:255'],
            'address_addition' => ['sometimes', 'filled', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'filled', 'string', $this->postalCodePattern()],
            'city' => ['sometimes', 'filled', 'string', 'max:100'],
            'country' => ['sometimes', 'filled', Rule::in(self::COUNTRIES)],
            'emergency_contact_name' => ['sometimes', 'filled', 'string', 'max:255'],
            'emergency_contact_phone' => ['sometimes', 'filled', 'string', 'max:20', self::PHONE],
            'clear' => ['sometimes', 'array'],
            'clear.*' => ['string', 'distinct', Rule::in(self::CLEARABLE)],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                foreach ((array) $this->input('clear', []) as $field) {
                    if (is_string($field) && $this->has($field)) {
                        $validator->errors()->add('clear', "{$field} is given a value and cleared at once.");
                    }
                }
            },
        ];
    }

    /**
     * Five digits in Germany, four in Austria and Switzerland.
     */
    private function postalCodePattern(): string
    {
        return match ($this->input('country')) {
            'DE' => 'regex:/^[0-9]{5}$/',
            'AT', 'CH' => 'regex:/^[0-9]{4}$/',
            default => 'regex:/^[0-9]{4,5}$/',
        };
    }
}
