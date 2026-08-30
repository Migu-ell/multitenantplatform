<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Tenancy\ProvisionTenant as ProvisionTenantAction;
use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class ProvisionTenant implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT = 900;

    public int $tries = 3;

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = false;

    public function __construct(
        public readonly string $attemptId,
        public readonly int $runGeneration,
    ) {
        if (! Str::isUuid($attemptId) || $runGeneration < 1) {
            throw new InvalidArgumentException('Provisioning job identity is invalid.');
        }

        $this->onConnection('central_database');
        $this->onQueue('provisioning');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(ProvisionTenantAction $provisionTenant): void
    {
        $provisionTenant->provision($this->attemptId, $this->runGeneration);
    }

    public function failed(?Throwable $exception): void
    {
        $errorCode = $exception instanceof TenantProvisioningException
            ? $exception->errorCode
            : ProvisioningErrorCode::UnexpectedFailure;

        try {
            app(ProvisionTenantAction::class)->recordFailure(
                $this->attemptId,
                $this->runGeneration,
                $errorCode,
            );
        } catch (Throwable) {
            // Queue failure callbacks must never replace the original job error.
        }
    }
}
