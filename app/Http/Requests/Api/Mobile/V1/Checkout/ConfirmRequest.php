<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Mobile\V1\Checkout;

use App\Http\Requests\Api\Mobile\V1\BaseRequest;

class ConfirmRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'phone' => [
                'required', 'string', 'max:30',
                // A guest has no account to fall back on, so the courier needs a real number.
                ...($this->user() ? [] : ['regex:/^\+?(?:[ ().-]*[0-9]){9,15}$/']),
            ],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'country' => ['required', 'string', 'max:2'],
            'delivery_notes' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['nullable', 'string'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer'],
        ];
    }
}
