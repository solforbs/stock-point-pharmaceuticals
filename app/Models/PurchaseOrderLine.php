<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderLine extends Model
{
    use HasUuids;

    protected $fillable = ['purchase_order_id', 'product_id', 'uom_id', 'qty_ordered', 'unit_price', 'trade_price', 'discount_pct', 'tax_code_id'];

    protected function casts(): array
    {
        return [
            'qty_ordered' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'trade_price' => 'decimal:4',
            'discount_pct' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<GoodsReceiptLine, $this>
     */
    public function goodsReceiptLines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    /**
     * Part 9.2 — outstanding = ordered minus accepted across all GRNs.
     */
    public function qtyOutstanding(): string
    {
        return bcsub((string) $this->qty_ordered, $this->qtyAccepted(), 4);
    }

    /**
     * What has been accepted against this line, in the unit that was ordered.
     * A delivery may be received (or corrected) in another pack of the same
     * product, so those quantities are converted rather than added as they are.
     *
     * @param  iterable<GoodsReceiptLine>|null  $receiptLines  defaults to every receipt of this line
     */
    public function qtyAccepted(?iterable $receiptLines = null): string
    {
        $sameUnit = '0.0000';
        $otherUnitsBase = '0.0000';
        foreach ($receiptLines ?? $this->goodsReceiptLines()->get() as $receiptLine) {
            if ($receiptLine->uom_id === $this->uom_id) {
                $sameUnit = bcadd($sameUnit, (string) $receiptLine->qty_accepted, 4);
            } else {
                $otherUnitsBase = bcadd($otherUnitsBase, $receiptLine->qtyAcceptedBase(), 4);
            }
        }

        if (bccomp($otherUnitsBase, '0', 4) === 0) {
            return $sameUnit;
        }

        $factor = (string) (ProductUom::where('product_id', $this->product_id)->where('uom_id', $this->uom_id)->value('factor_to_base') ?? 1);

        return bcadd($sameUnit, bcdiv($otherUnitsBase, $factor, 4), 4);
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'uom_id');
    }
}
