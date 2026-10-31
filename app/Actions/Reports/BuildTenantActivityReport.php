<?php

declare(strict_types=1);

namespace App\Actions\Reports;

use App\Enums\ProvisioningErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BuildTenantActivityReport
{
    public const TIME_ZONE = 'Asia/Manila';

    public const TYPES = [
        'account' => 'Tenant account',
        'provisioning' => 'Provisioning',
        'schema' => 'Schema verification',
        'authentication' => 'Security changes',
        'sales' => 'Sales',
        'inventory' => 'Inventory',
        'quotations' => 'Quotations',
        'repairs' => 'Repairs',
        'staff' => 'Staff accounts',
        'customers' => 'Customer records',
        'warranty' => 'Warranty and RMA',
        'imports' => 'Import requests',
        'forecasting' => 'Demand forecasts',
        'settings' => 'Shop settings',
    ];

    public const STATUSES = ['pending', 'provisioning', 'active', 'inactive', 'failed'];

    public function query(array $filters): Builder
    {
        $events = $this->eventQuery($filters, 'account', 'registered', 'Tenant registered', 'tenants.created_at');
        $events->unionAll($this->eventQuery($filters, 'account', 'updated', 'Tenant record last saved', 'tenants.updated_at')
            ->whereColumn('tenants.updated_at', '>', 'tenants.created_at'));

        foreach ([
            'created_at' => ['requested', 'Provisioning requested'],
            'claimed_at' => ['started', 'Provisioning started'],
            'database_created_at' => ['database', 'Workspace database created'],
            'migrated_at' => ['migrated', 'Workspace schema migrated'],
            'runtime_granted_at' => ['access', 'Workspace access configured'],
            'admin_created_at' => ['administrator', 'Shop administrator created'],
            'data_copied_at' => ['copied', 'Legacy data copied'],
            'verified_at' => ['verified', 'Workspace verified'],
            'completed_at' => ['completed', 'Provisioning run completed'],
            'failed_at' => ['failed', 'Provisioning failed'],
        ] as $column => [$code, $label]) {
            $events->unionAll($this->eventQuery($filters, 'provisioning', $code, $label, 'attempts.'.$column));
        }
        $events->unionAll($this->eventQuery($filters, 'schema', 'schema', 'Latest schema verification', 'deployments.verified_at'));
        $events->unionAll($this->activityQuery($filters));

        $query = DB::connection('central')->query()->fromSub($events, 'activity');
        if (filled($filters['event_type'] ?? null)) {
            $query->where('event_type', $filters['event_type']);
        }
        if (filled($filters['actor_role'] ?? null)) {
            $query->where('actor_role', $filters['actor_role']);
        }
        if (filled($filters['outcome'] ?? null)) {
            $query->where('outcome', $filters['outcome']);
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->where('occurred_at', '>=', CarbonImmutable::parse($filters['date_from'], self::TIME_ZONE)->startOfDay()->utc());
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('occurred_at', '<', CarbonImmutable::parse($filters['date_to'], self::TIME_ZONE)->addDay()->startOfDay()->utc());
        }
        if (filled($filters['q'] ?? null)) {
            $search = '%'.addcslashes(trim($filters['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($search): void {
                foreach (['tenant_id', 'tenant_name', 'owner_name', 'email', 'domains', 'action', 'actor_name', 'actor_role', 'attempt_id', 'run_state', 'stage', 'error_code'] as $column) {
                    $query->orWhere($column, 'like', $search);
                }
            });
        }

        return $query;
    }

    public function ordered(Builder $query, array $filters): Builder
    {
        $direction = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';

        return $query->orderBy('occurred_at', $direction)->orderBy('event_key', $direction);
    }

    public function record(object $row): array
    {
        $error = $row->error_code ? ProvisioningErrorCode::tryFrom($row->error_code) : null;
        $activityDetails = $row->activity_details ? json_decode($row->activity_details, true, 512, JSON_THROW_ON_ERROR) : [];
        $details = match ($row->event_code) {
            'tenant_action' => $row->actor_name.' ('.Str::headline($row->actor_role).') '.match ($row->outcome) {
                'completed' => 'completed this action.',
                'queued' => 'queued this request for background processing. This entry does not confirm the background job result.',
                'validation_failed' => 'submitted an action that did not pass validation.',
                default => 'attempted this action, but it did not complete.',
            },
            'registered' => 'The tenant account was registered.',
            'updated' => 'Last saved time for the current tenant record. Individual field changes were not recorded.',
            'requested' => 'A workspace setup or repair run was requested.',
            'started' => 'A worker claimed this provisioning run.',
            'database' => 'The workspace database was created for this run.',
            'migrated' => 'The workspace database migrations completed.',
            'access' => 'The workspace runtime account was configured.',
            'administrator' => 'The shop administrator account was created.',
            'copied' => 'The legacy data copy milestone was recorded.',
            'verified' => 'The workspace verification milestone was recorded.',
            'completed' => 'This provisioning run reached its completion milestone.',
            'failed' => $error?->safeMessage() ?? 'This provisioning run failed. Review the tenant account for follow-up.',
            'schema' => 'Most recent recorded schema verification; earlier deployments are not retained in this record.',
        };

        return [
            ...get_object_vars($row),
            'occurred_at' => CarbonImmutable::parse($row->occurred_at, 'UTC')->setTimezone(self::TIME_ZONE),
            'type_label' => self::TYPES[$row->event_type],
            'details' => $details,
            'activity_records' => $activityDetails['records'] ?? [],
            'activity_record_count' => $activityDetails['record_count'] ?? 0,
            'activity_references' => $activityDetails['references'] ?? [],
            'workflow_label' => $row->workflow ? Str::headline($row->workflow) : null,
            'stage_label' => $row->stage ? Str::headline($row->stage) : null,
            'tone' => $row->event_code === 'failed' || in_array($row->outcome, ['failed', 'validation_failed'], true)
                ? 'danger' : ($row->event_type === 'account' ? 'neutral' : 'success'),
        ];
    }

    private function eventQuery(array $filters, string $type, string $code, string $label, string $timestamp): Builder
    {
        $query = $this->tenantQuery($filters)
            ->selectRaw('? AS event_type, ? AS event_code, ? AS action', [$type, $code, $label])
            ->selectRaw($timestamp.' AS occurred_at')
            ->whereNotNull($timestamp);

        if ($type === 'provisioning') {
            $query->join('tenant_provisioning_attempts as attempts', 'attempts.tenant_id', '=', 'tenants.id')
                ->addSelect([
                    'attempts.id as attempt_id', 'attempts.attempt_number', 'attempts.run_generation',
                    'attempts.state as run_state', 'attempts.stage', 'attempts.workflow', 'attempts.error_code',
                ])
                ->selectRaw('CONCAT(?, attempts.id) AS event_key', [$code.':']);
        } elseif ($type === 'schema') {
            $query->join('tenant_schema_deployments as deployments', 'deployments.tenant_id', '=', 'tenants.id')
                ->addSelect('deployments.provisioning_attempt_id as attempt_id')
                ->selectRaw('NULL AS attempt_number')
                ->addSelect('deployments.run_generation')
                ->selectRaw('NULL AS run_state, NULL AS stage, NULL AS workflow, NULL AS error_code')
                ->selectRaw('CONCAT(?, tenants.id) AS event_key', [$code.':']);
        } else {
            $query->selectRaw('NULL AS attempt_id, NULL AS attempt_number, NULL AS run_generation, NULL AS run_state, NULL AS stage, NULL AS workflow, NULL AS error_code')
                ->selectRaw('CONCAT(?, tenants.id) AS event_key', [$code.':']);
        }

        return $query->selectRaw('NULL AS actor_id, NULL AS actor_name, NULL AS actor_role, NULL AS outcome, NULL AS activity_details');
    }

    private function activityQuery(array $filters): Builder
    {
        return $this->tenantQuery($filters)
            ->join('tenant_activity_logs as logs', 'logs.tenant_id', '=', 'tenants.id')
            ->where('logs.category', '!=', 'navigation')
            ->whereNotIn('logs.route_name', ['tenant.login', 'logout'])
            ->addSelect('logs.category as event_type')
            ->selectRaw("'tenant_action' AS event_code")
            ->addSelect(['logs.action', 'logs.occurred_at'])
            ->selectRaw('NULL AS attempt_id, NULL AS attempt_number, NULL AS run_generation, NULL AS run_state, NULL AS stage, NULL AS workflow, NULL AS error_code')
            ->selectRaw("CONCAT('activity:', logs.id) AS event_key")
            ->addSelect(['logs.actor_id', 'logs.actor_name', 'logs.actor_role', 'logs.outcome', 'logs.details as activity_details']);
    }

    private function tenantQuery(array $filters): Builder
    {
        return DB::connection('central')->table('tenants')
            ->select([
                'tenants.id as tenant_id', 'tenants.shop_name as tenant_name',
                'tenants.owner_name', 'tenants.email', 'tenants.phone_number',
                'tenants.status', 'tenants.requested_status',
            ])
            ->selectSub(DB::connection('central')->table('domains')
                ->selectRaw("GROUP_CONCAT(domain ORDER BY domain SEPARATOR ', ')")
                ->whereColumn('domains.tenant_id', 'tenants.id'), 'domains')
            ->when($filters['tenant_id'] ?? null, fn (Builder $query, string $id) => $query->where('tenants.id', $id))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('tenants.status', $status));
    }
}
