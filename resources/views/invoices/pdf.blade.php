<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <title>Rechnung {{ $invoice->invoice_number }}</title>
    <style>
        @page { margin: 42pt 46pt 52pt; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; line-height: 1.45; color: #172737; }
        table { width: 100%; border-collapse: collapse; }
        p { margin: 0; }
        .number { text-align: right; white-space: nowrap; }
        .muted { color: #526174; }
        .text { white-space: pre-wrap; word-wrap: break-word; }

        .masthead { table-layout: fixed; border-bottom: 2pt solid #193e5b; }
        .masthead td { vertical-align: middle; padding: 0 0 14pt; }
        .masthead h1 { margin: 0; font-size: 29pt; line-height: 1.1; font-weight: bold; }
        .invoice-number { margin-top: 5pt; font-size: 11pt; color: #365870; }
        .brand { text-align: right; font-size: 14pt; font-weight: bold; }
        .brand img { max-width: 138pt; max-height: 65pt; }

        .document-details { table-layout: fixed; margin: 21pt 0 24pt; }
        .document-details > tbody > tr > td { vertical-align: top; }
        .address { width: 57%; padding: 0 18pt 0 0; word-wrap: break-word; }
        .sender { margin-bottom: 9pt; color: #526174; font-size: 7.5pt; }
        .recipient { font-size: 10pt; }
        .recipient strong { font-size: 11pt; }
        .metadata { width: 43%; }
        .metadata th, .metadata td { text-align: left; padding: 3pt 0; font-size: 8.5pt; }
        .metadata th { color: #526174; font-weight: normal; }
        .metadata td { text-align: right; font-weight: bold; }
        .intro { margin: 0 0 15pt; }

        .items { table-layout: fixed; }
        .items thead { display: table-header-group; }
        .items th { padding: 7pt 6pt; text-align: left; font-size: 8pt; color: #253e53; background: #eaf0f5; border-bottom: 1pt solid #b9c8d4; }
        .items td { padding: 9pt 6pt 8pt; vertical-align: top; }
        .items th.number, .items td.number { text-align: right; }
        .items .position td { border-top: 0.6pt solid #d5dfe7; }
        .items .item-name { font-size: 9.5pt; font-weight: bold; }
        .items .item-note { margin-top: 3pt; color: #526174; font-size: 8.5pt; }
        .items .continuation td { padding-top: 1pt; padding-bottom: 4pt; }
        .items .continuation .item-note { margin-top: 0; }
        .items .line-total { font-weight: bold; }

        .totals { width: 56%; margin: 13pt 0 0 auto; page-break-inside: avoid; }
        .totals th, .totals td { padding: 5pt 8pt; text-align: left; font-weight: normal; }
        .totals td.number { text-align: right; }
        .totals .total th, .totals .total td { padding-top: 8pt; padding-bottom: 8pt; background: #eaf0f5; border-top: 1pt solid #193e5b; font-size: 11pt; font-weight: bold; }
        .terms { margin-top: 21pt; }
        .terms p + p { margin-top: 6pt; }

        .company-footer { margin-top: 28pt; page-break-inside: avoid; border-top: 0.6pt solid #b9c8d4; color: #526174; font-size: 8pt; }
        .company-footer table { table-layout: fixed; }
        .company-footer td { width: 33.3%; padding: 7pt 9pt 0 0; vertical-align: top; word-wrap: break-word; }
    </style>
</head>
<body>
    @php
        $sender = implode(' · ', array_filter([
            $settings?->company_name,
            $settings?->street,
            trim(($settings?->zip ?? '').' '.($settings?->city ?? '')),
        ]));
        $logo = $settings?->logo_path ? storage_path('app/public/'.$settings->logo_path) : null;
        $currency = static fn ($cents) => number_format($cents / 100, 2, ',', '.').' €';
    @endphp

    <table class="masthead">
        <tr>
            <td>
                <h1>Rechnung</h1>
                <p class="invoice-number">{{ $invoice->invoice_number }}</p>
            </td>
            <td class="brand">
                @if($logo && is_file($logo))
                    <img src="{{ $logo }}" alt="{{ $settings->company_name }}">
                @else
                    {{ $settings?->company_name }}
                @endif
            </td>
        </tr>
    </table>

    <table class="document-details">
        <tr>
            <td class="address">
                @if($sender !== '')<p class="sender">{{ $sender }}</p>@endif
                <div class="recipient">
                    <strong>{{ $invoice->contact?->name }}</strong>
                    @if($invoice->contact?->address)
                        <p class="text">{{ $invoice->contact->address }}</p>
                    @endif
                </div>
            </td>
            <td class="metadata">
                <table>
                    <tr><th>Rechnungsdatum</th><td>{{ $invoice->invoice_date?->format('d.m.Y') }}</td></tr>
                    @if($invoice->due_date)
                        <tr><th>Fällig am</th><td>{{ $invoice->due_date->format('d.m.Y') }}</td></tr>
                    @endif
                    @if($invoice->contact)
                        <tr><th>Kundennummer</th><td>{{ $invoice->contact->id }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @if($invoice->intro_text)
        <p class="intro text">{{ $invoice->intro_text }}</p>
    @endif

    <table class="items">
        <thead>
            <tr>
                <th style="width: 6%">Pos.</th>
                <th style="width: 43%">Artikel / Leistung</th>
                <th style="width: 9%" class="number">Menge</th>
                <th style="width: 13%">Einheit</th>
                <th style="width: 14%" class="number">Einzel netto</th>
                <th style="width: 15%" class="number">Gesamt netto</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->lines as $index => $line)
                @php
                    // Dompdf can break between table rows, but not inside a cell.
                    $noteRows = \App\Models\InvoiceLine::splitNotesForPdf($line->notes);
                @endphp
                <tr class="position">
                    <td class="muted">{{ $index + 1 }}</td>
                    <td>
                        <p class="item-name text">{{ $line->description }}</p>
                        @if(isset($noteRows[0]))
                            <p class="item-note text">{{ $noteRows[0] }}</p>
                        @endif
                    </td>
                    <td class="number">{{ rtrim(rtrim(number_format($line->quantity, 2, ',', '.'), '0'), ',') }}</td>
                    <td class="text">{{ $line->unit }}</td>
                    <td class="number">{{ $currency($line->unit_price) }}</td>
                    <td class="number line-total">{{ $currency($line->line_total) }}</td>
                </tr>
                @foreach(array_slice($noteRows, 1) as $text)
                    <tr class="continuation">
                        <td></td>
                        <td><p class="item-note text">{{ $text }}</p></td>
                        <td colspan="4"></td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><th>Zwischensumme netto</th><td class="number">{{ $currency($invoice->subtotal) }}</td></tr>
        @foreach($invoice->lines->groupBy('tax_rate')->sortKeys() as $rate => $lines)
            @if($rate > 0)
                <tr>
                    <th>Umsatzsteuer {{ rtrim(rtrim(number_format($rate, 2, ',', '.'), '0'), ',') }} %</th>
                    <td class="number">{{ $currency($lines->sum(fn ($line) => (int) round($line->line_total * ($rate / 100)))) }}</td>
                </tr>
            @endif
        @endforeach
        <tr class="total"><th>Gesamtbetrag</th><td class="number">{{ $currency($invoice->total) }}</td></tr>
    </table>

    @if($invoice->payment_terms || $invoice->footer_note)
        <div class="terms">
            @if($invoice->payment_terms)
                <p class="text"><strong>{{ $invoice->payment_terms }}</strong></p>
            @endif
            @if($invoice->footer_note)
                <p class="text">{{ $invoice->footer_note }}</p>
            @endif
        </div>
    @endif
    @if($sender !== '' || $settings?->email || $settings?->phone || $settings?->tax_number)
        <footer class="company-footer">
            <table>
                <tr>
                    <td>
                        @if($settings?->company_name)<strong>{{ $settings->company_name }}</strong><br>@endif
                        @if($settings?->street){{ $settings->street }}<br>@endif
                        {{ $settings?->zip }} {{ $settings?->city }}
                    </td>
                    <td>
                        @if($settings?->email){{ $settings->email }}<br>@endif
                        @if($settings?->phone){{ $settings->phone }}@endif
                    </td>
                    <td>
                        @if($settings?->tax_number)Steuernummer: {{ $settings->tax_number }}@endif
                    </td>
                </tr>
            </table>
        </footer>
    @endif
</body>
</html>
