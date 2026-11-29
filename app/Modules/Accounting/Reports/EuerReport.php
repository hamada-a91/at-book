<?php

namespace App\Modules\Accounting\Reports;

use App\Models\BankTransaction;
use App\Models\Beleg;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Reports\Concerns\BuildsReportPayload;
use App\Modules\Accounting\Reports\Euer\EuerMappingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EuerReport
{
    use BuildsReportPayload;

    private const SUPPORTED_TAX_KEYS = ['UST19', 'UST7', 'VST19', 'VST7'];

    public function __construct(
        private readonly EuerMappingService $mappings,
        private readonly ReportQueryService $queries,
        private readonly ReportQualityService $quality,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(ReportPeriod $period): array
    {
        $tenant = $this->tenant();
        $formVersion = $this->mappings->formVersionForYear((int) $period->to->year);
        $mappingRows = $this->mappings->mappings($tenant, $formVersion)->where('source_type', 'account')
            ->groupBy('source_public_id')->filter(fn (Collection $group) => $group->count() === 1)
            ->map(fn (Collection $group) => $group->first())->values();

        // Fetch accounts keyed by ID and public_id
        $accounts = DB::table('accounts')->where('tenant_id', $tenant->id)->get();
        $accountsById = $accounts->keyBy('id');

        $issues = [];
        $allocations = $this->cashAllocations($period, $tenant->id, $accountsById, $mappingRows, $issues);

        // Initialize EÜR rows
        $rows = [];
        foreach ($this->mappings->lines() as $code => $definition) {
            $rows[$code] = [
                'zeile' => $code,
                'label' => $definition['label'],
                'type' => $definition['type'],
                'order' => $definition['order'],
                'amount' => 0,
                'herleitung' => [],
            ];
        }

        // Allocate cash flows to EÜR rows
        foreach ($allocations as $alloc) {
            $mapping = $mappingRows->where('source_type', 'account')->where('source_public_id', $alloc['account_public_id'])->first();
            if ($mapping) {
                $targetCode = $mapping->target_code;
                if (isset($rows[$targetCode])) {
                    $amount = $alloc['amount'] * (int) $mapping->sign;
                    $rows[$targetCode]['amount'] += $amount;
                    $rows[$targetCode]['herleitung'][] = [
                        'date' => $alloc['date'],
                        'document_type' => $alloc['document_type'],
                        'document_number' => $alloc['document_number'],
                        'document_title' => $alloc['document_title'],
                        'account_code' => $alloc['account_code'],
                        'account_name' => $alloc['account_name'],
                        'amount' => $amount,
                        'journal_entry_id' => $alloc['journal_entry_id'],
                        'correction_ids' => $alloc['correction_ids'],
                    ];
                }
            }
        }

        // Calculate Ergebnis row
        $einnahmenKeys = ['betriebseinnahmen', 'ust_einnahmen', 'ust_erstattung'];
        $ausgabenKeys = ['wareneinkauf', 'personal', 'raumkosten', 'ust_ausgaben', 'ust_zahlung', 'sonstige_ausgaben'];

        $einnahmenSum = 0;
        foreach ($einnahmenKeys as $key) {
            $einnahmenSum += $rows[$key]['amount'] ?? 0;
        }

        $ausgabenSum = 0;
        foreach ($ausgabenKeys as $key) {
            $ausgabenSum += $rows[$key]['amount'] ?? 0;
        }

        $rows['ergebnis']['amount'] = $einnahmenSum - $ausgabenSum;
        $rows['ergebnis']['herleitung'] = [
            ['account_code' => 'Einnahmen', 'account_name' => 'Betriebseinnahmen gesamt', 'amount' => $einnahmenSum, 'document_type' => 'system', 'date' => $period->to->toDateString(), 'document_number' => '', 'document_title' => 'Summe Einnahmen'],
            ['account_code' => 'Ausgaben', 'account_name' => 'Betriebsausgaben gesamt', 'amount' => -$ausgabenSum, 'document_type' => 'system', 'date' => $period->to->toDateString(), 'document_number' => '', 'document_title' => 'Summe Ausgaben'],
        ];

        uasort($rows, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        $totals = [
            'total_revenue' => $einnahmenSum,
            'total_expense' => $ausgabenSum,
            'net_profit' => $einnahmenSum - $ausgabenSum,
            'mapped_accounts' => $mappingRows->where('source_type', 'account')->pluck('source_public_id')->unique()->count(),
        ];

        // Safe assess quality metrics
        $quality = $this->quality->safeAssess('euer', $period, $totals);
        $issueMessages = [
            'euer_missing_payment_date' => 'Für Direktbelege fehlt das belegte Zahlungsdatum.',
            'euer_payment_without_effective_entry' => 'Zahlungen ohne wirksamen Buchungssatz müssen geprüft werden.',
            'euer_unlinked_correction' => 'Korrekturbuchungen ohne eindeutige Zuordnung müssen geprüft werden.',
        ];
        foreach ($issues as $code => $entries) {
            $entries = array_unique($entries);
            $quality['blocking_errors'][] = [
                'code' => $code, 'severity' => 'error', 'message' => $issueMessages[$code],
                'affected_count' => count($entries),
                'drilldown' => array_values(array_map(fn ($entry) => ['description' => $entry], $entries)),
            ];
        }
        foreach ($this->specialCaseBlockers($period, $mappingRows, $allocations) as $blocker) {
            $quality['blocking_errors'][] = $blocker;
        }
        $quality['status'] = $quality['blocking_errors'] === [] ? (($quality['warnings'] ?? []) === [] ? 'ok' : 'warning') : 'error';

        $data = [
            'form_version' => $formVersion,
            'rows' => array_values($rows),
        ];

        return $this->payload('euer', $period, $data, $totals, $quality, [
            'rows' => $data['rows'],
            'form_version' => $formVersion,
        ]);
    }

    /**
     * @param  Collection<int, mixed>  $mappingRows
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<int, array<string, mixed>>
     */
    private function specialCaseBlockers(ReportPeriod $period, Collection $mappingRows, array $allocations): array
    {
        $blockers = [];

        // 1. Unmapped revenue/expense accounts with payments in period
        $mappedPublicIds = $mappingRows->where('source_type', 'account')->pluck('source_public_id')->unique()->all();
        $unmappedActiveAccounts = [];
        $allocationsByAccount = collect($allocations)->groupBy('account_public_id');

        foreach ($allocationsByAccount as $publicId => $accAllocs) {
            $totalAllocAmt = $accAllocs->sum('amount');
            $firstAlloc = $accAllocs->first();
            $accType = $firstAlloc['account_type'];

            if (in_array($accType, ['revenue', 'expense'], true) && ! in_array($publicId, $mappedPublicIds, true)) {
                $unmappedActiveAccounts[] = [
                    'account_code' => $firstAlloc['account_code'],
                    'account_name' => $firstAlloc['account_name'],
                    'amount' => $totalAllocAmt,
                ];
            }
        }

        if (count($unmappedActiveAccounts) > 0) {
            $blockers[] = [
                'code' => 'euer_unmapped_active_accounts',
                'severity' => 'error',
                'message' => 'Für Ertrags- oder Aufwandskonten mit Zahlungsbewegung fehlt eine eindeutige EÜR-Zuordnung.',
                'affected_count' => count($unmappedActiveAccounts),
                'drilldown' => $unmappedActiveAccounts,
            ];
        }

        // 2. Unsupported tax keys
        $tenantId = $this->queries->tenantId();
        $unsupportedTaxKeys = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.tenant_id', $tenantId)
            ->whereIn('journal_entries.status', $period->statuses())
            ->whereBetween('journal_entries.booking_date', [$period->from->toDateString(), $period->to->toDateString()])
            ->whereNotNull('journal_entry_lines.tax_key')
            ->whereNotIn('journal_entry_lines.tax_key', self::SUPPORTED_TAX_KEYS)
            ->selectRaw('journal_entry_lines.tax_key, count(*) as count')
            ->groupBy('journal_entry_lines.tax_key')
            ->get();

        if ($unsupportedTaxKeys->isNotEmpty()) {
            $blockers[] = [
                'code' => 'euer_unsupported_tax_key',
                'severity' => 'error',
                'message' => 'Nicht unterstützte Steuerfälle gefunden (z.B. Reverse Charge oder innergemeinschaftliche Sachverhalte).',
                'affected_count' => (int) $unsupportedTaxKeys->sum('count'),
                'drilldown' => $unsupportedTaxKeys->map(fn (object $row) => ['tax_key' => $row->tax_key, 'count' => (int) $row->count])->values()->all(),
            ];
        }

        return $blockers;
    }

    private function cashAllocations(ReportPeriod $period, int $tenantId, Collection $accounts, Collection $mappings, array &$issues): array
    {
        $from = $period->from->toDateString();
        $to = $period->to->toDateString();
        $taxes = $mappings->where('source_type', 'account')
            ->whereIn('target_code', ['ust_einnahmen', 'ust_erstattung', 'ust_ausgaben', 'ust_zahlung'])
            ->pluck('target_code', 'source_public_id');
        $offsets = JournalEntry::where('tenant_id', $tenantId)->whereIn('status', JournalEntry::EFFECTIVE_STATUSES)
            ->whereNotNull('corrects_entry_id')->where('booking_date', '<=', $to)->with('lines')->get()->groupBy('corrects_entry_id');
        $offsets = $this->resolveLegacyVatCorrections($tenantId, $from, $to, $accounts, $taxes, $offsets, $issues);

        $allocations = [];
        $payments = Payment::where('tenant_id', $tenantId)->whereNull('reversed_at')->whereBetween('payment_date', [$from, $to])->with('journalEntry')->get();
        foreach ($payments as $payment) {
            $document = $payment->payable_type === 'invoice' ? Invoice::find($payment->payable_id) : Beleg::find($payment->payable_id);
            $entry = $document?->journalEntry;
            $date = $payment->payment_date->toDateString();
            if ($document?->status === 'cancelled' || $entry?->status !== 'posted' || $payment->journalEntry?->status !== 'posted') {
                $issues['euer_payment_without_effective_entry'][] = 'Zahlung #'.$payment->id.' · '.$date;

                continue;
            }

            $outgoing = $document instanceof Invoice || $document->document_type === 'ausgang';
            $side = $outgoing ? 'credit' : 'debit';
            $number = $document instanceof Invoice ? $document->invoice_number : $document->document_number;
            $title = 'Zahlung '.$number.' · '.($document->contact?->name ?? $document->title ?? $number);
            $lines = $entry->lines->where('type', $side);
            $trace = $this->trace($entry, $date, $payment->payable_type, $number, $title);
            array_push($allocations, ...$this->documentAllocations($lines, $side, (int) $lines->sum('amount'), (int) $payment->amount,
                $trace, $offsets->get($entry->id, collect()), $accounts, $taxes, $issues));
        }

        $directBelege = Beleg::where('tenant_id', $tenantId)->whereNull('contact_id')
            ->where('is_paid', true)->whereNotNull('payment_account_id')->whereIn('status', ['paid', 'booked'])
            ->whereDoesntHave('payments')->where(fn ($query) => $query
            ->whereBetween('direct_payment_date', [$from, $to])->orWhere(fn ($legacy) => $legacy
            ->whereNull('direct_payment_date')->whereBetween('document_date', [$from, $to])))
            ->with('journalEntry.lines')->get();
        foreach ($directBelege as $beleg) {
            $entry = $beleg->journalEntry;
            if ($entry?->status !== 'posted') {
                continue;
            }
            if (! $beleg->direct_payment_date) {
                $issues['euer_missing_payment_date'][] = $beleg->document_number.' · '.$beleg->title;

                continue;
            }

            $side = $beleg->document_type === 'ausgang' ? 'credit' : 'debit';
            $trace = $this->trace($entry, $beleg->direct_payment_date->toDateString(), 'beleg', $beleg->document_number, $beleg->title ?: $beleg->document_number);
            array_push($allocations, ...$this->documentAllocations($entry->lines->where('account_id', '!=', $beleg->payment_account_id), $side,
                (int) $beleg->amount, (int) $beleg->amount, $trace, $offsets->get($entry->id, collect()), $accounts, $taxes, $issues));
        }

        $transactions = BankTransaction::where('tenant_id', $tenantId)->where('status', BankTransaction::STATUS_MATCHED)
            ->where('matched_type', 'category')->whereBetween('booking_date', [$from, $to])
            ->whereDoesntHave('payment', fn ($query) => $query->whereNull('reversed_at'))
            ->with(['journalEntry.lines', 'bankAccount'])->get();
        foreach ($transactions as $transaction) {
            $entry = $transaction->journalEntry;
            $bankId = $transaction->bankAccount?->account_id;
            $date = $transaction->booking_date->toDateString();
            if ($entry?->status !== 'posted' || ! $bankId) {
                $issues['euer_payment_without_effective_entry'][] = 'Bankumsatz #'.$transaction->id.' · '.$date;

                continue;
            }

            $title = implode(' · ', array_filter([$transaction->counterparty, $transaction->purpose]));
            $trace = $this->trace($entry, $date, 'bank', (string) $transaction->id, $title ?: $entry->description);
            $lines = $this->correctedLines($entry->lines->where('account_id', '!=', $bankId), $offsets->get($entry->id, collect()), $accounts, $taxes, $trace, $issues);
            foreach ($lines as $line) {
                $account = $accounts->get($line->account_id);
                if (! $this->isEuerAccount($account, $taxes)) {
                    continue;
                }

                $side = match ($taxes->get($account->public_id)) {
                    'ust_einnahmen', 'ust_erstattung' => 'credit',
                    'ust_ausgaben', 'ust_zahlung' => 'debit',
                    default => $account->type === 'revenue' ? 'credit' : 'debit',
                };
                $allocations[] = $this->allocation($account, $line->type === $side ? (int) $line->amount : -(int) $line->amount, $trace);
            }
        }

        return $allocations;
    }

    /**
     * SONDERREGEL für Alt-Vorsteuerkorrekturen (SPEC-14, A4) – bewusst eng gehalten.
     *
     * Hintergrund: Vor SPEC-14 gab es kein Feld `corrects_entry_id`. Bei einem Tenant
     * (Haufe/Lexware-Altdaten, Kleinunternehmer) wurde die Vorsteuer aus Eingangsbelegen
     * per manueller Buchung "Vorsteuerkorrektur <Rechnungsreferenz> ..." auf Aufwand
     * umgebucht (Soll Aufwand / Haben Vorsteuer). Diese Buchungen sind festgeschrieben
     * und dürfen nach GoBD nicht nachträglich verknüpft werden. Ohne Verknüpfung würde
     * die EÜR über `euer_unlinked_correction` gesperrt.
     *
     * Lösung: Die Zuordnung wird nur zur Laufzeit des Berichts hergestellt, das Journal
     * bleibt unverändert. Die App selbst erzeugt solche Texte nicht – die Regel greift
     * also nur bei genau diesem Altdatenmuster (Bedingungen siehe legacyVatOriginal()).
     * Alles, was nicht eindeutig passt, bleibt wie bisher eine Prüfsperre.
     *
     * Der reguläre Weg für ALLE Tenants ist und bleibt: Korrektur stornieren und mit
     * "Korrigierte Buchungs-ID" (corrects_entry_id) neu buchen. Diese Regel nicht auf
     * weitere Textmuster ausweiten – besser wäre eine UI-Aktion "Korrektur verknüpfen".
     * Test: FinomRequirementsTest::test_euer_resolves_only_unambiguous_legacy_vat_corrections
     *
     * @param  array<string, array<int, string>>  $issues
     */
    private function resolveLegacyVatCorrections(int $tenantId, string $from, string $to, Collection $accounts, Collection $taxes, Collection $offsets, array &$issues): Collection
    {
        $inputTax = $accounts->filter(fn ($account) => $taxes->get($account->public_id) === 'ust_ausgaben')->keys();
        if ($inputTax->isEmpty()) {
            return $offsets;
        }

        $expenses = $accounts->where('type', 'expense')->keys();
        $unlinked = JournalEntry::where('tenant_id', $tenantId)->where('status', 'posted')
            ->where('booking_date', '<=', $to)->whereNull('corrects_entry_id')
            ->whereHas('lines', fn ($q) => $q->where('type', 'credit')->whereIn('account_id', $inputTax))
            ->whereHas('lines', fn ($q) => $q->where('type', 'debit')->whereIn('account_id', $expenses))
            ->whereDoesntHave('lines', fn ($q) => $q->whereNotIn('account_id', $inputTax->merge($expenses)->all()))
            ->with('lines')->get();

        // Je Original höchstens eine Alt-Korrektur und nur, wenn es noch keine echte Verknüpfung gibt.
        $candidates = $unlinked->groupBy(fn (JournalEntry $entry) => $this->legacyVatOriginal($entry, $tenantId, $inputTax, $expenses));
        $resolved = collect();
        foreach ($candidates as $originalId => $corrections) {
            if ($originalId !== '' && $corrections->count() === 1 && ! $offsets->has($originalId)) {
                $offsets->put($originalId, $corrections);
                $resolved->push($corrections->first()->id);
            }
        }

        foreach ($unlinked as $entry) {
            if ($entry->booking_date->toDateString() >= $from && ! $resolved->contains($entry->id)) {
                $issues['euer_unlinked_correction'][] = '#'.$entry->id.' · '.$entry->description;
            }
        }

        return $offsets;
    }

    /**
     * Liefert die ID der Original-Buchung zu einer Alt-Vorsteuerkorrektur oder null.
     * Alle Bedingungen müssen erfüllt sein, sonst null (= bleibt Prüfsperre):
     *  - Korrektur festgeschrieben, Text beginnt mit "Vorsteuerkorrektur" und enthält
     *    genau EINE Referenz (Buchstaben + mind. 6 Ziffern, z.B. LX2026020400001)
     *  - genau zwei Zeilen: Soll Aufwandskonto / Haben Vorsteuerkonto, gleicher Betrag
     *  - genau EIN Eingangsbeleg desselben Tenants enthält die Referenz exakt im Titel
     *  - dessen Buchung ist gebucht, selbst keine Korrektur, nicht später datiert
     *  - die Vorsteuer der Original-Buchung auf diesem Konto entspricht exakt dem
     *    Korrekturbetrag (nur vollständige Umbuchungen, keine Teilbeträge)
     * Mehrere Korrekturen auf dasselbe Original werden im Aufrufer ebenfalls gesperrt.
     */
    private function legacyVatOriginal(JournalEntry $correction, int $tenantId, Collection $inputTax, Collection $expenses): ?int
    {
        if (! $correction->locked_at || ! preg_match('/^Vorsteuerkorrektur\b/i', $correction->description)
            || preg_match_all('/\b[a-z]*\d{6,}\b/i', $correction->description, $matches) !== 1
            || $correction->lines->count() !== 2) {
            return null;
        }

        $credit = $correction->lines->firstWhere('type', 'credit');
        $debit = $correction->lines->firstWhere('type', 'debit');
        if (! $credit || ! $debit || ! $inputTax->contains($credit->account_id)
            || ! $expenses->contains($debit->account_id) || $credit->amount !== $debit->amount) {
            return null;
        }

        $reference = $matches[0][0];
        $exactReference = '/\b'.preg_quote($reference, '/').'\b/i';
        $documents = Beleg::where('tenant_id', $tenantId)->where('document_type', 'eingang')
            ->whereLike('title', '%'.$reference.'%')->with('journalEntry.lines')->get()
            ->filter(fn (Beleg $beleg) => preg_match($exactReference, $beleg->title) === 1);
        $original = $documents->count() === 1 ? $documents->first()->journalEntry : null;
        if ($original?->status !== 'posted' || $original->tenant_id !== $tenantId || $original->id === $correction->id
            || $original->corrects_entry_id !== null || $original->booking_date->gt($correction->booking_date)) {
            return null;
        }

        $originalVat = $original->lines->where('account_id', $credit->account_id)->where('type', 'debit')->sum('amount');

        return $originalVat === (int) $credit->amount ? $original->id : null;
    }

    private function correctedLines(Collection $lines, Collection $offsets, Collection $accounts, Collection $taxes, array &$trace, array &$issues): Collection
    {
        foreach ($offsets as $offset) {
            if ($offset->lines->contains(fn ($line) => ! $this->isEuerAccount($accounts->get($line->account_id), $taxes))) {
                $issues['euer_unlinked_correction'][] = '#'.$offset->id.' · '.$offset->description;

                continue;
            }
            $trace['correction_ids'][] = $offset->id;
            $lines = $lines->concat($offset->lines);
        }

        return $lines;
    }

    private function documentAllocations(Collection $lines, string $side, int $gross, int $paid, array $trace, Collection $offsets, Collection $accounts, Collection $taxes, array &$issues): array
    {
        if ($gross <= 0) {
            return [];
        }
        $parts = $this->correctedLines($lines, $offsets, $accounts, $taxes, $trace, $issues)
            ->groupBy('account_id')->map(fn (Collection $group) => $group->sum(
                fn ($line) => $line->type === $side ? (int) $line->amount : -(int) $line->amount,
            ))->filter();
        $allocations = [];
        $allocated = 0;
        foreach ($parts as $accountId => $part) {
            $share = $accountId === $parts->keys()->last() ? $paid - $allocated : (int) round($part * ($paid / $gross));
            $allocated += $share;
            $account = $accounts->get($accountId);
            if ($share !== 0 && $this->isEuerAccount($account, $taxes)) {
                $allocations[] = $this->allocation($account, $share, $trace);
            }
        }

        return $allocations;
    }

    private function isEuerAccount(?object $account, Collection $taxes): bool
    {
        return $account !== null && (in_array($account->type, ['expense', 'revenue'], true) || $taxes->has($account->public_id));
    }

    private function trace(JournalEntry $entry, string $date, string $type, string $number, string $title): array
    {
        return ['date' => $date, 'document_type' => $type, 'document_number' => $number,
            'document_title' => $title, 'journal_entry_id' => $entry->id, 'correction_ids' => []];
    }

    private function allocation(object $account, int $amount, array $trace): array
    {
        return $trace + ['account_code' => $account->code, 'account_name' => $account->name,
            'account_public_id' => $account->public_id, 'account_type' => $account->type, 'amount' => $amount];
    }

    private function tenant(): Tenant
    {
        $tenant = app('currentTenant');
        if (! $tenant instanceof Tenant) {
            $tenant = Tenant::findOrFail($this->queries->tenantId());
        }

        return $tenant;
    }
}
