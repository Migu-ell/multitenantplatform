<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Reports\BuildCalendarSalesReport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CalendarSalesReportRequest;
use App\Support\CsvExport;
use App\ValueObjects\Reports\CalendarSalesPeriod;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesReportController extends Controller
{
    public function index(CalendarSalesReportRequest $request, BuildCalendarSalesReport $report)
    {
        $period = $request->period();
        $includeRefunds = $request->includesRefunds();
        $reportQuery = [...$period->query(), 'include_refunds' => (int) $includeRefunds];
        $summary = $report->summary($period, $includeRefunds);
        $events = $period->unit === 'day' ? $report->page($period, $includeRefunds)->withQueryString() : null;
        $shop = tenant();
        $generatedAt = CarbonImmutable::now(CalendarSalesPeriod::TIME_ZONE);

        return view('app.sales.reports.index', compact('period', 'summary', 'events', 'shop', 'generatedAt', 'includeRefunds', 'reportQuery'));
    }

    public function printable(CalendarSalesReportRequest $request, BuildCalendarSalesReport $report)
    {
        $period = $request->period();
        $includeRefunds = $request->includesRefunds();
        $reportQuery = [...$period->query(), 'include_refunds' => (int) $includeRefunds];
        $summary = $report->summary($period, $includeRefunds);
        $events = $period->unit === 'day' ? $report->events($period, $includeRefunds)->lazy(500)->map($report->formatEvent(...)) : null;
        $shop = tenant();
        $generatedAt = CarbonImmutable::now(CalendarSalesPeriod::TIME_ZONE);

        return view('app.sales.reports.print', compact('period', 'summary', 'events', 'shop', 'generatedAt', 'includeRefunds', 'reportQuery'));
    }

    public function csv(CalendarSalesReportRequest $request, BuildCalendarSalesReport $report): StreamedResponse
    {
        $period = $request->period();
        $includeRefunds = $request->includesRefunds();
        $shopName = (string) tenant()->shop_name;
        $tenant = tenant();
        $generatedAt = CarbonImmutable::now(CalendarSalesPeriod::TIME_ZONE)->format('Y-m-d H:i:s');
        $fileName = 'sales-report-'.$period->unit.'-'.$period->value.'.csv';

        return response()->streamDownload(function () use ($period, $report, $tenant, $shopName, $generatedAt, $includeRefunds): void {
            $tenant->run(function () use ($period, $report, $shopName, $generatedAt, $includeRefunds): void {
                $stream = fopen('php://output', 'w');
                fwrite($stream, "\xEF\xBB\xBF");
                CsvExport::writeRow($stream, ['Shop', $shopName]);
                CsvExport::writeRow($stream, ['Period', $period->label()]);
                CsvExport::writeRow($stream, ['Timezone', CalendarSalesPeriod::TIME_ZONE]);
                CsvExport::writeRow($stream, ['Generated', $generatedAt]);
                CsvExport::writeRow($stream, ['Cash refunds', $includeRefunds ? 'Included' : 'Excluded']);
                CsvExport::writeRow($stream, []);
                $headers = ['Time (Asia/Manila)', 'Order reference', 'Customer', 'Payment method', 'Subtotal', 'Discount', 'Labor', 'Tax', 'Sales amount'];
                if ($includeRefunds) {
                    array_unshift($headers, 'Event type');
                    $headers[] = 'Cash refund amount';
                }
                CsvExport::writeRow($stream, $headers);

                foreach ($report->events($period, $includeRefunds)->lazy(500) as $record) {
                    $event = $report->formatEvent($record);
                    $row = [
                        $event['time'], $event['reference'], $event['customer'],
                        $event['payment_method'], $event['subtotal'], $event['discount'],
                        $event['labor'], $event['tax'], $event['sale_amount'],
                    ];
                    if ($includeRefunds) {
                        array_unshift($row, $event['type']);
                        $row[] = $event['refund_amount'];
                    }
                    CsvExport::writeRow($stream, $row);
                }
                fclose($stream);
            });
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
