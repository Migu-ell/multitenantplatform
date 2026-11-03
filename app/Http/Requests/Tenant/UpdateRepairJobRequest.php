<?php

namespace App\Http\Requests\Tenant;

use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRepairJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        $job = RepairJob::findOrFail($this->route('repair_job'));

        return $this->user()?->can('update', $job) ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'status' => ['required', Rule::in(['pending', 'in_progress', 'released', 'completed'])],
            'technician_notes' => ['nullable', 'string'],
        ];

        if ($this->user()->role === 'technician') {
            return $rules;
        }

        return $rules + [
            'customer_id' => ['nullable', Rule::exists(Customer::class, 'id')],
            'technician_id' => ['nullable', Rule::exists(User::class, 'id')->where('role', 'technician')],
            'device' => ['required', 'string', 'max:150'],
            'issue_description' => ['nullable', 'string'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
