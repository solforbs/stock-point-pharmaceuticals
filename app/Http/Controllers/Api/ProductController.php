<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ProductUom;
use App\Models\Store;
use App\Services\Inventory\BaseUnitChange;
use App\Services\Inventory\InventoryReport;
use App\Services\Pricing\TaxResolver;
use App\Services\Sales\ProductInsight;
use App\Services\Tenancy\TenantRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends ApiController
{
    public function index(Request $request, ProductInsight $insight): JsonResponse
    {
        $this->requirePermission($request, 'product.view');
        $organisationId = $this->organisationId($request);
        $request->validate(['sellable_in_store' => ['nullable', 'uuid']]);

        $allowedSorts = ['name', 'brand_name', 'code', 'default_price', 'created_at'];
        $sortBy = in_array($request->query('sort_by'), $allowedSorts, true) ? $request->query('sort_by') : 'name';
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $products = Product::query()
            ->where('organisation_id', $organisationId)
            ->when($request->string('q')->trim()->isNotEmpty(), function ($query) use ($request) {
                $term = '%'.$request->string('q')->trim().'%';
                $query->where(function ($q) use ($term) {
                    $q->where('name', 'like', $term)
                        ->orWhere('brand_name', 'like', $term)
                        ->orWhere('code', 'like', $term)
                        ->orWhere('sku', 'like', $term);
                });
            })
            ->when($request->filled('barcode'), fn ($q) => $q->whereHas('uoms', fn ($u) => $u->where('barcode', $request->string('barcode'))))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->string('category_id')))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('stock') && $request->user()->can('stock.view'), function ($q) use ($request) {
                $inBranch = $this->branchStockQuery($request)->select('sb.product_id');
                match ((string) $request->string('stock')) {
                    'in_stock' => $q->whereIn('id', (clone $inBranch)->where('sb.qty_on_hand', '>', 0)),
                    'out_of_stock' => $q->whereNotIn('id', (clone $inBranch)->where('sb.qty_on_hand', '>', 0)),
                    'below_reorder' => $q->where('reorder_point', '>', 0)->whereRaw(
                        'reorder_point > COALESCE(('.$this->freeToSellSql().' AND sb.product_id = products.id), 0)',
                        [now()->toDateString(), $this->branchId($request)]
                    ),
                    default => null,
                };
            })
            // The till lists only what it can sell now: released, in date and not held back, in its own store.
            ->when($request->filled('sellable_in_store'), fn ($q) => $q->whereIn('id', DB::table('stock_balances as sb')
                ->join('product_batches as pb', 'pb.id', '=', 'sb.batch_id')
                ->where('sb.store_id', (string) $request->string('sellable_in_store'))
                ->where('pb.status', 'RELEASED')
                ->where('pb.expiry_date', '>=', now()->toDateString())
                ->whereRaw('sb.qty_on_hand - sb.qty_reserved - sb.qty_quarantined > 0')
                ->select('sb.product_id')))
            ->with(['dosageForm', 'category', 'manufacturer', 'baseUom', 'uoms.uom', 'taxCode:id,code,name'])
            ->orderBy($sortBy, $sortDir)
            ->paginate($request->integer('per_page', 25));

        // Part 7.3 — every product row carries its stock in the active
        // branch, so the catalogue and the shelf are one screen.
        if ($request->user()->can('stock.view')) {
            $ids = $products->getCollection()->pluck('id')->all();
            $stock = $this->branchStockQuery($request)
                ->whereIn('sb.product_id', $ids)
                ->groupBy('sb.product_id')
                ->selectRaw('sb.product_id')
                ->selectRaw('SUM(sb.qty_on_hand) as on_hand')
                ->selectRaw('SUM(sb.qty_reserved) as reserved')
                ->selectRaw("SUM(CASE WHEN pb.status = 'RELEASED' AND pb.expiry_date >= ? THEN sb.qty_on_hand - sb.qty_reserved - sb.qty_quarantined ELSE 0 END) as free_to_sell", [now()->toDateString()])
                ->selectRaw("MIN(CASE WHEN pb.status = 'RELEASED' AND sb.qty_on_hand > 0 THEN pb.expiry_date END) as nearest_expiry")
                ->get()->keyBy('product_id');

            // The same stock split by store, so the master list shows where it sits.
            $byStore = $this->branchStockQuery($request)
                ->whereIn('sb.product_id', $ids)
                ->groupBy('sb.product_id', 'st.id', 'st.code', 'st.is_sellable')
                ->selectRaw('sb.product_id, st.id as store_id, st.code as store_code, st.is_sellable')
                ->selectRaw('SUM(sb.qty_on_hand) as on_hand')
                ->selectRaw("SUM(CASE WHEN pb.status = 'RELEASED' AND pb.expiry_date >= ? THEN sb.qty_on_hand - sb.qty_reserved - sb.qty_quarantined ELSE 0 END) as free_to_sell", [now()->toDateString()])
                ->havingRaw('SUM(sb.qty_on_hand) > 0')
                ->orderBy('st.code')
                ->get()->groupBy('product_id');

            $products->getCollection()->transform(function (Product $p) use ($stock, $byStore) {
                $row = $stock->get($p->id);

                return $p->toArray() + ['stock' => [
                    'on_hand' => number_format((float) ($row->on_hand ?? 0), 4, '.', ''),
                    'reserved' => number_format((float) ($row->reserved ?? 0), 4, '.', ''),
                    'free_to_sell' => number_format(max(0, (float) ($row->free_to_sell ?? 0)), 4, '.', ''),
                    'nearest_expiry' => $row->nearest_expiry ?? null,
                    'by_store' => ($byStore->get($p->id) ?? collect())->map(fn ($s) => [
                        'store_id' => $s->store_id,
                        'store_code' => $s->store_code,
                        'is_sellable' => (bool) $s->is_sellable,
                        'on_hand' => number_format((float) $s->on_hand, 4, '.', ''),
                        'free_to_sell' => number_format(max(0, (float) $s->free_to_sell), 4, '.', ''),
                    ])->values()->all(),
                ]];
            });
        }

        // The distributor's last price beside the stock — cost is need-to-know.
        if ($request->user()->can('product.cost.view')) {
            $lastPurchases = $insight->lastPurchases($products->getCollection()->pluck('id')->all(), $this->branchId($request));
            $products->getCollection()->transform(function ($p) use ($lastPurchases) {
                $row = is_array($p) ? $p : $p->toArray();

                return $row + ['last_purchase' => $lastPurchases[$row['id']] ?? null];
            });
        }

        return response()->json($products);
    }

    /** stock_balances for the active branch's stores, joined to their batch. */
    private function branchStockQuery(Request $request): Builder
    {
        return DB::table('stock_balances as sb')
            ->join('product_batches as pb', 'pb.id', '=', 'sb.batch_id')
            ->join('stores as st', 'st.id', '=', 'sb.store_id')
            ->where('st.branch_id', $this->branchId($request))
            ->whereNotIn('st.id', Store::outsideBusinessMode());
    }

    /** Correlated free-to-sell for products.id; bindings: today, branch id. */
    private function freeToSellSql(): string
    {
        return "SELECT SUM(CASE WHEN pb.status = 'RELEASED' AND pb.expiry_date >= ? THEN sb.qty_on_hand - sb.qty_reserved - sb.qty_quarantined ELSE 0 END)
            FROM stock_balances sb JOIN product_batches pb ON pb.id = sb.batch_id JOIN stores st ON st.id = sb.store_id WHERE st.branch_id = ?".Store::businessModeSql('st');
    }

    public function show(Request $request, string $product, ProductInsight $insight): JsonResponse
    {
        $this->requirePermission($request, 'product.view');
        $organisationId = $this->organisationId($request);

        $product = Product::with(['dosageForm', 'category', 'manufacturer', 'baseUom', 'taxCode', 'uoms.uom', 'prices.priceList', 'discountPolicy'])
            ->where('organisation_id', $organisationId)
            ->findOrFail($product);

        // The supplier's last trade price, discount and net cost — cost is need-to-know.
        if (! $request->user()->can('product.cost.view')) {
            return response()->json($product);
        }

        return response()->json($product->toArray() + [
            'last_purchase' => $insight->lastPurchases([$product->id], $this->branchId($request))[$product->id] ?? null,
        ]);
    }

    /** GET /api/products/{id}/stock — eight quantity states across all stores (Part 21.3). */
    public function stock(Request $request, string $product, InventoryReport $report): JsonResponse
    {
        $this->requirePermission($request, 'stock.view');
        $organisationId = $this->organisationId($request);
        $product = Product::where('organisation_id', $organisationId)->findOrFail($product);

        $rows = $report->stockStates($organisationId, $product->id);
        if (! $request->user()->can('product.cost.view')) {
            foreach ($rows as &$row) {
                unset($row['value_at_cost']);
                foreach ($row['batches'] as &$b) {
                    unset($b['wac']);
                }
            }
        }

        return response()->json(['product' => $product->only(['id', 'code', 'name']), 'stores' => $rows]);
    }

    /**
     * GET /api/products/{id}/insight — the POS line's side panel: buying,
     * trade and retail prices per unit and per pack, VAT treatment, the
     * margin floor, the usual selling price and in-stock alternatives.
     */
    public function insight(Request $request, string $product, ProductInsight $insight): JsonResponse
    {
        $this->requirePermission($request, 'product.view');
        $organisationId = $this->organisationId($request);
        $branchId = $this->branchId($request);

        $data = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('branch_id', $branchId)],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('organisation_id', $organisationId)],
            'buyer_type' => ['nullable', 'in:WALK_IN,CHEMIST,CLINIC,HOSPITAL,GOVERNMENT,NGO'],
        ]);

        $product = Product::where('organisation_id', $organisationId)->findOrFail($product);

        return response()->json($insight->for($product, [
            'organisation_id' => $organisationId,
            'branch_id' => $branchId,
            'store_id' => $data['store_id'],
            'customer_id' => $data['customer_id'] ?? null,
            'buyer_type' => $data['buyer_type'] ?? null,
            'user_id' => $request->user()->id,
        ], $request->user()->can('product.cost.view')));
    }

    /**
     * GET /api/products/{id}/selling-prices?uom_id= — the product's current
     * row on every active price list in one unit, for the goods receipt's
     * "Selling prices" panel. Price setting is need-to-know, so this is
     * behind the same permission as the price-list screen.
     */
    public function sellingPrices(Request $request, string $product, TaxResolver $tax): JsonResponse
    {
        $this->requirePermission($request, 'price.manage');
        $organisationId = $this->organisationId($request);

        $data = $request->validate([
            'uom_id' => ['required', 'uuid', TenantRules::exists('units_of_measure')],
        ]);

        $product = Product::where('organisation_id', $organisationId)->findOrFail($product);
        $today = now()->toDateString();

        $lists = PriceList::where('organisation_id', $organisationId)
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->with(['tier:id,code,name', 'branch:id,code,name'])
            ->orderByDesc('priority')->orderBy('code')
            ->get();

        $current = ProductPrice::whereIn('price_list_id', $lists->modelKeys())
            ->where('product_id', $product->id)
            ->where('uom_id', $data['uom_id'])
            ->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderByDesc('effective_from')
            ->get()
            ->unique('price_list_id')
            ->keyBy('price_list_id');

        return response()->json([
            'product_id' => $product->id,
            'uom_id' => $data['uom_id'],
            'tax_rate_pct' => $tax->resolve($product, null)['rate_pct'],
            'lists' => $lists->map(fn (PriceList $list) => [
                'price_list' => $list->only(['id', 'code', 'name', 'sale_mode', 'prices_include_tax', 'tier', 'branch']),
                'current' => $current->get($list->id)?->only(['id', 'factor_type', 'unit_price', 'factor_value', 'effective_from']),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'product.create');

        $organisationId = $this->organisationId($request);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255', Rule::unique('products', 'code')->where('organisation_id', $organisationId)],
            'sku' => ['nullable', 'string', 'max:255', Rule::unique('products', 'sku')->where('organisation_id', $organisationId)],
            'gtin' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'strength' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'dosage_form_id' => ['nullable', 'uuid', TenantRules::exists('dosage_forms')],
            'category_id' => ['nullable', 'uuid', TenantRules::exists('product_categories')],
            'manufacturer_id' => ['nullable', 'uuid', TenantRules::exists('manufacturers')],
            'base_uom_id' => ['required', 'uuid', TenantRules::exists('units_of_measure')],
            'tax_code_id' => ['nullable', 'uuid', TenantRules::exists('tax_codes')],
            'storage_condition_id' => ['nullable', 'uuid', TenantRules::exists('storage_conditions')],
            'is_discrete' => ['boolean'],
            'pack_integrity' => ['boolean'],
            'requires_batch' => ['boolean'],
            'reorder_point' => ['numeric', 'min:0'],
            'safety_stock' => ['numeric', 'min:0'],
            'lead_time_days' => ['integer', 'min:0'],
            'default_price' => ['nullable', 'numeric', 'min:0'],
            'uoms' => ['nullable', 'array'],
            'uoms.*.uom_id' => ['required', 'uuid', TenantRules::exists('units_of_measure')],
            'uoms.*.factor_to_base' => ['required', 'integer', 'min:2'],
            'uoms.*.is_purchase' => ['nullable', 'boolean'],
            'uoms.*.is_sales' => ['nullable', 'boolean'],
            'uoms.*.is_default_sales' => ['nullable', 'boolean'],
            'uoms.*.barcode' => ['nullable', 'string', 'max:64', Rule::unique('product_uoms', 'barcode')->where(fn ($q) => $q->whereIn('product_id', Product::select('id')))],
        ]);

        $product = DB::transaction(function () use ($validated, $organisationId, $request) {
            $product = Product::create([
                ...collect($validated)->except('uoms')->all(),
                'organisation_id' => $organisationId,
                'is_active' => true,
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ]);

            // A product cannot be sold or converted without at least its base
            // UOM row (Product::toBase()/fromBase() depend on it) — created
            // here so a freshly-created product is immediately usable.
            ProductUom::create([
                'product_id' => $product->id,
                'uom_id' => $validated['base_uom_id'],
                'factor_to_base' => 1,
                'is_base' => true,
                'is_purchase' => true,
                'is_sales' => true,
                'is_default_sales' => empty($validated['uoms']),
            ]);

            foreach ($validated['uoms'] ?? [] as $uom) {
                ProductUom::create([
                    'product_id' => $product->id,
                    'uom_id' => $uom['uom_id'],
                    'factor_to_base' => $uom['factor_to_base'],
                    'is_base' => false,
                    'is_purchase' => (bool) ($uom['is_purchase'] ?? false),
                    'is_sales' => (bool) ($uom['is_sales'] ?? true),
                    'is_default_sales' => (bool) ($uom['is_default_sales'] ?? false),
                    'barcode' => $uom['barcode'] ?? null,
                ]);
            }

            AuditLog::record('PRODUCT_CREATED', 'product', $product->id, [
                'reference' => $product->code,
                'after_json' => $validated,
            ]);

            return $product;
        });

        return response()->json($product->load(['baseUom', 'uoms.uom']), 201);
    }

    /** PATCH /api/products/{id} — base UOM immutable once stock exists (Part 5.3). */
    public function update(Request $request, string $product, BaseUnitChange $baseUnit): JsonResponse
    {
        $this->requirePermission($request, 'product.edit');
        $organisationId = $this->organisationId($request);
        $product = Product::where('organisation_id', $organisationId)->findOrFail($product);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'strength' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'category_id' => ['nullable', 'uuid', TenantRules::exists('product_categories')],
            'dosage_form_id' => ['nullable', 'uuid', TenantRules::exists('dosage_forms')],
            'manufacturer_id' => ['nullable', 'uuid', TenantRules::exists('manufacturers')],
            'tax_code_id' => ['nullable', 'uuid', TenantRules::exists('tax_codes')],
            'storage_condition_id' => ['nullable', 'uuid', TenantRules::exists('storage_conditions')],
            'base_uom_id' => ['sometimes', 'uuid', TenantRules::exists('units_of_measure')],
            'pack_integrity' => ['sometimes', 'boolean'],
            'reorder_point' => ['sometimes', 'numeric', 'min:0'],
            'safety_stock' => ['sometimes', 'numeric', 'min:0'],
            'lead_time_days' => ['sometimes', 'integer', 'min:0'],
            'default_price' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $newBaseUomId = $validated['base_uom_id'] ?? null;
        $changesBaseUnit = $newBaseUomId !== null && $newBaseUomId !== $product->base_uom_id;
        if ($changesBaseUnit && ($reason = $baseUnit->refusalReason($product, $newBaseUomId))) {
            return $this->error('BASE_UOM_LOCKED', $reason, 422);
        }

        DB::transaction(function () use ($product, $validated, $request, $baseUnit, $newBaseUomId, $changesBaseUnit) {
            $original = $product->getRawOriginal();
            if ($changesBaseUnit) {
                $baseUnit->apply($product, $newBaseUomId);
            }
            $product->update(Arr::except($validated, 'base_uom_id') + ['updated_by' => $request->user()->id]);
            $changed = array_values(array_diff(array_keys($product->getChanges()), ['updated_by', 'updated_at']));
            if ($changesBaseUnit) {
                $changed = array_values(array_unique([...$changed, 'base_uom_id']));
            }

            if ($changed !== []) {
                AuditLog::record('PRODUCT_UPDATED', 'product', $product->id, [
                    'reference' => $product->code,
                    'before_json' => array_intersect_key($original, array_flip($changed)),
                    'after_json' => array_intersect_key($product->getAttributes(), array_flip($changed)),
                    'changed_fields' => $changed,
                ]);
            }
        });

        return response()->json($product->fresh(['baseUom', 'uoms.uom']));
    }
}
