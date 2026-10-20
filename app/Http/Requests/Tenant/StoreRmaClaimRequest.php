<?php

namespace App\Http\Requests\Tenant;

use App\Models\RmaClaim;
use App\Models\SaleItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreRmaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', RmaClaim::class) ?? false;
    }

    public function rules(): array
    {
        $retiredRules = [
            'warranty_verification_notes' => ['nullable', 'string', 'max:2000'],
            'claimant_name' => ['nullable', 'string', 'max:255'],
            'claimant_contact' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'intake_notes' => ['nullable', 'string', 'max:2000'],
        ];
        $rules = [
            'sale_item_id' => ['required', 'integer', Rule::exists(SaleItem::class, 'id')],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:2000'],
            'warranty_verified' => ['accepted'],
        ] + array_fill_keys(array_keys($retiredRules), ['prohibited', 'nullable', 'string']);

        if (! RmaClaim::intakeReady()) {
            return $rules;
        }

        $rules['submission_uuid'] = ['required', 'uuid'];
        $submissionUuid = $this->input('submission_uuid');
        if (is_string($submissionUuid) && Str::isUuid(trim($submissionUuid))
            && RmaClaim::where('submission_uuid', Str::lower(trim($submissionUuid)))
                ->where('created_by', $this->user()->getAuthIdentifier())->exists()) {
            // Legacy fields can authenticate an existing retry, never create a claim.
            // The action still verifies the original actor and complete payload hash.
            $rules = array_replace($rules, $retiredRules);
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['prohibited' => 'This field is no longer used for new claims. Reload the form and put relevant details in Issue and notes.'];
    }
}
