<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class ConvertQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('convert', $this->route('quotation')) ?? false;
    }

    public function rules(): array
    {
        return ['confirmed' => ['accepted'], 'amount_paid' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99']];
    }
}
