<?php

namespace App\Http\Requests\Tenant;

use App\Models\RmaClaim;
use App\Models\SaleItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRmaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', RmaClaim::class) ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'sale_item_id' => ['required', 'integer', Rule::exists(SaleItem::class, 'id')],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:2000'],
            'warranty_verified' => ['accepted'],
        ];

        if (! RmaClaim::intakeReady()) {
            return $rules;
        }

        return $rules + [
            'warranty_verification_notes' => ['required', 'string', 'max:2000'],
            'claimant_name' => ['nullable', 'string', 'max:255'],
            'claimant_contact' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'intake_notes' => ['nullable', 'string', 'max:2000'],
            'submission_uuid' => ['required', 'uuid'],
        ];
    }

    public function after(): array
    {
        if (! RmaClaim::intakeReady()) {
            return [];
        }

        return [
            function (Validator $validator): void {
                $notes = $this->input('warranty_verification_notes');
                if (! is_string($notes) || trim($notes) === '') {
                    $validator->errors()->add('warranty_verification_notes', 'Describe the purchase and supplier warranty check.');
                }
                $serial = $this->input('serial_number');
                if (is_string($serial) && trim($serial) !== '' && (int) $this->input('quantity') !== 1) {
                    $validator->errors()->add('quantity', 'A serial number can be filed for one unit only.');
                }
            },
        ];
    }
}
