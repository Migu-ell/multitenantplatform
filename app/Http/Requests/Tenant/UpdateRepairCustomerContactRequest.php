<?php

namespace App\Http\Requests\Tenant;

class UpdateRepairCustomerContactRequest extends StoreCustomerRequest
{
    public function authorize(): bool
    {
        $repairJob = $this->route('repairJob');
        $customer = $this->route('customer');

        return $repairJob !== null && $customer !== null
            && (int) $repairJob->customer_id === (int) $customer->getKey()
            && ($this->user()?->can('update', $repairJob) ?? false)
            && ($this->user()?->can('update', $customer) ?? false);
    }

    public function rules(): array
    {
        return parent::rules() + ['address' => ['nullable', 'string', 'max:255']];
    }
}
