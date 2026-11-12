<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Domain\Common\Models\Address;
use App\Models\Customer;
use Illuminate\Http\Request;

final class CheckoutDestinationResolver
{
    /**
     * Resolve the shipping destination that checkout will actually use.
     *
     * Saved address first, then the submitted shipping country, then the
     * checkout payload captured in the session. It never trusts ?country= or a
     * stale display-only market session.
     *
     * @return array{country:string,province?:string,city?:string,zip?:string}
     */
    public function resolve(Request $request, ?Customer $customer): array
    {
        $addressId = $request->integer('address_id');

        if ($customer && $addressId) {
            $address = Address::query()
                ->where('customer_id', $customer->id)
                ->find($addressId);

            if ($address) {
                return $this->fromArray($address->toArray());
            }
        }

        $submittedCountry = strtoupper(trim((string) $request->input('country', '')));
        if ($submittedCountry !== '') {
            return $this->fromArray([
                'country' => $submittedCountry,
                'state' => $request->input('state'),
                'city' => $request->input('city'),
                'postal_code' => $request->input('postal_code'),
            ]);
        }

        $checkoutPayload = (array) session('request_body', []);
        $payloadCountry = strtoupper(trim((string) ($checkoutPayload['country'] ?? '')));
        if ($payloadCountry !== '') {
            return $this->fromArray([
                'country' => $payloadCountry,
                'state' => $checkoutPayload['state'] ?? null,
                'city' => $checkoutPayload['city'] ?? null,
                'postal_code' => $checkoutPayload['postal_code'] ?? null,
            ]);
        }

        throw new CheckoutQuoteException('Shipping country is required.');
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array{country:string,province?:string,city?:string,zip?:string}
     */
    private function fromArray(array $address): array
    {
        $country = strtoupper(trim((string) ($address['country'] ?? '')));

        if ($country === '') {
            throw new CheckoutQuoteException('Shipping country is required.');
        }

        $province = $address['province'] ?? $address['state'] ?? null;
        $zip = $address['zip'] ?? $address['postal_code'] ?? null;

        return array_filter([
            'country' => $country,
            'province' => $province !== null && $province !== '' ? (string) $province : null,
            'city' => isset($address['city']) && $address['city'] !== '' ? (string) $address['city'] : null,
            'zip' => $zip !== null && $zip !== '' ? (string) $zip : null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
