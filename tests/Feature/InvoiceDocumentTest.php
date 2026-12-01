<?php

namespace Tests\Feature;

use App\Models\InvoiceLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TenantTestDataFactory;
use Tests\TestCase;

class InvoiceDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_position_notes_survive_creating_and_editing_a_draft_and_can_be_rendered(): void
    {
        $data = TenantTestDataFactory::create('invoice-notes');
        $this->withToken(auth('api')->login($data->user));
        $notes = "Einrichtung der Domain\nAbnahme nach Absprache & inklusive Übergabe";
        $payload = [
            'contact_id' => $data->customer->id,
            'invoice_date' => '2026-11-28',
            'due_date' => '2026-12-12',
            'lines' => [[
                'product_id' => $data->productService->id,
                'description' => 'Webentwicklung',
                'notes' => $notes,
                'quantity' => 1.5,
                'unit' => 'Stunde',
                'unit_price' => 10000,
                'tax_rate' => 0,
                'account_id' => $data->accountRevenue->id,
            ], [
                'description' => 'Pauschale',
                'quantity' => 1,
                'unit' => 'Pauschal',
                'unit_price' => 1500,
                'tax_rate' => 0,
                'account_id' => $data->accountRevenue->id,
            ]],
        ];

        $created = $this->postJson('/api/invoices', $payload)->assertCreated()
            ->assertJsonPath('lines.0.description', 'Webentwicklung')
            ->assertJsonPath('lines.0.notes', $notes)
            ->assertJsonPath('lines.0.unit', 'Stunde')
            ->assertJsonPath('lines.1.notes', null)
            ->assertJsonPath('total', 16500);
        $invoiceId = $created->json('id');
        $this->getJson("/api/invoices/{$invoiceId}")->assertOk()->assertJsonPath('lines.0.notes', $notes);

        $payload['lines'][0]['notes'] = $notes."\nDokumentation in deutscher Sprache";
        $this->putJson("/api/invoices/{$invoiceId}", $payload)->assertOk()
            ->assertJsonPath('lines.0.notes', $payload['lines'][0]['notes'])
            ->assertJsonPath('total', 16500);

        $pdf = $this->get("/api/invoices/{$invoiceId}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $payload['lines'][0]['notes'] = str_repeat('x', 2001);
        $this->putJson("/api/invoices/{$invoiceId}", $payload)->assertUnprocessable()->assertJsonValidationErrors('lines.0.notes');
        $this->getJson("/api/invoices/{$invoiceId}")->assertOk()
            ->assertJsonPath('lines.0.notes', $notes."\nDokumentation in deutscher Sprache");
    }

    public function test_foreign_tenant_cannot_download_an_invoice_pdf(): void
    {
        $source = TenantTestDataFactory::create('invoice-pdf-source');
        $other = TenantTestDataFactory::create('invoice-pdf-other');

        $this->withToken(auth('api')->login($other->user))
            ->get("/api/invoices/{$source->invoice->id}/pdf")->assertNotFound();
    }

    public function test_update_accepts_omitted_unit_like_store(): void
    {
        $data = TenantTestDataFactory::create('invoice-update-unit');
        $this->withToken(auth('api')->login($data->user));

        $payload = [
            'contact_id' => $data->customer->id,
            'invoice_date' => '2026-11-28',
            'due_date' => '2026-12-12',
            'lines' => [[
                'description' => 'Beratung',
                'quantity' => 2,
                'unit_price' => 5000,
                'tax_rate' => 19,
                'account_id' => $data->accountRevenue->id,
            ]],
        ];

        $invoiceId = $this->postJson('/api/invoices', $payload)->assertCreated()
            ->assertJsonPath('lines.0.unit', 'Stück')
            ->json('id');

        $this->putJson("/api/invoices/{$invoiceId}", $payload)->assertOk()
            ->assertJsonPath('lines.0.unit', 'Stück');
    }

    public function test_send_attaches_pdf_and_cleans_up_temp_file(): void
    {
        config(['mail.default' => 'array']);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $data = TenantTestDataFactory::create('invoice-send-pdf');
        $this->withToken(auth('api')->login($data->user));

        $attachment = null;
        Event::listen(MessageSending::class, static function (MessageSending $event) use (&$attachment): void {
            $attachments = $event->message->getAttachments();
            if (count($attachments) === 1) {
                $part = $attachments[0];
                $attachment = [$part->getFilename(), $part->getMediaType().'/'.$part->getMediaSubtype(), $part->getBody()];
            }
        });
        $temporaryFiles = glob(sys_get_temp_dir().'/atbook-invoice-*') ?: [];

        $this->postJson("/api/invoices/{$data->invoice->id}/send", [
            'to' => 'kunde@example.com',
            'subject' => 'Ihre Rechnung',
            'body' => 'Anbei erhalten Sie Ihre Rechnung.',
        ])->assertOk();

        $this->assertCount(1, $transport->messages());
        $this->assertSame('kunde@example.com', $transport->messages()->first()->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertNotNull($attachment);
        $this->assertSame("Rechnung-{$data->invoice->invoice_number}.pdf", $attachment[0]);
        $this->assertSame('application/pdf', $attachment[1]);
        $this->assertStringStartsWith('%PDF', $attachment[2]);
        $this->assertSame($temporaryFiles, glob(sys_get_temp_dir().'/atbook-invoice-*') ?: []);
    }

    public function test_pdf_renders_long_notes_and_handles_missing_company_settings(): void
    {
        $data = TenantTestDataFactory::create('invoice-pdf-edge');
        $this->withToken(auth('api')->login($data->user));

        $longParagraph = str_repeat('Leistungsbeschreibung ohne Umbruch fuer PDF-Pagination. ', 34);
        $data->invoice->lines()->firstOrFail()->update([
            'notes' => mb_substr($longParagraph, 0, InvoiceLine::NOTES_MAX_LENGTH),
        ]);
        $data->companySetting->delete();

        $pdf = $this->get("/api/invoices/{$data->invoice->id}/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_split_notes_for_pdf_preserves_paragraphs_without_injecting_mid_sentence_breaks(): void
    {
        $this->assertSame([], InvoiceLine::splitNotesForPdf(null));
        $this->assertSame([], InvoiceLine::splitNotesForPdf("   \n  "));

        $singleParagraph = str_repeat('Dies ist ein normaler Satz ueber unsere Beratungsleistung. ', 7);
        $blocks = InvoiceLine::splitNotesForPdf($singleParagraph);
        $this->assertCount(1, $blocks);
        $this->assertStringNotContainsString("\n", $blocks[0]);

        $megaParagraph = str_repeat('Wort ', 220);
        $megaBlocks = InvoiceLine::splitNotesForPdf($megaParagraph);
        $this->assertGreaterThan(1, count($megaBlocks));
        foreach ($megaBlocks as $block) {
            $this->assertStringNotContainsString("\n", $block);
        }

        $bullets = "Punkt 1\nPunkt 2\nPunkt 3\nPunkt 4\nPunkt 5";
        $this->assertSame(
            ["Punkt 1\nPunkt 2\nPunkt 3", "Punkt 4\nPunkt 5"],
            InvoiceLine::splitNotesForPdf($bullets)
        );
    }
}
