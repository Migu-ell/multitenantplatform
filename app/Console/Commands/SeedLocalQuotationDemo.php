<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Sales\CreateQuotationAction;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SeedLocalQuotationDemo extends Command
{
    private const TENANT_ID = 'cessnet-computers-5nm5dl7ki3s4';

    private const NOTE = '[Demo quotations v1] UI demonstration only; not a real customer order.';

    protected $signature = 'local:seed-quotation-demo {--commit : Create eight labeled sample quotations}';

    protected $description = 'Populate local Cessnet quotations using current catalog prices';

    public function handle(CreateQuotationAction $create): int
    {
        $initialized = false;
        try {
            if (! app()->environment('local')) {
                throw new RuntimeException('This command is local-only.');
            }
            $tenant = Tenant::with('domains')->findOrFail(self::TENANT_ID);
            if (! $tenant->domains->contains('domain', self::TENANT_ID.'.localhost')) {
                throw new RuntimeException('The local Cessnet domain does not match.');
            }
            tenancy()->initialize($tenant);
            $initialized = true;
            $connection = DB::connection('tenant');
            if ($connection->getDatabaseName() !== MySqlTenantIdentifier::databaseNameFor($tenant)) {
                throw new RuntimeException('The tenant database does not match.');
            }
            $names = [
                '[Demo] Office workstation', '[Demo] Student essentials',
                '[Demo] Home office accessories', '[Demo] Small business setup',
                '[Demo] Gaming accessories', '[Demo] Classroom equipment',
                '[Demo] Remote work setup', '[Demo] Computer upgrade',
            ];
            $existing = Quotation::where('notes', self::NOTE)->pluck('customer_name');
            $missing = array_values(array_diff($names, $existing->all()));
            if ($missing === []) {
                $this->info('Already populated: eight demo quotations.');

                return self::SUCCESS;
            }
            $products = Product::where('is_active', true)->where('price', '>', 0)
                ->where('tracks_stock', true)->where('stock', '>=', 2)
                ->orderBy('id')->limit(8)->get();
            if ($products->count() < 2) {
                throw new RuntimeException('At least two active stocked products are needed.');
            }
            if (! $this->option('commit')) {
                $this->info('Preview: '.$existing->count().' existing, '.count($missing).' new demo quotations using current catalog prices.');

                return self::SUCCESS;
            }
            $actor = User::where('role', 'shop_admin')->where('is_active', true)->sole();
            $connection->transaction(function () use ($missing, $products, $actor, $create): void {
                $beforeStock = Product::orderBy('id')->pluck('stock', 'id')->all();
                foreach ($missing as $index => $name) {
                    $first = $products[$index % $products->count()];
                    $second = $products[($index + 1) % $products->count()];
                    $create->execute([
                        'customer_name' => $name,
                        'cart_items' => [
                            ['id' => $first->id, 'quantity' => $index % 2 + 1],
                            ['id' => $second->id, 'quantity' => 1],
                        ],
                        'discount' => $index % 3 === 0 ? '5' : '0',
                        'discount_type' => 'percent',
                        'labor' => $index % 2 === 0 ? '250.00' : '0.00',
                        'valid_until' => now('Asia/Manila')->addDays([7, 14, 30][$index % 3])->toDateString(),
                        'notes' => self::NOTE,
                    ], $actor);
                }
                if ($beforeStock !== Product::orderBy('id')->pluck('stock', 'id')->all()) {
                    throw new RuntimeException('Quotation creation unexpectedly changed stock.');
                }
            });
            $this->info('Created '.count($missing).' demo quotations. Stock and sales were unchanged.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($initialized) {
                tenancy()->end();
            }
        }
    }
}
