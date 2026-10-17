<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Sales\ProcessRmaClaimAction;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SeedLocalWarrantyDemo extends Command
{
    private const TENANT_ID = 'cessnet-computers-5nm5dl7ki3s4';

    private const OPERATION_ID = '8287cd03-281b-4fb2-96a4-e5edf7fedada';

    protected $signature = 'local:seed-warranty-demo {--commit : Create six labeled demo warranty claims}';

    protected $description = 'Populate local Cessnet warranty claims using a zero-value demonstration receipt';

    public function handle(ProcessRmaClaimAction $process): int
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
            $existing = Sale::where('client_operation_id', self::OPERATION_ID)->first();
            if ($existing) {
                $count = RmaClaim::whereIn('sale_item_id', $existing->items()->select('id'))->count();
                if ($count !== 6) {
                    throw new RuntimeException('The existing demonstration receipt needs inspection.');
                }
                $this->info('Already populated: six demo claims. Receipt '.$existing->order_reference);

                return self::SUCCESS;
            }
            if (! $this->option('commit')) {
                $this->info('Preview: six demo claims, one zero-value receipt, no stock changes.');

                return self::SUCCESS;
            }
            $actor = User::where('role', 'shop_admin')->where('is_active', true)->sole();
            $receipt = $connection->transaction(function () use ($actor, $process): Sale {
                $sale = Sale::create([
                    'cashier_id' => $actor->id,
                    'purchaser_name' => '[Demo] Warranty sample receipt',
                    'subtotal' => '0.00', 'discount_amount' => '0.00', 'labor_amount' => '0.00',
                    'vat_amount' => '0.00', 'total_amount' => '0.00',
                    'amount_paid' => '0.00', 'change_amount' => '0.00', 'payment_method' => null,
                    'client_operation_id' => self::OPERATION_ID,
                    'occurred_at' => now()->subDays(14),
                ]);
                $cases = [
                    ['SSD 500GB', 'Drive disconnects during use.', 'not_sent', 'pending'],
                    ['DDR4 8GB memory', 'Intermittent memory errors during diagnostics.', 'awaiting_review', 'pending'],
                    ['24-inch monitor', 'Vertical lines appear after warm-up.', 'approved', 'pending'],
                    ['Wireless mouse', 'Scroll wheel skips when scrolling.', 'rejected', 'pending'],
                    ['Mechanical keyboard', 'Several keys stopped responding.', 'rejected', 'rejected'],
                    ['USB headset', 'Microphone is not detected.', 'not_sent', 'rejected'],
                ];
                foreach ($cases as $index => [$name, $reason, $manufacturerStatus, $outcome]) {
                    $item = SaleItem::create([
                        'sale_id' => $sale->id, 'product_id' => null,
                        'name' => '[Demo] '.$name, 'uom' => 'pc', 'quantity' => 1,
                        'unit_price' => '0.00', 'line_total' => '0.00', 'warranty_days' => 365,
                    ]);
                    $claim = $process->create([
                        'sale_item_id' => $item->id, 'quantity' => 1,
                        'reason' => '[Demo] '.$reason,
                        'claimant_name' => '[Demo] Customer '.($index + 1),
                        'serial_number' => 'DEMO-RMA-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                        'intake_notes' => 'Demonstration record only. No real customer item was received.',
                        'warranty_verified' => true,
                        'warranty_verification_notes' => 'Synthetic receipt and 365-day sample warranty used for UI demonstration.',
                        'submission_uuid' => sprintf('c3f18181-0a00-40d2-8d00-%012d', $index + 1),
                    ], $actor);
                    if ($manufacturerStatus !== 'not_sent') {
                        $review = [
                            'manufacturer_name' => '[Demo] Supplier service center',
                            'manufacturer_reference' => 'DEMO-SUP-'.($index + 1),
                            'manufacturer_notes' => 'Sample manufacturer review for demonstration.',
                        ];
                        $claim = $process->recordManufacturerReview($claim, [
                            ...$review, 'manufacturer_status' => 'awaiting_review',
                        ], $actor);
                        if ($manufacturerStatus !== 'awaiting_review') {
                            $claim = $process->recordManufacturerReview($claim, [
                                ...$review, 'manufacturer_status' => $manufacturerStatus,
                            ], $actor);
                        }
                    }
                    if ($outcome === 'rejected') {
                        $process->resolve($claim, [
                            'decision' => 'rejected',
                            'resolution_notes' => '[Demo] Sample rejection after warranty review. No refund or stock movement.',
                        ], $actor);
                    }
                }

                return $sale;
            });
            $this->info('Created six demo warranty claims. Receipt '.$receipt->order_reference);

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
