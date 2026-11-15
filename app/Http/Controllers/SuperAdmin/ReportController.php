<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Actions\Reports\BuildTenantActivityReport;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function index(Request $request, BuildTenantActivityReport $report)
    {
        $filters = $this->filters($request);
        if (! filled($filters['tenant_id'] ?? null)) {
            return $this->directory($filters, $report);
        }
        $selectedTenant = Tenant::withTrashed()->findOrFail($filters['tenant_id']);
        $query = $report->query($filters);
        $statusCounts = DB::connection('central')->query()
            ->fromSub((clone $query)->select('tenant_id', 'status')->distinct(), 'matching_tenants')
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $eventCounts = (clone $query)->selectRaw('event_type, COUNT(*) AS total')->groupBy('event_type')->pluck('total', 'event_type');
        $outcomeCounts = (clone $query)->selectRaw('outcome, COUNT(*) AS total')->whereNotNull('outcome')->groupBy('outcome')->pluck('total', 'outcome');
        $activityLogs = $report->ordered($query, $filters)
            ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString()
            ->through(fn (object $row): array => $report->record($row));

        return view('super-admin.reports.index', [
            'activityLogs' => $activityLogs,
            'filters' => $filters,
            'selectedTenant' => $selectedTenant,
            'statusCounts' => $statusCounts,
            'eventCounts' => $eventCounts,
            'outcomeCounts' => $outcomeCounts,
            'totalTenants' => (int) $statusCounts->sum(),
            'activeTenants' => $statusCounts->get('active', 0),
            'inactiveTenants' => $statusCounts->get('inactive', 0),
        ]);
    }

    private function directory(array $filters, BuildTenantActivityReport $report)
    {
        // Include shops with no matching events, unless an activity filter is applied.
        $summary = $report->query(array_diff_key($filters, ['q' => true]))
            ->select('tenant_id')->selectRaw('COUNT(*) AS activity_count, MAX(occurred_at) AS last_activity_at')
            ->groupBy('tenant_id');
        $tenants = Tenant::withTrashed()->leftJoinSub($summary, 'activity_summary', function ($join): void {
            $join->on('activity_summary.tenant_id', '=', 'tenants.id');
        })->select('tenants.*', 'activity_summary.activity_count', 'activity_summary.last_activity_at')
            ->when(filled($filters['status'] ?? null), fn ($query) => $query->where('tenants.status', $filters['status']))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $search = '%'.addcslashes(trim($filters['q']), '%_\\').'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('tenants.shop_name', 'like', $search)->orWhere('tenants.owner_name', 'like', $search)
                        ->orWhere('tenants.email', 'like', $search)->orWhere('tenants.id', 'like', $search);
                });
            });
        if (collect($filters)->only(['event_type', 'actor_role', 'outcome', 'date_from', 'date_to'])->contains(fn ($value) => filled($value))) {
            $tenants->whereNotNull('activity_summary.tenant_id');
        }
        $tenants = $tenants->orderBy('last_activity_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('tenants.shop_name')->orderBy('tenants.id')
            ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString();

        return view('super-admin.reports.tenants', compact('tenants', 'filters'));
    }

    public function export(Request $request, BuildTenantActivityReport $report)
    {
        $filters = $this->filters($request);
        $query = $report->ordered($report->query($filters), $filters);

        return response()->streamDownload(function () use ($query, $report): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'Occurred at (Asia/Manila)', 'Tenant ID', 'Shop', 'Owner', 'Email', 'Phone', 'Domains',
                'Current tenant status', 'Requested status', 'Category', 'Activity', 'Details',
                'Attempt ID', 'Attempt number', 'Run generation', 'Workflow', 'Current run state',
                'Last recorded stage', 'Error code',
                'Staff ID', 'Staff member', 'Staff role', 'Action outcome', 'Affected records and changes', 'Targeted records',
            ], ',', '"', '');
            foreach ($query->lazy(500) as $row) {
                $log = $report->record($row);
                $cells = [
                    $log['occurred_at']->format('Y-m-d H:i:s'), $log['tenant_id'], $log['tenant_name'],
                    $log['owner_name'], $log['email'], $log['phone_number'], $log['domains'],
                    $log['status'], $log['requested_status'], $log['type_label'], $log['action'], $log['details'],
                    $log['attempt_id'], $log['attempt_number'], $log['run_generation'], $log['workflow_label'],
                    $log['run_state'], $log['stage_label'], $log['error_code'],
                    $log['actor_id'], $log['actor_name'], $log['actor_role'], $log['outcome'],
                    collect($log['activity_records'])->map(function (array $record): string {
                        $fields = collect($record['fields'])->map(fn (array $change, string $field): string => $field.': '.json_encode($change['before']).' -> '.json_encode($change['after']))->implode('; ');

                        return $record['type'].' #'.$record['id'].' '.$record['operation'].($fields ? ' ('.$fields.')' : '');
                    })->implode(' | '),
                    collect($log['activity_references'])->map(fn (string $id, string $type): string => $type.' #'.$id)->implode('; '),
                ];
                fputcsv($output, array_map($this->csvCell(...), $cells), ',', '"', '');
            }
            fclose($output);
        }, 'tenant-activity-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'tenant_id' => ['nullable', 'string', Rule::exists('central.tenants', 'id')],
            'status' => ['nullable', Rule::in(BuildTenantActivityReport::STATUSES)],
            'event_type' => ['nullable', Rule::in(array_keys(BuildTenantActivityReport::TYPES))],
            'actor_role' => ['nullable', Rule::in(['shop_admin', 'cashier', 'technician', 'inventory_clerk'])],
            'outcome' => ['nullable', Rule::in(['completed', 'failed', 'validation_failed', 'queued'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'per_page' => ['nullable', Rule::in(['10', '15', '25', '50'])],
        ]);
    }

    private function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/\A[\s\x00-\x1F]*[=+@-]/u', $text) ? "'".$text : $text;
    }
}
