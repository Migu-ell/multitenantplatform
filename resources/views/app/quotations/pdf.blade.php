<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quotation {{ $quotation->quote_no }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm; }
        body { margin: 0; color: #0f172a; font-family: "DejaVu Sans", sans-serif; font-size: 10pt; line-height: 1.45; }
        h1, h2, p { margin: 0; }
        .document-header { width: 100%; border-collapse: collapse; margin-bottom: 16pt; border-bottom: 1pt solid #cbd5e1; }
        .document-header td { padding: 0 0 14pt; vertical-align: top; }
        .shop { width: 68%; padding-right: 14pt; }
        .shop-name { margin-bottom: 5pt; font-size: 17pt; font-weight: bold; }
        .shop-contact { margin-top: 3pt; color: #334155; font-size: 9pt; }
        .document-title { text-align: right; font-size: 12pt; font-weight: bold; }
        .details { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 16pt; }
        .details td { width: 50%; padding: 0 14pt 9pt 0; vertical-align: top; }
        .label { margin-bottom: 2pt; color: #475569; font-size: 8.5pt; font-weight: bold; }
        .wrap { overflow-wrap: break-word; word-wrap: break-word; }
        .items { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .items thead { display: table-header-group; }
        .items th { border-top: 1pt solid #cbd5e1; border-bottom: 1pt solid #cbd5e1; padding: 8pt 0; text-align: left; font-size: 9pt; }
        .items td { border-bottom: 0.5pt solid #e2e8f0; padding: 8pt 0; vertical-align: top; font-size: 9pt; }
        .items tr { page-break-inside: avoid; }
        .items .item-name { padding-right: 8pt; }
        .items .numeric { text-align: right; white-space: nowrap; }
        .unit { margin-top: 2pt; color: #475569; font-size: 8pt; }
        .totals { width: 52%; margin: 15pt 0 0 auto; border-collapse: collapse; page-break-inside: avoid; }
        .totals td { padding: 3pt 0; vertical-align: top; }
        .totals .amount { padding-left: 12pt; text-align: right; white-space: nowrap; }
        .totals .total td { border-top: 1pt solid #cbd5e1; padding-top: 9pt; font-size: 12pt; font-weight: bold; }
        .notes { margin-top: 18pt; }
        .notes h2 { margin-bottom: 5pt; font-size: 10pt; }
        .payment-status { margin-top: 16pt; color: #475569; font-size: 9pt; }
    </style>
</head>
<body>
    <table class="document-header">
        <tr>
            <td class="shop">
                <p class="shop-name wrap">{{ $shop->shop_name }}</p>
                @if ($shop->business_address)<p class="shop-contact wrap">{!! nl2br(e($shop->business_address)) !!}</p>@endif
                @if ($shop->phone_number)<p class="shop-contact wrap">Contact: {{ $shop->phone_number }}</p>@endif
                @if ($shop->email)<p class="shop-contact wrap">{{ $shop->email }}</p>@endif
            </td>
            <td class="document-title">Quotation</td>
        </tr>
    </table>

    <table class="details">
        <tr>
            <td><p class="label">Quotation reference</p><p class="wrap"><strong>{{ $quotation->quote_no }}</strong></p></td>
            <td><p class="label">Created</p><p>{{ $quotation->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }} (Manila)</p></td>
        </tr>
        <tr>
            <td><p class="label">Customer</p><p class="wrap">{{ $quotation->customer_name ?? 'Walk-in' }}</p></td>
            <td>@if ($quotation->valid_until)<p class="label">Valid until</p><p>{{ $quotation->valid_until->format('M j, Y') }}</p>@endif</td>
        </tr>
        @if ($quotation->convertedSale)<tr><td colspan="2"><p class="label">Order reference</p><p class="wrap"><strong>{{ $quotation->convertedSale->order_reference }}</strong></p></td></tr>@endif
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 42%;">Item</th>
                <th class="numeric" style="width: 12%;">Qty</th>
                <th class="numeric" style="width: 22%;">Unit price</th>
                <th class="numeric" style="width: 24%;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($quotation->items as $item)
                <tr>
                    <td class="item-name wrap">{{ $item->name }}<p class="unit wrap">{{ $item->uom }}{{ $item->tracks_stock ? '' : ' · service' }}</p></td>
                    <td class="numeric">{{ $item->quantity }}</td>
                    <td class="numeric">₱{{ number_format((float) $item->unit_price, 2) }}</td>
                    <td class="numeric"><strong>₱{{ number_format((float) $item->line_total, 2) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="4">Item details were not recorded for this quotation.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Items subtotal</td><td class="amount">₱{{ number_format((float) $quotation->subtotal, 2) }}</td></tr>
        <tr><td>Discount applied</td><td class="amount">₱{{ number_format((float) $quotation->discount_amount, 2) }}</td></tr>
        @if ((float) $quotation->labor_amount > 0)<tr><td>Labor charge</td><td class="amount">₱{{ number_format((float) $quotation->labor_amount, 2) }}</td></tr>@endif
        @if ((float) $quotation->vat_amount > 0)<tr><td>Historical tax</td><td class="amount">₱{{ number_format((float) $quotation->vat_amount, 2) }}</td></tr>@endif
        <tr class="total"><td>Total</td><td class="amount">₱{{ number_format((float) $quotation->total_amount, 2) }}</td></tr>
    </table>
    @if ($quotation->notes)
        <section class="notes"><h2>Notes</h2><p class="wrap">{!! nl2br(e($quotation->notes)) !!}</p></section>
    @endif
    <p class="payment-status">{{ $quotation->converted_sale_id ? 'A cash sale has been recorded for this quotation.' : 'No payment has been recorded for this quotation.' }}</p>
</body>
</html>
