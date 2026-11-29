<?php

namespace Tests\Feature;

use App\Models\BankImportBatch;
use App\Models\BankTransaction;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AuditLog;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\BookingService;
use App\Services\Backup\BackupImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\TenantTestDataFactory;
use Tests\TestCase;

class FinomRequirementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_discarding_a_draft_is_audited_and_does_not_change_the_ledger(): void
    {
        $data = TenantTestDataFactory::create('spec14-draft');
        $draft = $data->journalDraft;
        $account = $data->accountBank;
        $originalBalance = $account->ledgerBalance();
        $entries = JournalEntry::count();
        $this->withToken(auth('api')->login($data->user));

        $this->postJson("/api/bookings/{$draft->id}/discard")->assertOk()->assertJsonPath('status', 'discarded');
        $this->postJson("/api/bookings/{$draft->id}/discard")->assertOk();
        $this->postJson("/api/bookings/{$draft->id}/lock")->assertUnprocessable();
        $this->postJson("/api/bookings/{$data->journalPosted->id}/discard")->assertUnprocessable();
        $this->assertSame($entries, JournalEntry::count());
        $this->assertNull($draft->fresh()->journal_number);
        $this->assertSame(1, AuditLog::where('auditable_id', $draft->id)->where('event', 'discarded')->count());
        $this->assertSame($originalBalance, $account->ledgerBalance());
        $this->getJson("/api/accounts/{$account->id}")->assertOk()->assertJsonPath('summary.current_balance', $originalBalance);
    }

    public function test_soft_deleted_journal_entries_are_ignored_in_account_details(): void
    {
        $data = TenantTestDataFactory::create('spec14-ledger');
        $this->withToken(auth('api')->login($data->user));
        $account = $data->accountBank;
        $opening = $account->ledgerBalance();
        // Older data can contain soft-deleted postings from before model locking.
        JournalEntry::whereKey($data->journalPosted->id)->update(['deleted_at' => now()]);

        $this->getJson("/api/accounts/{$account->id}")->assertOk()
            ->assertJsonPath('summary.current_balance', $opening - 119000);
        $this->getJson("/api/accounts/{$account->id}/balance")->assertOk()
            ->assertJsonPath('balance', $opening - 119000);
    }

    public function test_bank_ledger_and_import_movement_are_independent(): void
    {
        $data = TenantTestDataFactory::create('spec14-bank');
        $opening = $data->accountBank->ledgerBalance();
        $this->withToken(auth('api')->login($data->user));
        $tx = BankTransaction::create([
            'bank_account_id' => $data->bankAccount->id, 'booking_date' => '2026-03-01',
            'amount' => -1000, 'currency' => 'EUR', 'fingerprint' => 'spec14-unmatched', 'raw' => [],
        ]);
        $this->getJson("/api/bank-accounts/{$data->bankAccount->id}")->assertOk()
            ->assertJsonPath('balance', $opening)->assertJsonPath('import_movements.0.net', -1000);
        $this->postJson("/api/bank-transactions/{$tx->id}/assign", ['target_type' => 'category', 'account_id' => $data->accountExpense->id])->assertOk();
        $this->getJson("/api/bank-accounts/{$data->bankAccount->id}")->assertOk()
            ->assertJsonPath('balance', $opening - 1000)->assertJsonPath('import_movements.0.net', -1000);
    }

    public function test_import_preserves_real_occurrences_and_flags_ambiguous_subsets(): void
    {
        $data = TenantTestDataFactory::create('spec14-import');
        $this->withToken(auth('api')->login($data->user));
        $header = "Buchungsdatum;Gegenpartei;Zweck;Betrag\n";
        $first = "24.01.2026 08:09:57;Hostinger;N/A;-5,94\n";
        $second = "24.01.2026 08:10:02;Hostinger;N/A;-5,94\n";
        $settings = ['delimiter' => ';', 'mapping' => ['booking_date' => 'Buchungsdatum', 'counterparty' => 'Gegenpartei', 'purpose' => 'Zweck', 'amount' => 'Betrag']];
        $upload = fn (string $contents) => [
            'bank_account_id' => $data->bankAccount->id, 'settings' => json_encode($settings),
            'file' => UploadedFile::fake()->createWithContent('finom.csv', $header.$contents),
        ];
        $this->post('/api/bank-imports', $upload($first))->assertCreated()->assertJsonPath('imported', 1);
        $this->post('/api/bank-imports', $upload($second.$first.$first))->assertCreated()->assertJsonPath('imported', 2);
        $this->post('/api/bank-imports', $upload($first.$second.$first))->assertCreated()->assertJsonPath('imported', 0);
        $this->post('/api/bank-imports/preview', $upload($first))->assertOk()
            ->assertJsonPath('not_imported_rows.0.reason', 'Mehrdeutige Überschneidung mit vorhandenem Umsatz');
        $this->assertSame(3, BankTransaction::where('bank_account_id', $data->bankAccount->id)->count());
    }

    public function test_import_matches_a_legacy_finom_row_and_its_time_marked_supplement(): void
    {
        $data = TenantTestDataFactory::create('spec14-import-legacy');
        $this->withToken(auth('api')->login($data->user));
        $settings = ['delimiter' => ';', 'mapping' => ['booking_date' => 'Buchungsdatum', 'counterparty' => 'Händler', 'purpose' => 'Zweck', 'amount' => 'Betrag']];
        $batch = BankImportBatch::create([
            'bank_account_id' => $data->bankAccount->id, 'user_id' => $data->user->id,
            'filename' => 'alt.csv', 'settings' => $settings, 'total_rows' => 2, 'imported_count' => 2,
        ]);
        foreach (['08:09:57' => 'N/A [Finom 08:09:57]', '08:10:02' => 'N/A'] as $time => $purpose) {
            BankTransaction::create([
                'bank_account_id' => $data->bankAccount->id, 'import_batch_id' => $batch->id, 'booking_date' => '2026-01-24',
                'amount' => -594, 'currency' => 'EUR', 'fingerprint' => sha1($purpose), 'counterparty' => 'Hostinger', 'purpose' => $purpose,
                'raw' => ['Buchungsdatum' => '24.01.2026 '.$time, 'Händler' => 'Hostinger', 'Zweck' => $purpose, 'Betrag' => '-5,94'],
            ]);
        }

        $csv = "Buchungsdatum;Händler;Zweck;Betrag\n24.01.2026 08:09:57;Hostinger;N/A;-5,94\n24.01.2026 08:10:02;Hostinger;N/A;-5,94\n";
        $this->post('/api/bank-imports', [
            'bank_account_id' => $data->bankAccount->id, 'settings' => json_encode($settings),
            'file' => UploadedFile::fake()->createWithContent('finom.csv', $csv),
        ])->assertCreated()->assertJsonPath('imported', 0)->assertJsonPath('skipped', 2);
        $this->assertSame(2, BankTransaction::where('bank_account_id', $data->bankAccount->id)->count());
    }

    public function test_euer_cash_control_values_with_and_without_the_disputed_payment(): void
    {
        $data = TenantTestDataFactory::create('spec14-euer');
        $this->withToken(auth('api')->login($data->user));
        $expense = Account::where('code', '4930')->firstOrFail();
        $revenue = Account::where('code', '8100')->firstOrFail();
        $equity = Account::firstOrCreate(['code' => '1890'], ['name' => 'Privateinlagen', 'type' => 'equity']);
        $post = function (int $amount, Account $account, string $name) use ($data): BankTransaction {
            $tx = BankTransaction::create([
                'bank_account_id' => $data->bankAccount->id, 'booking_date' => '2026-06-01',
                'amount' => $amount, 'currency' => 'EUR', 'fingerprint' => $name, 'raw' => [],
            ]);
            $this->postJson("/api/bank-transactions/{$tx->id}/assign", ['target_type' => 'category', 'account_id' => $account->id])->assertOk();

            return $tx;
        };
        foreach ([30000, 16000, 16000, 16000, 23000] as $index => $amount) {
            $post($amount, $revenue, 'sale-'.$index);
        }
        $post(-163339, $expense, 'expense');
        foreach ([2614, 2614, 595] as $index => $amount) {
            $post($amount, $expense, 'refund-'.$index);
        }
        $post(90000, $equity, 'equity');
        $post(-3596, $data->accountDebitor, 'stripe');
        $post(9, $data->accountKreditor, 'verification');
        $bundeskasse = $post(-29000, $expense, 'bundeskasse');
        $report = '/api/reports/euer?from_date=2026-01-01&to_date=2026-07-31';
        $this->getJson($report)->assertOk()->assertJsonPath('totals.total_revenue', 101000)
            ->assertJsonPath('totals.total_expense', 186516)->assertJsonPath('totals.net_profit', -85516);

        $this->postJson("/api/bank-transactions/{$bundeskasse->id}/unassign")->assertOk();
        $this->postJson("/api/bank-transactions/{$bundeskasse->id}/assign", ['target_type' => 'category', 'account_id' => $equity->id])->assertOk();
        $this->getJson($report)->assertOk()->assertJsonPath('totals.total_revenue', 101000)
            ->assertJsonPath('totals.total_expense', 157516)->assertJsonPath('totals.net_profit', -56516);
    }

    public function test_euer_reports_document_corrections_without_changing_cash_flow(): void
    {
        $data = TenantTestDataFactory::create('spec14-euer-correction');
        $this->withToken(auth('api')->login($data->user));
        $expense = Account::where('code', '4930')->firstOrFail();
        $inputTax = Account::where('code', '1576')->firstOrFail();
        $data->beleg->update(['is_paid' => true, 'document_date' => '2026-02-01', 'direct_payment_date' => '2026-02-06',
            'amount' => 1535, 'tax_amount' => 245, 'category_account_id' => $expense->id, 'payment_account_id' => $data->accountBank->id]);
        $this->postJson("/api/belege/{$data->beleg->id}/book")->assertOk();
        $report = '/api/reports/euer?from_date=2026-02-01&to_date=2026-02-28';
        $this->getJson($report)->assertOk()->assertJsonPath('totals.total_expense', 1535);
        $correction = app(BookingService::class)->createBooking([
            'date' => '2026-02-10', 'description' => 'Vorsteuer auf Aufwand umgebucht', 'corrects_entry_id' => $data->beleg->fresh()->journal_entry_id,
            'lines' => [
                ['account_id' => $expense->id, 'type' => 'debit', 'amount' => 245],
                ['account_id' => $inputTax->id, 'type' => 'credit', 'amount' => 245],
            ],
        ], autoLock: true);
        $response = $this->getJson($report)->assertOk()->assertJsonPath('totals.total_expense', 1535);
        $rows = collect($response->json('data.rows'))->keyBy('zeile');
        $this->assertSame(0, $rows['ust_ausgaben']['amount']);
        $this->assertSame([$correction->id], $rows['sonstige_ausgaben']['herleitung'][0]['correction_ids']);
    }

    public function test_euer_resolves_only_unambiguous_legacy_vat_corrections(): void
    {
        $data = TenantTestDataFactory::create('euer-legacy-vat');
        $this->withToken(auth('api')->login($data->user));
        $expense = Account::where('code', '4930')->firstOrFail();
        $inputTax = Account::where('code', '1576')->firstOrFail();
        $reference = 'lx2026020400001';
        $data->beleg->update([
            'title' => 'Lexware Office – '.$reference, 'document_date' => '2026-02-01',
            'amount' => 1535, 'tax_amount' => 245, 'category_account_id' => $expense->id,
        ]);
        $this->postJson("/api/belege/{$data->beleg->id}/book")->assertOk();
        $this->postJson("/api/belege/{$data->beleg->id}/payments", [
            'amount' => 1535, 'payment_date' => '2026-02-06', 'payment_account_id' => $data->accountBank->id,
        ])->assertCreated();

        $postCorrection = fn (string $number, int $amount) => app(BookingService::class)->createBooking([
            'date' => '2026-02-01', 'description' => 'Vorsteuerkorrektur Haufe '.$number.' – Kleinunternehmer',
            'lines' => [
                ['account_id' => $expense->id, 'type' => 'debit', 'amount' => $amount],
                ['account_id' => $inputTax->id, 'type' => 'credit', 'amount' => $amount],
            ],
        ], autoLock: true);

        $report = '/api/reports/euer?from_date=2026-02-01&to_date=2026-02-28';
        $correction = $postCorrection(strtoupper($reference), 245);
        $getReport = fn () => $this->getJson($report)->assertOk()->assertJsonPath('totals.total_expense', 1535);
        $rows = fn ($response) => collect($response->json('data.rows'))->keyBy('zeile');
        $blockers = fn ($response) => collect($response->json('quality.blocking_errors'))->firstWhere('code', 'euer_unlinked_correction');

        $response = $getReport();
        $this->assertNull($blockers($response));
        $this->assertSame(0, $rows($response)['ust_ausgaben']['amount']);
        $this->assertSame([$correction->id], $rows($response)['sonstige_ausgaben']['herleitung'][0]['correction_ids']);
        $this->assertNull($correction->fresh()->corrects_entry_id);

        $postCorrection($reference.'0', 245);
        $postCorrection($reference, 244);
        $response = $getReport();
        $this->assertSame(2, $blockers($response)['affected_count']);
        $this->assertSame(0, $rows($response)['ust_ausgaben']['amount']);

        $postCorrection($reference, 245);
        $response = $getReport();
        $this->assertSame(4, $blockers($response)['affected_count']);
        $this->assertSame(245, $rows($response)['ust_ausgaben']['amount']);
    }

    public function test_migration_backfills_payment_date_of_legacy_direct_belege(): void
    {
        $data = TenantTestDataFactory::create('spec14-legacy-direct');
        $this->withToken(auth('api')->login($data->user));
        $expense = Account::where('code', '4930')->firstOrFail();
        // Altbestand: Direktbeleg vor SPEC-14 - gebucht am Belegdatum, ohne Zahlungsdatum.
        $data->beleg->update(['contact_id' => null, 'is_paid' => true, 'document_date' => '2026-02-01', 'direct_payment_date' => null,
            'amount' => 1535, 'tax_amount' => 0, 'category_account_id' => $expense->id, 'payment_account_id' => $data->accountBank->id]);
        $this->postJson("/api/belege/{$data->beleg->id}/book")->assertOk();
        $report = '/api/reports/euer?from_date=2026-02-01&to_date=2026-02-28';
        $codes = fn () => collect($this->getJson($report)->assertOk()->json('quality.blocking_errors'))->pluck('code')->all();
        $this->assertContains('euer_missing_payment_date', $codes());

        $migration = require database_path('migrations/2026_11_28_000001_add_reconciliation_source_details.php');
        $migration->backfillDirectPaymentDates();

        $this->assertSame('2026-02-01', $data->beleg->fresh()->direct_payment_date->toDateString());
        $this->assertNotContains('euer_missing_payment_date', $codes());
        $this->getJson($report)->assertOk()->assertJsonPath('totals.total_expense', 1535);
    }

    public function test_backup_import_derives_payment_date_for_direct_belege_from_old_backups(): void
    {
        $service = app(BackupImportService::class);
        $prepare = fn (array $row) => (fn () => $this->prepareForInsert('belege', $row))->call($service);
        $legacy = ['contact_id' => null, 'is_paid' => true, 'payment_account_id' => 5, 'document_date' => '2026-02-01T00:00:00+01:00'];

        $this->assertSame('2026-02-01', $prepare($legacy)['direct_payment_date']);
        $this->assertArrayNotHasKey('direct_payment_date', $prepare(['contact_id' => 7] + $legacy));
        $this->assertArrayNotHasKey('direct_payment_date', $prepare(['is_paid' => false] + $legacy));
        $this->assertNull($prepare(['direct_payment_date' => null] + $legacy)['direct_payment_date']);
    }
}
