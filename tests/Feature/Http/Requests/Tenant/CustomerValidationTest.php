<?php

use App\Http\Requests\Tenant\StoreCustomerRequest;
use App\Http\Requests\Tenant\UpdateCustomerRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;

function validateCustomerPayload(FormRequest $request, array $overrides = []): LaravelValidator
{
    return Validator::make(
        array_merge([
            'name' => 'Maria Santos',
            'email' => 'maria.santos@example.com',
            'contact_number' => '09171234567',
        ], $overrides),
        $request->rules(),
        $request->messages(),
    );
}

it('accepts an optional or normalized Philippine mobile number for customer create and update', function (?string $contactNumber): void {
    foreach ([new StoreCustomerRequest, new UpdateCustomerRequest] as $request) {
        $validator = validateCustomerPayload($request, ['contact_number' => $contactNumber]);

        expect($validator->passes())->toBeTrue();
    }
})->with([
    'omitted value' => null,
    'normalized mobile' => '09171234567',
]);

it('rejects customer mobile numbers that remain outside canonical storage format', function (string $contactNumber): void {
    foreach ([new StoreCustomerRequest, new UpdateCustomerRequest] as $request) {
        $validator = validateCustomerPayload($request, [
            'contact_number' => $contactNumber,
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->first('contact_number'))
            ->toBe('Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.');
    }
})->with([
    'unnormalized international prefix' => '+639171234567',
    'missing leading zero' => '9171234567',
    'too short' => '0917123456',
    'too long' => '091712345678',
    'unnormalized spaces' => '0917 123 4567',
    'contains letters' => '0917123456A',
    'non ASCII digits' => '09١٧١٢٣٤٥٦٧',
]);

it('requires a syntactically valid customer email when one is supplied', function (): void {
    foreach ([new StoreCustomerRequest, new UpdateCustomerRequest] as $request) {
        $invalidEmail = validateCustomerPayload($request, [
            'email' => 'not-an-email',
        ]);
        $emptyEmail = validateCustomerPayload($request, [
            'email' => null,
        ]);

        expect($invalidEmail->fails())->toBeTrue()
            ->and($invalidEmail->errors()->first('email'))->toBe('Enter a valid email address.')
            ->and($emptyEmail->passes())->toBeTrue();
    }
});
