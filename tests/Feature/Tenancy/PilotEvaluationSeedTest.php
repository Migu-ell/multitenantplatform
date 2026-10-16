<?php

use App\Actions\Forecasting\BuildProductHistory;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function evaluationPasswordFile(): string
{
    $file = tempnam(sys_get_temp_dir(), 'evaluation-password-');
    chmod($file, 0600);
    file_put_contents($file, Str::random(48));

    return $file;
}
function evaluationTestTenant(): array
{
    $id = 'evaluation-'.Str::lower(Str::random(10));

    return provisionTestTenant($id, $id.'.test');
}

test('evaluation generator refuses production ids missing acknowledgement and invalid password files', function (): void {
    $this->artisan('pilot:seed-evaluation', ['tenant' => 'browser-e2e', '--confirm-synthetic' => true])->assertFailed();
    $this->artisan('pilot:seed-evaluation', ['tenant' => 'evaluation-not-created'])->assertFailed();
    $this->artisan('pilot:seed-evaluation', ['tenant' => 'evaluation-not-created', '--confirm-synthetic' => true, '--password-file' => '/no/such/private/password'])->assertFailed();
});

test('evaluation generator refuses a nonempty shop before creating any staff or sales', function (): void {
    [$tenant,$manager] = evaluationTestTenant();
    initializeTestTenant($tenant);
    Customer::query()->create(['name' => 'Synthetic existing customer']);
    tenancy()->end();
    $file = evaluationPasswordFile();
    try {
        $this->artisan('pilot:seed-evaluation', ['tenant' => $tenant->id, '--confirm-synthetic' => true, '--password-file' => $file])->assertFailed();
        initializeTestTenant($tenant);
        expect(User::query()->count())->toBe(1)->and(Customer::query()->count())->toBe(1)->and(Product::query()->count())->toBe(0)->and(Sale::query()->count())->toBe(0);
    } finally {
        unlink($file);
    }
});

test('evaluation generator creates explicit fictional roles services quotations and sufficient demand history and refuses rerun', function (): void {
    [$tenant,$manager] = evaluationTestTenant();
    $file = evaluationPasswordFile();
    try {
        $this->artisan('pilot:seed-evaluation', ['tenant' => $tenant->id, '--confirm-synthetic' => true, '--password-file' => $file])->assertSuccessful();
        initializeTestTenant($tenant);
        expect(User::query()->count())->toBe(4)->and(User::query()->where('role', 'cashier')->count())->toBe(1)->and(User::query()->where('role', 'technician')->count())->toBe(2)
            ->and(Product::query()->count())->toBe(3)->and(Sale::query()->count())->toBe(73)->and(Sale::query()->whereNotNull('client_operation_id')->count())->toBe(72)
            ->and(Quotation::query()->where('status', 'draft')->count())->toBe(1)->and(Quotation::query()->where('status', 'converted')->count())->toBe(1)
            ->and(Customer::query()->count())->toBe(1)->and(RepairJob::query()->count())->toBe(2);
        $staff = User::query()->where('role', 'cashier')->firstOrFail();
        expect(Hash::check(file_get_contents($file), $staff->password))->toBeTrue();
        foreach (Product::query()->whereIn('sku', ['EVAL-goods', 'EVAL-print'])->get() as $product) {
            $history = app(BuildProductHistory::class)->execute((string) $product->id);
            expect($history)->toHaveCount(72)->and(count(array_filter($history, fn ($row) => $row['quantity'] > 0)))->toBe(72);
        }
        expect(Product::query()->where('sku', 'EVAL-goods')->firstOrFail()->stock)->toBe(856);
        foreach (Product::query()->where('tracks_stock', false)->get() as $service) {
            expect($service->stock)->toBe(0);
        }
        foreach (RepairJob::query()->with('technician')->get() as $job) {
            expect($job->technician->role)->toBe('technician');
        }
        tenancy()->end();
        $this->artisan('pilot:seed-evaluation', ['tenant' => $tenant->id, '--confirm-synthetic' => true, '--password-file' => $file])->assertFailed();
        initializeTestTenant($tenant);
        expect(Sale::query()->count())->toBe(73)->and(User::query()->count())->toBe(4);
    } finally {
        unlink($file);
    }
});
