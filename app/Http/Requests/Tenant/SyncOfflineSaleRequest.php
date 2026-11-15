<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\Sale;
use App\ValueObjects\Sales\OfflineSaleContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class SyncOfflineSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Sale::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'client_operation_id' => ['required', 'uuid'],
            'occurred_at' => ['sometimes', 'nullable', 'string'],
            'expected_tax_basis_points' => ['sometimes', 'required', 'integer', 'between:0,10000'],
            'payment_method' => ['required', Rule::in(['cash'])],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'amount_paid' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount_type' => ['sometimes', 'required', Rule::in(['amount', 'percent'])],
            'cart_items' => ['required', 'array', 'min:1', 'max:100'],
            'cart_items.*' => ['required', 'array:id,quantity,expected_unit_price,expected_identity_version,delivery_allocations'],
            'cart_items.*.id' => ['required', 'integer', 'min:1'],
            'cart_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'cart_items.*.delivery_allocations' => ['sometimes', 'array', 'max:100'],
            'cart_items.*.delivery_allocations.*' => ['required', 'array:delivery_id,quantity'],
            'cart_items.*.delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1'],
            'cart_items.*.delivery_allocations.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'cart_items.*.expected_unit_price' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cart_items.*.expected_identity_version' => ['sometimes', 'required', 'string', 'regex:/\Av1:[a-f0-9]{64}\z/D'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('occurred_at')) {
                return;
            }

            try {
                OfflineSaleContext::parseOccurredAt($this->input('occurred_at'));
            } catch (ValidationException $exception) {
                $validator->errors()->add('occurred_at', $exception->errors()['occurred_at'][0]);
            }
        }];
    }
}
