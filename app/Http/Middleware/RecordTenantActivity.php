<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RecordTenantActivity
{
    private const ACTIONS = [
        'logout' => ['authentication', 'Signed out'],
        'app.products.store' => ['inventory', 'Created product'],
        'app.products.update' => ['inventory', 'Updated product'],
        'app.products.destroy' => ['inventory', 'Removed product'],
        'app.products.stock' => ['inventory', 'Adjusted product stock'],
        'app.sales.store' => ['sales', 'Recorded sale'],
        'app.sales.offline-sync' => ['sales', 'Synchronized offline sale'],
        'app.quotations.store' => ['quotations', 'Created quotation'],
        'app.quotations.convert' => ['quotations', 'Converted quotation to sale'],
        'app.repair-jobs.store' => ['repairs', 'Created repair job'],
        'app.repair-jobs.update' => ['repairs', 'Updated repair job'],
        'app.repair-jobs.destroy' => ['repairs', 'Deleted repair job'],
        'app.staff.store' => ['staff', 'Created staff account'],
        'app.staff.update' => ['staff', 'Updated staff account'],
        'app.staff.destroy' => ['staff', 'Deactivated staff account'],
        'app.staff.activate' => ['staff', 'Activated staff account'],
        'app.staff.password.reset' => ['staff', 'Reset staff password'],
        'app.customers.store' => ['customers', 'Created customer record'],
        'app.customers.update' => ['customers', 'Updated customer record'],
        'app.customers.destroy' => ['customers', 'Removed customer record'],
        'app.rma.store' => ['warranty', 'Opened warranty claim'],
        'app.rma.resolve' => ['warranty', 'Resolved warranty claim'],
        'app.rma.note' => ['warranty', 'Added warranty claim note'],
        'app.products.import' => ['imports', 'Uploaded inventory import'],
        'app.products.import.prepare' => ['imports', 'Prepared inventory import'],
        'app.products.import.confirm' => ['imports', 'Confirmed inventory import'],
        'app.analytics.forecast.request' => ['forecasting', 'Requested demand forecast'],
        'app.settings.appearance.update' => ['settings', 'Updated shop settings'],
        'app.settings.stock-movement.update' => ['settings', 'Updated stock movement threshold'],
        'app.settings.stock-review.update' => ['settings', 'Updated stock age and expiry windows'],
        'app.deliveries.verify' => ['inventory', 'Verified delivery dates'],
        'app.deliveries.clearance' => ['inventory', 'Updated delivery clearance review'],
        'profile.update' => ['settings', 'Updated own profile'],
        'password.update' => ['authentication', 'Changed own password'],
        'staff.password.update' => ['authentication', 'Changed own password'],
    ];

    private const PAGES = [
        'app.dashboard' => 'Viewed dashboard', 'app.products.index' => 'Viewed inventory',
        'app.sales.index' => 'Viewed sales', 'app.quotations.index' => 'Viewed quotations',
        'app.quotations.show' => 'Viewed quotation details', 'app.quotations.print' => 'Opened printable quotation',
        'app.repair-jobs.index' => 'Viewed repair jobs', 'app.repair-jobs.edit' => 'Opened repair job',
        'app.staff.index' => 'Viewed staff', 'app.rma.index' => 'Viewed warranty claims',
        'app.rma.show' => 'Viewed warranty claim details', 'app.customers.index' => 'Viewed customers',
        'app.analytics.index' => 'Viewed demand forecasts', 'app.settings.index' => 'Viewed settings',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $name = (string) $route?->getName();
        $definition = null;
        if ($request->isMethod('GET') && ! $request->expectsJson()
            && ! $request->header('Purpose') && ! $request->header('Sec-Purpose') && isset(self::PAGES[$name])) {
            $definition = ['navigation', self::PAGES[$name]];
        } elseif (! $request->isMethod('GET') && isset(self::ACTIONS[$name])) {
            $definition = self::ACTIONS[$name];
        } elseif ($request->isMethod('POST') && $route?->getActionName() === AuthenticatedSessionController::class.'@store') {
            $definition = ['authentication', 'Signed in'];
            $name = 'tenant.login';
        }
        if ($definition === null || ! tenancy()->initialized) {
            return $next($request);
        }
        $tenantId = (string) tenant('id');
        $before = $this->actor($request);
        $request->attributes->set('capture_tenant_activity', true);
        $request->attributes->set('tenant_activity_records', []);
        $request->attributes->set('tenant_activity_record_count', 0);
        try {
            $response = $next($request);
            $outcome = $this->outcome($request, $response, $name);
            $this->write($request, $tenantId, $before ?? $this->actor($request), $name, $definition, $outcome);

            return $response;
        } catch (Throwable $exception) {
            $this->write($request, $tenantId, $before, $name, $definition,
                $exception instanceof ValidationException ? 'validation_failed' : 'failed');
            throw $exception;
        } finally {
            $request->attributes->set('capture_tenant_activity', false);
        }
    }

    private function actor(Request $request): ?array
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $user->belongsToCurrentTenant() || ! $user->is_active
            || ! $request->hasSession() || $request->session()->get('tenant_context_id') !== (string) tenant('id')) {
            return null;
        }

        return ['actor_id' => $user->id, 'actor_name' => $user->name, 'actor_role' => $user->role];
    }

    private function outcome(Request $request, Response $response, string $name): string
    {
        if ($response->getStatusCode() >= 400) {
            return 'failed';
        }
        if ($response->isRedirection() && $request->hasSession()) {
            $flashed = $request->session()->get('_flash.new', []);
            if (in_array('errors', $flashed, true)) {
                return 'validation_failed';
            }
            if (in_array('error', $flashed, true)) {
                return 'failed';
            }
        }
        $reportedOutcome = $request->attributes->get('tenant_activity_outcome');
        if ($response->isRedirection()) {
            $destination = parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
            if ($destination === route('tenant.legal.accept', [], false)
                || ($destination === route('login', [], false)
                    && ! (in_array($name, ['password.update', 'staff.password.update'], true) && $reportedOutcome === 'completed'))) {
                return 'failed';
            }
        }
        if (in_array($reportedOutcome, ['completed', 'failed', 'queued'], true)) {
            return $reportedOutcome;
        }
        if ($name === 'app.analytics.forecast.request' && $response->getStatusCode() === 202) {
            return 'queued';
        }

        return 'completed';
    }

    private function write(Request $request, string $tenantId, ?array $actor, string $name, array $definition, string $outcome): void
    {
        if ($actor === null) {
            return;
        }
        try {
            $details = $outcome === 'completed' ? [
                'records' => $request->attributes->get('tenant_activity_records', []),
                'record_count' => $request->attributes->get('tenant_activity_record_count', 0),
            ] : ['records' => [], 'record_count' => 0];
            $details['references'] = [];
            foreach (['product', 'quotation', 'claim', 'staff', 'repair_job', 'customer', 'batch', 'id'] as $parameter) {
                $value = $request->route($parameter);
                $value = $value instanceof Model ? (string) $value->getKey() : $value;
                if (is_string($value) && preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $value)) {
                    $details['references'][$parameter] = $value;
                }
            }
            DB::connection('central')->table('tenant_activity_logs')->insert([
                'tenant_id' => $tenantId, ...$actor, 'category' => $definition[0],
                'action' => $definition[1], 'route_name' => $name, 'outcome' => $outcome,
                'details' => json_encode($details, JSON_THROW_ON_ERROR), 'occurred_at' => now()->utc()->format('Y-m-d H:i:s.v'),
            ]);
        } catch (Throwable) {
            Log::warning('Tenant activity could not be recorded.', ['tenant_id' => $tenantId, 'route' => $name]);
        }
    }
}
