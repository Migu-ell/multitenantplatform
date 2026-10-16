<?php

namespace App\Http\Requests\Tenant;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveRmaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('claim')) ?? false;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['rejected', 'refunded', 'replaced'])],
            'refund_amount' => ['required_if:decision,refunded', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'replacement_product_id' => ['required_if:decision,replaced', 'nullable', 'integer', Rule::exists(Product::class, 'id')->where('is_active', true)->where('tracks_stock', true)],
            'resolution_notes' => ['required', 'string', 'max:2000'],
        ];
    }
}
