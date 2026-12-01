<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;

class InvoiceLine extends Model
{
    use HasPublicId;

    public const NOTES_MAX_LENGTH = 2000;

    /**
     * Zerlegt Positions-Notizen für Dompdf in seitenumbruchfähige Tabellenzeilen,
     * ohne innerhalb normaler Absätze künstliche Zeilenumbrüche einzufügen.
     *
     * @return list<string>
     */
    public static function splitNotesForPdf(?string $notes, int $maxBlockLength = 450, int $maxParagraphsPerBlock = 3): array
    {
        $trimmed = trim($notes ?? '');
        if ($trimmed === '') {
            return [];
        }

        $paragraphs = preg_split('/\R/u', $trimmed);
        if ($paragraphs === false) {
            return [$trimmed];
        }

        $blocks = [];
        $buffer = [];
        $bufferLength = 0;

        $flush = static function () use (&$blocks, &$buffer, &$bufferLength): void {
            if ($buffer !== []) {
                $blocks[] = implode("\n", $buffer);
                $buffer = [];
                $bufferLength = 0;
            }
        };

        foreach ($paragraphs as $paragraph) {
            $paragraphLength = mb_strlen($paragraph);

            if ($paragraphLength > $maxBlockLength) {
                $flush();

                preg_match_all('/.{1,'.$maxBlockLength.'}(?:\h+|$)|.{1,'.$maxBlockLength.'}/u', $paragraph, $parts);
                foreach ($parts[0] ?: [$paragraph] as $part) {
                    $blocks[] = rtrim($part, " \t");
                }

                continue;
            }

            if ($buffer !== [] && (count($buffer) >= $maxParagraphsPerBlock || $bufferLength + 1 + $paragraphLength > $maxBlockLength)) {
                $flush();
            }

            $bufferLength = $buffer === [] ? $paragraphLength : $bufferLength + 1 + $paragraphLength;
            $buffer[] = $paragraph;
        }

        $flush();

        return $blocks;
    }

    protected $fillable = [
        'invoice_id',
        'product_id',
        'description',
        'notes',
        'quantity',
        'unit',
        'unit_price',
        'tax_rate',
        'line_total',
        'account_id',
        'cost_center_id',
        'cost_object_id',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function account()
    {
        return $this->belongsTo(\App\Modules\Accounting\Models\Account::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * SPEC-08 (Teil A): überschreibt beim Buchen den Dokument-Default
     * (invoices.project_id -> dessen cost_object_id), falls gesetzt.
     */
    public function costCenter()
    {
        return $this->belongsTo(\App\Modules\Projects\Models\CostCenter::class);
    }

    public function costObject()
    {
        return $this->belongsTo(\App\Modules\Projects\Models\CostObject::class);
    }
}
