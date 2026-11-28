<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->string('source_reference')->nullable();
            $table->string('source_timestamp')->nullable();
            $table->unsignedInteger('source_occurrence')->nullable();
        });

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->bigInteger('statement_balance')->nullable();
            $table->date('statement_date')->nullable();
            $table->string('statement_source')->nullable();
        });

        Schema::table('belege', function (Blueprint $table) {
            $table->date('direct_payment_date')->nullable();
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreignId('corrects_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->index(['tenant_id', 'corrects_entry_id']);
        });

        $this->backfillDirectPaymentDates();
    }

    /**
     * Bestehende bezahlte Direktbelege (ohne Kontakt) wurden bisher am
     * Belegdatum gebucht und in der EÜR am Belegdatum erfasst. Ohne Nachtrag
     * würde die EÜR sie nach dem Deploy als "Zahlungsdatum fehlt" sperren.
     * Maßgeblich ist das Datum der vorhandenen Buchung, sonst das Belegdatum.
     */
    public function backfillDirectPaymentDates(): void
    {
        DB::table('belege')
            ->whereNull('direct_payment_date')
            ->whereNull('contact_id')
            ->where('is_paid', true)
            ->whereNotNull('payment_account_id')
            ->update(['direct_payment_date' => DB::raw(
                'CAST(COALESCE((SELECT je.booking_date FROM journal_entries je WHERE je.id = belege.journal_entry_id), belege.document_date) AS DATE)'
            )]);
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'corrects_entry_id']);
            $table->dropConstrainedForeignId('corrects_entry_id');
        });
        Schema::table('belege', fn (Blueprint $table) => $table->dropColumn('direct_payment_date'));
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn(['statement_balance', 'statement_date', 'statement_source']));
        Schema::table('bank_transactions', fn (Blueprint $table) => $table->dropColumn(['source_reference', 'source_timestamp', 'source_occurrence']));
    }
};
