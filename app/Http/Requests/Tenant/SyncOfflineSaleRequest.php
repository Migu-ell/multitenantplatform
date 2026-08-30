<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'payment_method' => ['required', Rule::in(['cash'])],
            'amount_paid' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cart_items' => ['required', 'array', 'min:1', 'max:100'],
            'cart_items.*' => ['required', 'array:id,quantity,expected_unit_price'],
            'cart_items.*.id' => ['required', 'integer', 'min:1'],
            'cart_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'cart_items.*.expected_unit_price' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];
    }
}
