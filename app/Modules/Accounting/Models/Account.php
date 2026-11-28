<?php

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicId;

class Account extends Model
{
    use BelongsToTenant, HasPublicId;
    
    protected $guarded = ['id'];
    
    protected $casts = [
        'is_system' => 'boolean',
        'is_generated' => 'boolean',
        'skr03_class' => 'integer',
        'default_tax_rate' => 'decimal:2'
    ];

    // e.g., '8400', 'Erlöse 19% USt', 'revenue', 'UST_19'
    
    public function journalEntryLines()
    {
        return $this->hasMany(\App\Modules\Accounting\Models\JournalEntryLine::class);
    }

    public function effectiveJournalLines()
    {
        return $this->journalEntryLines()->whereHas('journalEntry', fn ($query) => $query
            ->where('tenant_id', $this->tenant_id)
            ->whereIn('status', JournalEntry::EFFECTIVE_STATUSES));
    }

    public function ledgerBalance(?string $before = null): int
    {
        $lines = $this->effectiveJournalLines();
        if ($before !== null) {
            $lines->whereHas('journalEntry', fn ($query) => $query->where('booking_date', '<', $before));
        } else {
            $lines->whereHas('journalEntry', fn ($query) => $query->where('booking_date', '<=', now()->toDateString()));
        }

        $netDebit = (int) $lines->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS net_debit")->value('net_debit');

        return in_array($this->type, ['asset', 'expense'], true) ? $netDebit : -$netDebit;
    }
    
    /**
     * Tax Code Relationship (via default_tax_code)
     */
    public function taxCode()
    {
        return $this->hasOne(\App\Models\TaxCode::class, 'code', 'default_tax_code');
    }
}
