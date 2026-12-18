<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\ProductUom;
use Illuminate\Support\Facades\DB;

/**
 * Part 5.3 — correcting the unit a product is counted in (it was saved as
 * "Each" but is really a bottle or a millilitre). The product's base unit,
 * its base `product_uoms` row and the prices quoted per that unit move
 * together; changing the product alone would leave every screen that reads
 * the unit rows still offering the old one.
 *
 * Only possible while nothing has been recorded in the old unit.
 */
class BaseUnitChange
{
    /** Where a quantity is recorded against a unit; any row there pins it. */
    private const DOCUMENT_TABLES = [
        'purchase_order_lines', 'goods_receipt_lines', 'rfq_lines', 'quotation_lines',
        'sales_order_lines', 'delivery_note_lines', 'sale_lines', 'prescription_lines',
    ];

    /** Rows priced per unit, which follow the unit they were meant for. */
    private const PRICE_TABLES = ['product_prices', 'customer_prices', 'promotion_lines'];

    /** Why the product's base unit cannot become this one, or null when it can. */
    public function refusalReason(Product $product, string $uomId): ?string
    {
        if (DB::table('stock_ledgers')->where('product_id', $product->id)->exists()) {
            return 'The base unit cannot change once stock has moved (Part 5.3). Create a new product instead.';
        }

        foreach (self::DOCUMENT_TABLES as $table) {
            if (DB::table($table)->where('product_id', $product->id)->exists()) {
                return 'The base unit cannot change: this product is already on an order, quotation or other document in its current unit. Create a new product instead.';
            }
        }

        if ($product->uoms()->where('uom_id', $uomId)->where('is_base', false)->exists()) {
            return 'That unit is already set up as a pack unit of this product, so it cannot also be its base unit.';
        }

        return null;
    }

    /** Call only once refusalReason() has returned null, inside a transaction. */
    public function apply(Product $product, string $uomId): void
    {
        $base = $product->uoms()->where('is_base', true)->first();
        $previousUomId = $base?->uom_id ?? $product->base_uom_id;

        $product->update(['base_uom_id' => $uomId]);

        if ($base) {
            $base->update(['uom_id' => $uomId]);
        } else {
            ProductUom::create([
                'product_id' => $product->id, 'uom_id' => $uomId, 'factor_to_base' => 1,
                'is_base' => true, 'is_purchase' => true, 'is_sales' => true,
                'is_default_sales' => ! $product->uoms()->where('is_default_sales', true)->exists(),
            ]);
        }

        foreach (self::PRICE_TABLES as $table) {
            DB::table($table)->where('product_id', $product->id)->where('uom_id', $previousUomId)->update(['uom_id' => $uomId]);
        }
    }
}
