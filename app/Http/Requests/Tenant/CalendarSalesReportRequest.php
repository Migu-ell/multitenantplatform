<?php

namespace App\Http\Requests\Tenant;

use App\ValueObjects\Reports\CalendarSalesPeriod;
use Illuminate\Foundation\Http\FormRequest;

class CalendarSalesReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'shop_admin';
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'in:day,month,year'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
            'year' => ['nullable', 'date_format:Y'],
            'include_refunds' => ['sometimes', 'boolean'],
        ];
    }

    public function period(): CalendarSalesPeriod
    {
        return CalendarSalesPeriod::fromInput($this->validated());
    }

    public function includesRefunds(): bool
    {
        return (bool) ($this->validated()['include_refunds'] ?? false);
    }

    protected function getRedirectUrl(): string
    {
        return route('app.sales.reports.index');
    }
}
