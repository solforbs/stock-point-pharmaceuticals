<?php

namespace App\Services\Procurement;

use App\Models\GoodsReceiptLine;
use Illuminate\Support\Carbon;

/**
 * PPB / Kenya MoH traceability — the batch number and expiry date keyed from
 * the physical product must equal what the supplier's delivery note (and
 * invoice, when we hold it) say. The comparison is exact: only letter case
 * and whitespace are ignored, never a character of the batch number.
 */
class ReceiptVerificationService
{
    public const VERIFIED = 'VERIFIED';

    public const MISMATCH = 'MISMATCH';

    public const OVERRIDDEN = 'OVERRIDDEN';

    public static function normaliseBatch(?string $batch): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $batch)));
    }

    private static function sameDate(mixed $a, mixed $b): bool
    {
        return Carbon::parse($a)->toDateString() === Carbon::parse($b)->toDateString();
    }

    /**
     * Compare the physical batch/expiry with each supplier document.
     *
     * @param  array{batch_number: ?string, expiry_date: mixed}  $physical
     * @param  array{batch_number?: ?string, expiry_date?: mixed}  $deliveryNote
     * @param  array{batch_number?: ?string, expiry_date?: mixed}  $invoice
     * @return array{status: string, findings: list<array{document: string, field: string, physical: ?string, document_value: ?string}>}
     */
    public function compare(array $physical, array $deliveryNote, array $invoice = []): array
    {
        $findings = [];
        foreach (['delivery_note' => $deliveryNote, 'invoice' => $invoice] as $document => $values) {
            $batch = $values['batch_number'] ?? null;
            $expiry = $values['expiry_date'] ?? null;
            if ($document === 'invoice' && ($batch === null || $batch === '') && empty($expiry)) {
                continue;
            }
            if ($batch === null || $batch === '' || self::normaliseBatch($batch) !== self::normaliseBatch($physical['batch_number'])) {
                $findings[] = ['document' => $document, 'field' => 'batch_number', 'physical' => $physical['batch_number'], 'document_value' => $batch];
            }
            if (empty($expiry) || empty($physical['expiry_date']) || ! self::sameDate($expiry, $physical['expiry_date'])) {
                $findings[] = [
                    'document' => $document, 'field' => 'expiry_date',
                    'physical' => empty($physical['expiry_date']) ? null : Carbon::parse($physical['expiry_date'])->toDateString(),
                    'document_value' => empty($expiry) ? null : Carbon::parse($expiry)->toDateString(),
                ];
            }
        }

        return ['status' => $findings === [] ? self::VERIFIED : self::MISMATCH, 'findings' => $findings];
    }

    /**
     * Re-run the check on a stored receipt line (used when a posted receipt is corrected).
     *
     * @return array{status: string, findings: list<array<string, mixed>>}
     */
    public function compareLine(GoodsReceiptLine $line): array
    {
        return $this->compare(
            ['batch_number' => $line->batch_number, 'expiry_date' => $line->expiry_date],
            ['batch_number' => $line->dn_batch_number, 'expiry_date' => $line->dn_expiry_date],
            ['batch_number' => $line->inv_batch_number, 'expiry_date' => $line->inv_expiry_date],
        );
    }

    /**
     * Does the invoice's batch/expiry appear on any received line of its PO line?
     * Null while nothing has been received against it yet.
     *
     * @param  iterable<GoodsReceiptLine>  $receivedLines
     * @return array{status: string, findings: list<array<string, mixed>>}|null
     */
    public function compareInvoiceLine(?string $batch, mixed $expiry, iterable $receivedLines): ?array
    {
        $received = collect($receivedLines)->filter(fn (GoodsReceiptLine $l) => bccomp((string) $l->qty_accepted, '0', 4) > 0 && $l->goodsReceipt?->status === 'POSTED')->values();
        if ($received->isEmpty()) {
            return null;
        }
        $matches = $received->contains(fn (GoodsReceiptLine $l) => $batch !== null && $batch !== '' && ! empty($expiry)
            && self::normaliseBatch($l->batch_number) === self::normaliseBatch($batch) && self::sameDate($l->expiry_date, $expiry));
        if ($matches) {
            return ['status' => self::VERIFIED, 'findings' => []];
        }

        return ['status' => self::MISMATCH, 'findings' => [[
            'document' => 'invoice', 'field' => 'batch_expiry',
            'physical' => $received->map(fn (GoodsReceiptLine $l) => $l->batch_number.' / '.Carbon::parse($l->expiry_date)->toDateString())->implode(', '),
            'document_value' => trim(($batch ?? '').' / '.(empty($expiry) ? '' : Carbon::parse($expiry)->toDateString()), ' /') ?: null,
        ]]];
    }
}
