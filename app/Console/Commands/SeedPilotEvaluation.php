<?php

namespace App\Console\Commands;

use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\SyncOfflineSaleAction;
use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Models\Customer;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class SeedPilotEvaluation extends Command
{
    protected $signature = 'pilot:seed-evaluation {tenant : Exact existing evaluation- tenant ID} {--confirm-synthetic : Acknowledge all generated records are fictional} {--password-file= : Private readable file containing a staff password of at least 12 characters}';

    protected $description = 'Populate an empty evaluation shop with explicit synthetic workflow data';

    public function handle(AssessTenantRuntimeReadiness $readiness, SyncOfflineSaleAction $sync, CreateQuotationAction $createQuote, ConvertQuotationAction $convertQuote, TenantSalesTax $tax): int
    {
        $id = (string) $this->argument('tenant');
        if (! preg_match('/\Aevaluation-[a-z0-9_-]+\z/D', $id) || ! $this->option('confirm-synthetic') || tenancy()->initialized) {
            $this->error('Refused: use an exact evaluation- tenant ID, --confirm-synthetic, and a central command context.');

            return self::FAILURE;
        }
        $file = (string) $this->option('password-file');
        if ($file === '' || ! is_file($file) || ! is_readable($file) || filesize($file) > 1024) {
            $this->error('Refused: provide a private readable staff password file.');

            return self::FAILURE;
        }
        $password = rtrim((string) file_get_contents($file), "\r\n");
        if (strlen($password) < 12 || str_contains($password, "\n") || str_contains($password, "\r")) {
            $this->error('Refused: staff password must be a single line of at least 12 characters.');

            return self::FAILURE;
        }
        $tenant = Tenant::query()->find($id);
        if (! $tenant || ! $readiness->assess($tenant)) {
            $this->error('Refused: the evaluation tenant must already exist and be active with current verified schema.');

            return self::FAILURE;
        }
        try {
            tenancy()->initialize($tenant);
            DB::connection('tenant')->transaction(function () use ($password, $sync, $createQuote, $convertQuote, $tax): void {
                $users = User::query()->orderBy('id')->lockForUpdate()->get();
                if ($users->count() !== 1 || $users->first()->role !== 'shop_admin' || ! $users->first()->is_active
                    || Product::query()->exists() || Sale::query()->exists() || Quotation::query()->exists()
                    || Customer::query()->exists() || RepairJob::query()->exists() || StockLog::query()->exists()
                    || InventoryImportBatch::query()->exists()) {
                    throw new RuntimeException('Evaluation shop must be empty with only its initial active manager.');
                }
                $manager = $users->first();
                $staff = [];
                foreach (['cashier', 'technician', 'technician'] as $index => $role) {
                    $staff[] = User::query()->create(['name' => 'Synthetic '.ucfirst($role).' '.($index + 1), 'email' => 'evaluation-'.$role.'-'.($index + 1).'@example.invalid', 'password' => $password, 'role' => $role, 'is_active' => true]);
                }
                $products = [];
                foreach ([['goods', 'Synthetic USB cable', 'piece', '150.00', true, 1000], ['print', 'Synthetic short-paper print', 'sheet', '5.00', false, 0], ['tarp', 'Synthetic fixed 2×3 tarpaulin', 'piece', '250.00', false, 0]] as [$sku,$name,$uom,$price,$tracked,$stock]) {
                    $product = Product::query()->create(['sku' => 'EVAL-'.$sku, 'name' => $name, 'uom' => $uom, 'price' => $price, 'cost' => '0.00', 'stock' => $stock, 'tracks_stock' => $tracked, 'low_stock_threshold' => 10, 'is_active' => true]);
                    $products[] = $product;
                    if ($tracked) {
                        StockLog::query()->create(['product_id' => $product->id, 'action_by' => $manager->id, 'old_stock' => 0, 'new_stock' => $stock, 'qty_changed' => $stock, 'action_type' => 'restock', 'note' => 'Synthetic evaluation opening stock']);
                    }
                }
                $rate = $tax->currentBasisPoints();
                $start = CarbonImmutable::now('Asia/Manila')->startOfDay()->subDays(72);
                for ($day = 0; $day < 72; $day++) {
                    $cart = [];
                    foreach ([$products[0], $products[1]] as $product) {
                        $cart[] = ['id' => $product->id, 'quantity' => 1 + ($day % 3), 'expected_unit_price' => $product->price, 'expected_identity_version' => ProductSaleIdentity::version($product)];
                    }
                    $sync->execute(['client_operation_id' => (string) Str::uuid(), 'occurred_at' => $start->addDays($day)->addHours(12)->utc()->format('Y-m-d\TH:i:s.v\Z'), 'payment_method' => 'cash', 'amount_paid' => '1000.00', 'discount' => '0.00', 'expected_tax_basis_points' => $rate, 'cart_items' => $cart], $staff[0]);
                }
                $customer = Customer::query()->create(['name' => 'Synthetic evaluation customer', 'email' => 'evaluation-customer@example.invalid', 'contact_number' => null]);
                foreach ([$staff[1], $staff[2]] as $index => $technician) {
                    RepairJob::query()->create(['technician_id' => $technician->id, 'customer_id' => $customer->id, 'device' => 'Synthetic laptop '.($index + 1), 'issue_description' => 'Synthetic training task: inspect and document the device.', 'status' => 'pending', 'estimated_cost' => '300.00']);
                }
                $quoteData = ['customer_id' => $customer->id, 'cart_items' => [['id' => $products[2]->id, 'quantity' => 1]], 'labor' => '50.00', 'discount' => '10.00', 'notes' => 'SYNTHETIC EVALUATION ONLY — fictional transaction.'];
                $createQuote->execute($quoteData, $manager);
                $converted = $createQuote->execute($quoteData, $manager);
                $convertQuote->execute($converted, ['amount_paid' => '1000.00'], $manager);
            }, 3);
        } catch (Throwable $exception) {
            $this->error('Evaluation seeding refused or rolled back. Check readiness and empty-shop requirements.');

            return self::FAILURE;
        } finally {
            tenancy()->end();
            unset($password);
        }
        $this->info('Synthetic evaluation dataset created: 3 products, 3 staff, 72 historical cash sales, 2 repairs, and draft/converted labor quotations.');

        return self::SUCCESS;
    }
}
