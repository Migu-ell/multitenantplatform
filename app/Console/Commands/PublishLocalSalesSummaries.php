<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class PublishLocalSalesSummaries extends Command
{
    private const TENANT_ID = 'cessnet-computers-5nm5dl7ki3s4';

    private const SOURCE_SYSTEM = 'cessnet_sales_report_2026';

    protected $signature = 'local:publish-sales-summaries
        {--commit : Add the archived summaries to the native Sales ledger}
        {--sha256= : Expected hash of the original CSV}';

    protected $description = 'Publish Cessnet CSV sale summaries as unitemized sales without changing stock';

    public function handle(): int
    {
        try {
            if (! app()->environment('local')) {
                throw new RuntimeException('This command is local-only.');
            }

            $path = base_path('storage/app/private/sales-source/sales_report_January_to_Oct1_2026.csv');
            if (! is_file($path)) {
                throw new RuntimeException('The reviewed Cessnet sales CSV is missing.');
            }
            $sourceHash = hash_file('sha256', $path);

            $tenant = Tenant::query()->with('domains')->findOrFail(self::TENANT_ID);
            if (! $tenant->domains->contains('domain', self::TENANT_ID.'.localhost')) {
                throw new RuntimeException('The local Cessnet tenant domain does not match.');
            }
            tenancy()->initialize($tenant);
            $database = DB::connection('tenant');
            if ($database->getDatabaseName() !== MySqlTenantIdentifier::databaseNameFor($tenant)) {
                throw new RuntimeException('The tenant database does not match.');
            }

            $batch = $database->table('historical_import_batches')
                ->where('source_system', self::SOURCE_SYSTEM)
                ->where('status', 'completed')
                ->latest('created_at')->first();
            if ($batch === null || ! hash_equals((string) $batch->source_sha256, $sourceHash)) {
                throw new RuntimeException('The archived sales do not match the original CSV.');
            }

            $archive = $database->table('historical_sales')->where('source_system', self::SOURCE_SYSTEM);
            $archiveCount = (clone $archive)->count();
            if ($archiveCount === 0 || $archiveCount !== (int) $batch->source_rows) {
                throw new RuntimeException('The archived sale count does not match the reviewed import.');
            }

            $published = $database->table('sales')
                ->whereNotNull('historical_sale_id')
                ->pluck('total_amount', 'historical_sale_id');
            $newCount = 0;
            $totalCents = 0;
            $archive->orderBy('id')->chunkById(500, function ($rows) use ($published, &$newCount, &$totalCents): void {
                foreach ($rows as $row) {
                    $financials = json_decode((string) $row->financials, true, 512, JSON_THROW_ON_ERROR);
                    if (! is_array($financials) || ($financials['summary_only'] ?? null) !== true) {
                        throw new RuntimeException('An archived sale is not a summary from the reviewed CSV.');
                    }
                    $total = $this->money($financials, 'Total');
                    if (number_format((float) $row->total, 2, '.', '') !== $total) {
                        throw new RuntimeException('An archived sale total conflicts with its source financials.');
                    }
                    $totalCents += (int) str_replace('.', '', $total);
                    if ($published->has($row->id)) {
                        if ((string) $published->get($row->id) !== $total) {
                            throw new RuntimeException('A published sale conflicts with its archived source.');
                        }
                    } else {
                        $newCount++;
                    }
                }
            });

            $summary = [
                'tenant' => self::TENANT_ID,
                'source_sha256' => $sourceHash,
                'source_rows' => $archiveCount,
                'new_sales' => $newCount,
                'already_published' => $archiveCount - $newCount,
                'total_php' => number_format($totalCents / 100, 2, '.', ''),
                'mode' => $this->option('commit') ? 'commit' : 'preview',
            ];
            if (! $this->option('commit') || $newCount === 0) {
                $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            if (! is_string($this->option('sha256'))
                || ! hash_equals($sourceHash, (string) $this->option('sha256'))
                || ! hash_equals($sourceHash, (string) hash_file('sha256', $path))) {
                throw new RuntimeException('The reviewed source hash is missing or changed.');
            }

            $database->transaction(function () use ($database, $published): void {
                $database->table('historical_sales')
                    ->where('source_system', self::SOURCE_SYSTEM)
                    ->orderBy('id')
                    ->chunkById(500, function ($rows) use ($database, $published): void {
                        $sales = [];
                        foreach ($rows as $row) {
                            if ($published->has($row->id)) {
                                continue;
                            }
                            $financials = json_decode((string) $row->financials, true, 512, JSON_THROW_ON_ERROR);
                            $sales[] = [
                                'historical_sale_id' => $row->id,
                                'cashier_id' => null,
                                'customer_id' => null,
                                'purchaser_name' => null,
                                'subtotal' => $this->money($financials, 'Subtotal'),
                                'discount_amount' => $this->money($financials, 'Discount Amount', true),
                                'labor_amount' => '0.00',
                                'vat_amount' => $this->money($financials, 'VAT (12%)'),
                                'total_amount' => $this->money($financials, 'Total'),
                                'amount_paid' => $this->money($financials, 'Amount Paid'),
                                'change_amount' => $this->money($financials, 'Change'),
                                'payment_method' => null,
                                'occurred_at' => $row->sold_at,
                                'created_at' => $row->sold_at,
                                'updated_at' => $row->sold_at,
                            ];
                        }
                        if ($sales !== []) {
                            $database->table('sales')->insert($sales);
                        }
                    });
            }, 1);

            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function money(array $financials, string $field, bool $allowNegative = false): string
    {
        $value = $financials[$field] ?? null;
        if (! is_string($value)
            || preg_match('/\A'.($allowNegative ? '-?' : '').'[0-9]+\.[0-9]{2}\z/D', $value) !== 1) {
            throw new RuntimeException('An archived sale has invalid financials.');
        }

        return $value;
    }
}
