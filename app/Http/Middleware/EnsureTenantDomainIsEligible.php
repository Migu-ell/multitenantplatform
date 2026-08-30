<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\Tenancy\ResolveTenantDomainAccess;
use App\Enums\TenantDomainAccessState;
use App\ValueObjects\TenantDomainAccess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stancl\Tenancy\Tenancy;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class EnsureTenantDomainIsEligible
{
    public function __construct(
        private readonly ResolveTenantDomainAccess $resolveTenantDomainAccess,
        private readonly Tenancy $tenancy,
    ) {}

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $this->endExistingTenantContext();
        $access = $this->resolveTenantDomainAccess->resolve($request->getHost());

        if (! $access->isReady()) {
            return $this->unavailableResponse($request, $access);
        }

        try {
            return $next($request);
        } finally {
            $this->endExistingTenantContext();
        }
    }

    private function unavailableResponse(Request $request, TenantDomainAccess $access): SymfonyResponse
    {
        if ($access->state === TenantDomainAccessState::Unknown) {
            abort(404);
        }

        [$status, $title, $message] = match ($access->state) {
            TenantDomainAccessState::Inactive => [
                403,
                'Workspace inactive',
                'This workspace is not accepting sign-ins. Contact the shop owner for access.',
            ],
            TenantDomainAccessState::Failed => [
                503,
                'Workspace unavailable',
                'Workspace setup needs administrator attention. Please try again later.',
            ],
            TenantDomainAccessState::Pending, TenantDomainAccessState::Provisioning => [
                503,
                'Workspace setup in progress',
                'This workspace is still being prepared. Please try again shortly.',
            ],
            default => [
                503,
                'Workspace unavailable',
                'This workspace cannot accept requests right now. Please try again later.',
            ],
        };

        $headers = $status === 503 ? ['Retry-After' => '60'] : [];

        if ($request->expectsJson()) {
            return new JsonResponse([
                'message' => $message,
                'workspace_status' => $access->state->value,
            ], $status, $headers);
        }

        return new Response(
            view('tenant.status', [
                'shopName' => $access->tenant?->shop_name,
                'state' => $access->state->value,
                'title' => $title,
                'message' => $message,
            ]),
            $status,
            $headers,
        );
    }

    private function endExistingTenantContext(): void
    {
        if ($this->tenancy->initialized) {
            $this->tenancy->end();

            return;
        }

        $this->tenancy->tenant = null;
    }
}
