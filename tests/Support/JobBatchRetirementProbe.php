<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class JobBatchRetirementProbe implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public readonly string $email, public readonly bool $shouldFail = false)
    {
        $this->onConnection('central_database')->onQueue('retirement-probe');
    }

    public function handle(): void
    {
        if ($this->shouldFail) {
            throw new RuntimeException('Synthetic queue failure.');
        }

        DB::connection('central')->table('password_reset_tokens')->insert([
            'email' => $this->email,
            'token' => 'synthetic-probe',
        ]);
    }
}
