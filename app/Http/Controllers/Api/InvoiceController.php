<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\HasTenantScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\BookInvoiceRequest;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\CompanySetting;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Modules\Accounting\Services\InvoiceBookingService;
use App\Rules\TenantExists;
use App\Services\NumberSequenceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class InvoiceController extends Controller
{
    use HasTenantScope;

    public function __construct(
        private InvoiceBookingService $invoiceBookingService,
        private NumberSequenceService $numberSequenceService
    ) {}

    public function index()
    {
        $tenant = $this->getTenantOrFail();
        $invoices = Invoice::where('tenant_id', $tenant->id)
            ->with(['contact', 'lines', 'order'])
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($invoices);
    }

    public function store(StoreInvoiceRequest $request)
    {
        $validated = $request->validated();

        // SPEC-05 (Teil A): Nummernvergabe über NumberSequenceService (lockForUpdate,
        // race-frei) statt "letzte Nummer + 1" - komplett innerhalb EINER Transaktion,
        // damit Nummernvergabe und Rechnungserstellung atomar sind (bricht die
        // Rechnungserstellung ab, bleibt keine "verbrauchte" Nummer zurück).
        $invoice = DB::transaction(function () use ($validated) {
            $invoiceNumber = $this->numberSequenceService->next('invoice');

            // Calculate totals
            $subtotal = 0;
            $taxTotal = 0;

            foreach ($validated['lines'] as $line) {
                // SPEC-07 (7.1): quantity ist numeric/decimal - quantity * unit_price
                // kann einen Float liefern. Sofort auf Cent-Integer festziehen, damit
                // niemals ein Float in eine Integer/Bigint-Betragsspalte fließt.
                $lineTotal = (int) round($line['quantity'] * $line['unit_price']);
                $lineTax = (int) round($lineTotal * ($line['tax_rate'] / 100));
                $subtotal += $lineTotal;
                $taxTotal += $lineTax;
            }

            $total = $subtotal + $taxTotal;

            // Create invoice
            $invoice = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'contact_id' => $validated['contact_id'],
                'project_id' => $validated['project_id'] ?? null,
                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'],
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $total,
                'notes' => $validated['notes'] ?? null,
                'intro_text' => $validated['intro_text'] ?? 'Unsere Lieferungen/Leistungen stellen wir Ihnen wie folgt in Rechnung.',
                'payment_terms' => $validated['payment_terms'] ?? 'Zahlbar sofort, rein netto',
                'footer_note' => $validated['footer_note'] ?? 'Vielen Dank für die gute Zusammenarbeit.',
                'order_id' => $validated['order_id'] ?? null,
                'status' => 'draft',
            ]);

            // Create invoice lines
            foreach ($validated['lines'] as $line) {
                $lineTotal = (int) round($line['quantity'] * $line['unit_price']);
                $invoice->lines()->create([
                    'product_id' => $line['product_id'] ?? null,
                    'description' => $line['description'],
                    'notes' => $line['notes'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'] ?? 'Stück',
                    'unit_price' => $line['unit_price'],
                    'tax_rate' => $line['tax_rate'],
                    'line_total' => $lineTotal,
                    'account_id' => $line['account_id'],
                    'cost_center_id' => $line['cost_center_id'] ?? null,
                    'cost_object_id' => $line['cost_object_id'] ?? null,
                ]);
            }

            // Update order status if invoice was created from an order
            if (! empty($validated['order_id'])) {
                $order = \App\Models\Order::find($validated['order_id']);
                if ($order) {
                    $order->update(['status' => 'invoiced']);
                }
            }

            return $invoice;
        });

        return response()->json($invoice->load(['contact', 'lines']), 201);
    }

    public function show(Request $request, int $id)
    {
        $tenant = $this->getTenantOrFail();
        $invoice = Invoice::where('tenant_id', $tenant->id)->findOrFail($id);

        return response()->json($invoice->load(['contact', 'lines.account']));
    }

    public function destroy(Invoice $invoice)
    {
        if ($invoice->status !== 'draft') {
            return response()->json(['error' => 'Nur Entwürfe können gelöscht werden'], 400);
        }

        // Reset order status if invoice was created from an order
        if ($invoice->order_id) {
            $order = \App\Models\Order::find($invoice->order_id);
            if ($order) {
                $order->update(['status' => 'open']);
            }
        }

        // Hard delete for drafts (Invoice doesn't use SoftDeletes)
        $invoice->delete();

        return response()->json(['message' => 'Rechnung gelöscht']);
    }

    /**
     * Book invoice - creates journal entry (Forderung), dünner Wrapper um
     * InvoiceBookingService::bookInvoice() (SPEC-04, 4.1/4.4). Die eigentliche
     * Buchungslogik (Soll/Haben-Zeilen, USt-Konto-Auflösung, Festschreibung,
     * Lagerabgang) läuft dort transaktional.
     */
    public function book(Invoice $invoice)
    {
        // Bewusst vor dem Service geprüft, um den bestehenden API-Vertrag (400 statt
        // 422 bei bereits gebuchter Rechnung) unverändert zu lassen.
        if ($invoice->status !== 'draft') {
            return response()->json(['error' => 'Rechnung ist bereits gebucht'], 400);
        }

        try {
            $this->invoiceBookingService->bookInvoice($invoice);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('Invoice booking failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Fehler beim Buchen der Rechnung.'], 422);
        }

        return response()->json($invoice->fresh()->load(['contact', 'lines', 'journalEntry']));
    }

    /**
     * Record payment for invoice - dünner Wrapper um
     * InvoiceBookingService::recordPayment() (SPEC-04, 4.1/4.4).
     */
    public function recordPayment(BookInvoiceRequest $request, Invoice $invoice)
    {
        $validated = $request->validated();

        try {
            $this->invoiceBookingService->recordPayment(
                $invoice,
                (int) $validated['payment_account_id'],
                $validated['payment_date']
            );
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('Invoice payment recording failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Fehler beim Erfassen der Zahlung.'], 422);
        }

        return response()->json($invoice->fresh()->load(['contact', 'lines']));
    }

    /**
     * Update the specified invoice (only drafts can be edited)
     */
    public function update(Request $request, Invoice $invoice)
    {
        // Only allow editing drafts
        if ($invoice->status !== 'draft') {
            return response()->json(['message' => 'Nur Entwürfe können bearbeitet werden'], 403);
        }

        $validated = $request->validate([
            'contact_id' => ['required', new TenantExists('contacts')],
            'project_id' => ['nullable', new TenantExists('projects')],
            'invoice_date' => 'required|date',
            'due_date' => 'required|date',
            'intro_text' => 'nullable|string',
            'payment_terms' => 'nullable|string',
            'footer_note' => 'nullable|string',
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => ['nullable', new TenantExists('products')],
            'lines.*.description' => 'required|string|max:255',
            'lines.*.notes' => ['nullable', 'string', 'max:'.InvoiceLine::NOTES_MAX_LENGTH],
            'lines.*.quantity' => 'required|numeric|min:0',
            'lines.*.unit' => 'nullable|string|max:255',
            'lines.*.unit_price' => 'required|integer',
            'lines.*.tax_rate' => 'required|numeric|min:0',
            'lines.*.account_id' => ['required', new TenantExists('accounts')],
            'lines.*.cost_center_id' => ['nullable', new TenantExists('cost_centers')],
            'lines.*.cost_object_id' => ['nullable', new TenantExists('cost_objects')],
        ]);

        // Calculate totals
        // SPEC-07 (7.1): siehe store() - Float-Zwischenwerte sofort auf Cent-Integer
        // festziehen, damit niemals ein Float in eine Integer/Bigint-Spalte fließt.
        $subtotal = 0;
        $taxTotal = 0;
        foreach ($validated['lines'] as $line) {
            $lineTotal = (int) round($line['quantity'] * $line['unit_price']);
            $lineTax = (int) round($lineTotal * ($line['tax_rate'] / 100));
            $subtotal += $lineTotal;
            $taxTotal += $lineTax;
        }
        $total = $subtotal + $taxTotal;

        DB::transaction(function () use ($invoice, $validated, $subtotal, $taxTotal, $total) {
            $invoice->update([
                'contact_id' => $validated['contact_id'],
                'project_id' => $validated['project_id'] ?? null,
                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'],
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $total,
                'intro_text' => $validated['intro_text'] ?? 'Unsere Lieferungen/Leistungen stellen wir Ihnen wie folgt in Rechnung.',
                'payment_terms' => $validated['payment_terms'] ?? 'Zahlbar sofort, rein netto',
                'footer_note' => $validated['footer_note'] ?? 'Vielen Dank für die gute Zusammenarbeit.',
            ]);

            $invoice->lines()->delete();

            foreach ($validated['lines'] as $line) {
                $lineTotal = (int) round($line['quantity'] * $line['unit_price']);
                $invoice->lines()->create([
                    'product_id' => $line['product_id'] ?? null,
                    'description' => $line['description'],
                    'notes' => $line['notes'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'] ?? 'Stück',
                    'unit_price' => $line['unit_price'],
                    'tax_rate' => $line['tax_rate'],
                    'line_total' => $lineTotal,
                    'account_id' => $line['account_id'],
                    'cost_center_id' => $line['cost_center_id'] ?? null,
                    'cost_object_id' => $line['cost_object_id'] ?? null,
                ]);
            }
        });

        return response()->json($invoice->load(['contact', 'lines']));
    }

    /**
     * Send invoice by email
     */
    public function send(Request $request, Invoice $invoice)
    {
        $tenant = $this->getTenantOrFail();

        // Validate tenant ownership
        if ($invoice->tenant_id !== $tenant->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Allow sending from any status (user can resend if needed)

        $validated = $request->validate([
            'to' => 'required|email',
            'cc' => 'nullable|email',
            'subject' => 'required|string',
            'body' => 'required|string',
            'signature' => 'nullable|string',
        ]);

        $pdf = $this->invoicePdf($invoice);

        // Invoice numbers are only unique within a tenant.
        $pdfPath = tempnam(sys_get_temp_dir(), 'atbook-invoice-');
        if ($pdfPath === false) {
            return response()->json(['error' => 'Die PDF-Datei konnte nicht vorbereitet werden.'], 500);
        }

        try {
            $pdf->save($pdfPath);
            // Create and send the mailable
            $mail = new \App\Mail\SendDocumentMail(
                $validated['subject'],
                $validated['body'],
                $validated['signature'] ?? '',
                $pdfPath,
                "Rechnung-{$invoice->invoice_number}.pdf"
            );

            $to = $validated['to'];
            if (! empty($validated['cc'])) {
                \Illuminate\Support\Facades\Mail::to($to)
                    ->cc($validated['cc'])
                    ->send($mail);
            } else {
                \Illuminate\Support\Facades\Mail::to($to)->send($mail);
            }

            // Update invoice status only if currently booked
            if ($invoice->status === 'booked') {
                $invoice->update(['status' => 'sent']);
            }

            return response()->json([
                'message' => 'Rechnung erfolgreich versendet',
                'invoice' => $invoice->fresh(['contact', 'lines']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Fehler beim Senden der E-Mail: '.$e->getMessage(),
            ], 500);
        } finally {
            if (is_file($pdfPath)) {
                unlink($pdfPath);
            }
        }
    }

    /**
     * Download invoice as PDF
     */
    public function downloadPDF(Request $request, int $id)
    {
        $tenant = $this->getTenantOrFail();
        $invoice = Invoice::where('tenant_id', $tenant->id)->findOrFail($id);

        return $this->invoicePdf($invoice)->download("Rechnung-{$invoice->invoice_number}.pdf");
    }

    private function invoicePdf(Invoice $invoice): PdfDocument
    {
        $settings = CompanySetting::where('tenant_id', $invoice->tenant_id)->first();
        $pdf = Pdf::loadView('invoices.pdf', [
            'invoice' => $invoice->load(['contact', 'lines']),
            'settings' => $settings,
        ])->setPaper('a4');

        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $dompdf->getCanvas()->page_script(static function (int $pageNumber, int $pageCount, $canvas, $fontMetrics): void {
            $text = "Seite {$pageNumber} von {$pageCount}";
            $font = $fontMetrics->getFont('DejaVu Sans');
            $size = 7.5;
            $width = $fontMetrics->getTextWidth($text, $font, $size);
            $canvas->text($canvas->get_width() - 46 - $width, 816, $text, $font, $size, [0.32, 0.38, 0.46]);
        });

        return $pdf;
    }
}
