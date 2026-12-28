<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Booking of an add-on by the member. Besides the add-on it carries the terms
 * shown to the member, so nobody is charged on terms they did not confirm.
 */
class BookMemberAddonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'addon_id' => 'required|integer',
            'price' => 'required|numeric',
            'due_now' => 'required|numeric',
            'trial_granted' => 'required|boolean',
            'first_billing_date' => 'required|date_format:Y-m-d',
        ];
    }
}
