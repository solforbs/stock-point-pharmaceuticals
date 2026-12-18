<?php

namespace App\Http\Controllers\Api;

use App\Mail\PurchaseOrderSentMail;
use App\Models\AccountsPayable;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\NumberSequence;
use App\Models\Organisation;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductUom;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\TaxCode;
use App\Services\Finance\NoOpenPeriodException;
use App\Services\Notifications\Notifier;
use App\Services\Pricing\PriceListWriter;
use App\Services\Procurement\GoodsReceiptCorrectionBlockedException;
use App\Services\Procurement\GoodsReceiptCorrectionService;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\PurchaseOrderImportService;
use App\Services\Procurement\PurchaseOrderImportValidationException;
use App\Services\Procurement\ReceiptVerificationService;
use App\Services\Procurement\SupplierPaymentService;
use App\Services\Procurement\ThreeWayMatchService;
use App\Services\Procurement\TradeTerms;
use App\Services\Tenancy\TenantRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProcurementController extends ApiController
{
    public function suppliers(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'supplier.view');

        $allowedSorts = ['name', 'code', 'licence_expiry', 'payment_terms_days', 'created_at'];
        $sortBy = in_array($request->query('sort_by'), $allowedSorts, true) ? $request->query('sort_by') : 'name';
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $suppliers = Supplier::where('organisation_id', $this->organisationId($request))
            ->when($request->string('q')->trim()->isNotEmpty(), fn ($q) => $q->where('name', 'like', '%'.$request->string('q')->trim().'%'))
            ->orderBy($sortBy, $sortDir)
            ->paginate($request->integer('per_page', 25));

        $suppliers->getCollection()->transform(fn (Supplier $s) => $s->toArray() + ['payable_balance' => AccountsPayable::balanceFor($s->id)]);

        return response()->json($suppliers);
    }

    public function supplier(Request $request, string $supplier): JsonResponse
    {
        $this->requirePermission($request, 'supplier.view');

        $supplier = Supplier::where('organisation_id', $this->organisationId($request))->findOrFail($supplier);

        return response()->json($supplier->toArray() + ['payable_balance' => AccountsPayable::balanceFor($supplier->id)]);
    }

    /** POST /api/suppliers — Part 9.6 supplier master. */
    public function storeSupplier(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'supplier.manage');
        $organisationId = $this->organisationId($request);

        $data = $request->validate($this->supplierRules($organisationId, null));
        $supplier = Supplier::create($data + [
            'organisation_id' => $organisationId,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        AuditLog::record('SUPPLIER_CREATED', 'supplier', $supplier->id, ['reference' => $supplier->code]);

        return response()->json($supplier->fresh(), 201);
    }

    /** PATCH /api/suppliers/{id} — status, licence, terms and bank details; bank changes are audited by field, not value (Part 19.2). */
    public function updateSupplier(Request $request, string $supplier): JsonResponse
    {
        $this->requirePermission($request, 'supplier.manage');
        $organisationId = $this->organisationId($request);
        $supplier = Supplier::where('organisation_id', $organisationId)->findOrFail($supplier);

        $data = $request->validate($this->supplierRules($organisationId, $supplier));
        $audited = ['status', 'is_active', 'licence_number', 'licence_expiry', 'payment_terms_days', 'lead_time_days'];
        $before = $supplier->only($audited);
        $supplier->update($data + ['updated_by' => $request->user()->id]);

        AuditLog::record('SUPPLIER_UPDATED', 'supplier', $supplier->id, [
            'reference' => $supplier->code,
            'before_json' => $before,
            'after_json' => $supplier->fresh()->only($audited) + ['changed_fields' => array_keys($data)],
        ]);

        return response()->json($supplier->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    private function supplierRules(string $organisationId, ?Supplier $existing): array
    {
        $required = $existing ? 'sometimes' : 'required';

        return [
            'code' => [$required, 'string', 'max:30', Rule::unique('suppliers', 'code')->where('organisation_id', $organisationId)->ignore($existing?->id)],
            'name' => [$required, 'string', 'max:150'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'licence_number' => ['nullable', 'string', 'max:100'],
            'licence_expiry' => ['nullable', 'date'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'currency' => ['nullable', 'string', 'size:3'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account' => ['nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED,BLACKLISTED'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** POST /api/purchase-orders — supplier must be active and licensed (Part 9.6). */
    public function storePurchaseOrder(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'po.create');

        $data = $request->validate($this->purchaseOrderRules());
        $data['lines'] = array_map(fn (array $line) => TradeTerms::applyTo($line, 'unit_price'), $data['lines']);

        $supplier = Supplier::findOrFail($data['supplier_id']);
        if ($supplier->status !== 'ACTIVE' || ! $supplier->is_active) {
            return $this->error('SUPPLIER_BLOCKED', "Supplier {$supplier->name} is {$supplier->status}; no purchase order may be raised.", 422);
        }
        if ($supplier->licence_expiry && $supplier->licence_expiry->isPast()) {
            return $this->error('SUPPLIER_LICENCE_EXPIRED', "Supplier {$supplier->name}'s licence expired on {$supplier->licence_expiry->toDateString()}.", 422, ['expiry_date' => $supplier->licence_expiry->toDateString()]);
        }

        $branchId = $this->branchId($request);
        $po = DB::transaction(function () use ($data, $branchId, $request) {
            $po = PurchaseOrder::create([
                'doc_number' => NumberSequence::next($this->organisationId($request), 'PO', $branchId, 'PO'),
                'supplier_id' => $data['supplier_id'],
                'branch_id' => $branchId,
                'status' => 'DRAFT',
                'created_by' => $request->user()->id,
                'expected_date' => $data['expected_date'] ?? null,
                'transport_cost' => (string) ($data['transport_cost'] ?? '0'),
            ]);
            foreach ($data['lines'] as $line) {
                PurchaseOrderLine::create(['purchase_order_id' => $po->id] + collect($line)->only(['product_id', 'uom_id', 'qty_ordered', 'unit_price', 'trade_price', 'discount_pct', 'tax_code_id'])->all());
            }
            AuditLog::record('PO_CREATED', 'purchase_order', $po->id, ['reference' => $po->doc_number]);

            return $po;
        });

        return response()->json($po->load('lines'), 201);
    }

    /**
     * PATCH /api/purchase-orders/{po} — amend supplier, expected date,
     * transport and lines. A draft is edited freely; an approved or sent
     * order with nothing against it is a commitment, so editing it needs a
     * reason and sends it back to DRAFT for re-approval. Once goods are
     * received or invoiced, products can still be added and unused lines
     * removed, but received lines are kept (same product and unit, never
     * ordered below what arrived, price fixed once invoiced); that needs a
     * reason and the po.approve permission, and the order stays as it is.
     */
    public function updatePurchaseOrder(Request $request, string $po): JsonResponse
    {
        $this->requirePermission($request, 'po.create');

        $order = $this->findPo($request, $po);
        if ($order->is_draft) {
            return $this->error('INVALID_STATE', "Purchase order {$order->doc_number} is an unposted draft; change it through the draft form.", 409);
        }
        if (! in_array($order->status, ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'SENT', 'PARTIALLY_RECEIVED', 'RECEIVED'], true)) {
            return $this->error('INVALID_STATE', "Purchase order {$order->doc_number} is {$order->status}; it can no longer be edited.", 409);
        }
        $order->load('lines');
        $hasActivity = $order->goodsReceipts()->exists() || SupplierInvoiceLine::whereIn('purchase_order_line_id', $order->lines->pluck('id'))->exists();
        $reopening = ! $hasActivity && in_array($order->status, ['APPROVED', 'SENT'], true);
        if ($hasActivity && ! $request->user()->can('po.approve')) {
            return $this->error('FORBIDDEN', "Changing an order that already has goods received or an invoice needs the 'po.approve' permission.", 403);
        }

        $data = $request->validate([
            'supplier_id' => ['required', 'uuid', TenantRules::exists('suppliers')],
            'expected_date' => ['nullable', 'date'],
            'transport_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'reason' => [$reopening || $hasActivity ? 'required' : 'nullable', 'string', 'min:5', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['nullable', 'uuid'],
            'lines.*.product_id' => ['required', 'uuid', TenantRules::exists('products')],
            'lines.*.uom_id' => ['required', 'uuid', function (string $attribute, mixed $value, \Closure $fail) {
                preg_match('/lines\.(\d+)\.uom_id$/', $attribute, $matches);
                if (! isset($matches[1])) {
                    return;
                }

                $productId = request()->input('lines.'.$matches[1].'.product_id');
                if (! $productId || ! Product::whereKey($productId)->whereHas('uoms', fn ($query) => $query->where('uom_id', $value))->exists()) {
                    $fail('The selected UOM is not available for this product.');
                }
            }, TenantRules::exists('units_of_measure')],
            'lines.*.qty_ordered' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['nullable', 'required_without:lines.*.trade_price', 'numeric', 'min:0'],
            'lines.*.trade_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_code_id' => ['nullable', 'uuid', TenantRules::exists('tax_codes')],
        ]);
        $data['lines'] = array_map(fn (array $line) => TradeTerms::applyTo($line, 'unit_price'), $data['lines']);

        $supplier = Supplier::findOrFail($data['supplier_id']);
        if ($supplier->status !== 'ACTIVE' || ! $supplier->is_active) {
            return $this->error('SUPPLIER_BLOCKED', "Supplier {$supplier->name} is {$supplier->status}; no purchase order may be raised.", 422);
        }
        if ($supplier->licence_expiry && $supplier->licence_expiry->isPast()) {
            return $this->error('SUPPLIER_LICENCE_EXPIRED', "Supplier {$supplier->name}'s licence expired on {$supplier->licence_expiry->toDateString()}.", 422, ['expiry_date' => $supplier->licence_expiry->toDateString()]);
        }

        $locked = $hasActivity ? $this->lockedPoLines($order, $data['lines']) : [];
        if (is_string($locked)) {
            return $this->error('PO_LINE_LOCKED', $locked, 422);
        }

        $previousStatus = $order->status;
        $before = $order->lines->map(fn ($l) => ['product_id' => $l->product_id, 'qty_ordered' => (string) $l->qty_ordered, 'unit_price' => (string) $l->unit_price])->all();
        DB::transaction(function () use ($order, $data, $reopening, $hasActivity) {
            $order->update([
                'supplier_id' => $data['supplier_id'],
                'expected_date' => $data['expected_date'] ?? null,
                'transport_cost' => (string) ($data['transport_cost'] ?? '0'),
            ] + ($reopening ? ['status' => 'DRAFT', 'sent_at' => null] : []));
            $fields = ['product_id', 'uom_id', 'qty_ordered', 'unit_price', 'trade_price', 'discount_pct', 'tax_code_id'];
            if ($hasActivity) {
                // Lines are updated in place so receipts and invoices keep pointing at them.
                $keep = collect($data['lines'])->pluck('id')->filter()->all();
                $order->lines()->whereNotIn('id', $keep)->delete();
                foreach ($data['lines'] as $line) {
                    $attributes = collect($line)->only($fields)->all();
                    if (! empty($line['id'])) {
                        $order->lines()->whereKey($line['id'])->first()->update($attributes);
                    } else {
                        PurchaseOrderLine::create(['purchase_order_id' => $order->id] + $attributes);
                    }
                }
                app(GoodsReceiptService::class)->refreshStatusOf($order);
            } else {
                $order->lines()->delete();
                foreach ($data['lines'] as $line) {
                    PurchaseOrderLine::create(['purchase_order_id' => $order->id] + collect($line)->only($fields)->all());
                }
            }
        });

        $order->refresh()->load('lines');
        AuditLog::record('PO_UPDATED', 'purchase_order', $order->id, [
            'reference' => $order->doc_number,
            'reason' => $data['reason'] ?? null,
            'before_json' => ['status' => $previousStatus, 'lines' => $before],
            'after_json' => ['status' => $order->status, 'lines' => $order->lines->map(fn ($l) => ['product_id' => $l->product_id, 'qty_ordered' => (string) $l->qty_ordered, 'unit_price' => (string) $l->unit_price])->all()],
        ]);

        return response()->json($order->fresh('lines'));
    }

    /**
     * The rules for amending an order that already has receipts or invoices:
     * returns an error message, or the ids of the lines that are locked.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<string>|string
     */
    private function lockedPoLines(PurchaseOrder $order, array $lines): array|string
    {
        $sent = collect($lines)->filter(fn ($l) => ! empty($l['id']))->keyBy('id');
        $locked = [];
        foreach ($order->lines as $existing) {
            $received = $existing->goodsReceiptLines()->get()->reduce(fn (string $sum, GoodsReceiptLine $g) => bcadd($sum, $g->qtyAcceptedBase(), 4), '0.0000');
            $invoiced = SupplierInvoiceLine::where('purchase_order_line_id', $existing->id)->exists();
            $name = Product::whereKey($existing->product_id)->value('name') ?? $existing->product_id;
            $isLocked = $existing->goodsReceiptLines()->exists() || $invoiced;
            if (! $isLocked) {
                continue;
            }
            $locked[] = (string) $existing->id;
            $line = $sent->get($existing->id);
            if (! $line) {
                return "{$name} has goods received or an invoice against it and cannot be removed from the order.";
            }
            if ($line['product_id'] !== $existing->product_id || $line['uom_id'] !== $existing->uom_id) {
                return "{$name} has goods received or an invoice against it; its product and unit cannot change.";
            }
            $factor = (string) (ProductUom::where('product_id', $existing->product_id)->where('uom_id', $existing->uom_id)->value('factor_to_base') ?? 1);
            if (bccomp(bcmul((string) $line['qty_ordered'], $factor, 4), $received, 4) < 0) {
                return "{$name}: the quantity cannot be set below what has already been received.";
            }
            if ($invoiced && bccomp((string) $line['unit_price'], (string) $existing->unit_price, 4) !== 0) {
                return "{$name} is already invoiced; its price cannot change.";
            }
        }
        foreach ($sent as $id => $line) {
            if (! $order->lines->contains('id', $id)) {
                return 'A line in the request does not belong to this order.';
            }
        }

        return $locked;
    }

    /**
     * The rules a purchase order passes to be posted. A draft is held to these
     * only when it is posted; while it is being written, purchaseOrderDraftRules() applies.
     *
     * @return array<string, mixed>
     */
    private function purchaseOrderRules(): array
    {
        return [
            'supplier_id' => ['required', 'uuid', TenantRules::exists('suppliers')],
            'expected_date' => ['nullable', 'date'],
            'transport_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'uuid', TenantRules::exists('products')],
            'lines.*.uom_id' => ['required', 'uuid', function (string $attribute, mixed $value, \Closure $fail) {
                preg_match('/lines\.(\d+)\.uom_id$/', $attribute, $matches);
                if (! isset($matches[1])) {
                    return;
                }

                $productId = request()->input('lines.'.$matches[1].'.product_id');
                if (! $productId || ! Product::whereKey($productId)->whereHas('uoms', fn ($query) => $query->where('uom_id', $value))->exists()) {
                    $fail('The selected UOM is not available for this product.');
                }
            }, TenantRules::exists('units_of_measure')],
            'lines.*.qty_ordered' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['nullable', 'required_without:lines.*.trade_price', 'numeric', 'min:0'],
            'lines.*.trade_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_code_id' => ['nullable', 'uuid', TenantRules::exists('tax_codes')],
        ];
    }

    /**
     * The rules an autosaved purchase order draft passes. They take whatever has
     * been typed so far, partial numbers included; posting applies purchaseOrderRules().
     *
     * @return array<string, mixed>
     */
    private function purchaseOrderDraftRules(): array
    {
        return [
            'supplier_id' => ['nullable', 'uuid', TenantRules::exists('suppliers')],
            'expected_date' => ['nullable', 'date'],
            'transport_cost' => ['nullable', 'string', 'max:20'],
            'lines' => ['present', 'array', 'max:500'],
            'lines.*.key' => ['nullable', 'string', 'max:100'],
            'lines.*.product' => ['nullable', 'array'],
            'lines.*.product_id' => ['nullable', 'uuid', TenantRules::exists('products')],
            'lines.*.uom_id' => ['nullable', 'uuid', TenantRules::exists('units_of_measure')],
            'lines.*.qty_ordered' => ['nullable', 'string', 'max:20'],
            'lines.*.unit_price' => ['nullable', 'string', 'max:20'],
            'lines.*.trade_price' => ['nullable', 'string', 'max:20'],
            'lines.*.discount_pct' => ['nullable', 'string', 'max:20'],
            'lines.*.tax_code_id' => ['nullable', 'uuid', TenantRules::exists('tax_codes')],
        ];
    }

    /**
     * The entries a purchase order draft keeps between saves.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function purchaseOrderDraftPayload(array $data): array
    {
        return [
            'supplier_id' => $data['supplier_id'] ?? null,
            'expected_date' => $data['expected_date'] ?? null,
            'transport_cost' => $data['transport_cost'] ?? null,
            'lines' => array_values(array_map(fn (array $line) => [
                'key' => $line['key'] ?? null,
                'product' => $line['product'] ?? null,
                'product_id' => $line['product_id'] ?? null,
                'uom_id' => $line['uom_id'] ?? null,
                'qty_ordered' => $line['qty_ordered'] ?? null,
                'unit_price' => $line['unit_price'] ?? null,
                'trade_price' => $line['trade_price'] ?? null,
                'discount_pct' => $line['discount_pct'] ?? null,
                'tax_code_id' => $line['tax_code_id'] ?? null,
            ], $data['lines'] ?? [])),
        ];
    }

    /** POST /api/purchase-orders/drafts — opens a new purchase order as a draft. It takes its document number now and is autosaved until posted. */
    public function createPurchaseOrderDraft(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'po.create');

        $data = $request->validate([
            'supplier_id' => ['nullable', 'uuid', TenantRules::exists('suppliers')],
        ]);

        $branchId = $this->branchId($request);
        $po = PurchaseOrder::create([
            'doc_number' => NumberSequence::next($this->organisationId($request), 'PO', $branchId, 'PO'),
            'supplier_id' => $data['supplier_id'] ?? null,
            'branch_id' => $branchId,
            'status' => 'DRAFT',
            'is_draft' => true,
            'created_by' => $request->user()->id,
            'draft_payload' => $this->purchaseOrderDraftPayload($data),
            'draft_revision' => 0,
        ]);
        AuditLog::record('PO_DRAFT_CREATED', 'purchase_order', $po->id, ['reference' => $po->doc_number]);

        return response()->json($po->load('lines'), 201);
    }

    /**
     * PUT /api/purchase-orders/{po}/draft — autosave. base_revision is the revision
     * the client last saw; a save against an older one is refused (DRAFT_CONFLICT),
     * so changes made in another window are never overwritten silently.
     */
    public function savePurchaseOrderDraft(Request $request, string $po): JsonResponse
    {
        $this->requirePermission($request, 'po.create');
        $order = $this->findPo($request, $po);
        if (! $order->is_draft) {
            return $this->notADraft($order->doc_number);
        }

        $data = $request->validate(['base_revision' => ['required', 'integer', 'min:0']] + $this->purchaseOrderDraftRules());

        $conflict = $this->writeDraftRevision($order, (int) $data['base_revision'], [
            'supplier_id' => $data['supplier_id'] ?? null,
            'expected_date' => $data['expected_date'] ?? null,
            'draft_payload' => $this->purchaseOrderDraftPayload($data),
        ]);

        return $conflict ?? response()->json($order->refresh()->load('lines'));
    }

    /**
     * POST /api/purchase-orders/{po}/post — posts a draft. Its entries are checked in
     * full and written as the order's lines; from here it is approved and sent like any other order.
     */
    public function postPurchaseOrder(Request $request, string $po): JsonResponse
    {
        $this->requirePermission($request, 'po.create');
        $order = $this->findPo($request, $po);
        if (! $order->is_draft) {
            return $this->notADraft($order->doc_number);
        }

        $data = $request->validate(['base_revision' => ['required', 'integer', 'min:0']] + $this->purchaseOrderRules());
        $data['lines'] = array_map(fn (array $line) => TradeTerms::applyTo($line, 'unit_price'), $data['lines']);

        $supplier = Supplier::findOrFail($data['supplier_id']);
        if ($supplier->status !== 'ACTIVE' || ! $supplier->is_active) {
            return $this->error('SUPPLIER_BLOCKED', "Supplier {$supplier->name} is {$supplier->status}; no purchase order may be raised.", 422);
        }
        if ($supplier->licence_expiry && $supplier->licence_expiry->isPast()) {
            return $this->error('SUPPLIER_LICENCE_EXPIRED', "Supplier {$supplier->name}'s licence expired on {$supplier->licence_expiry->toDateString()}.", 422, ['expiry_date' => $supplier->licence_expiry->toDateString()]);
        }

        return DB::transaction(function () use ($order, $data) {
            $draft = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $draft->is_draft) {
                return $this->notADraft($draft->doc_number);
            }
            if ((int) $draft->draft_revision !== (int) $data['base_revision']) {
                return $this->draftConflict($draft);
            }

            $draft->update([
                'supplier_id' => $data['supplier_id'],
                'expected_date' => $data['expected_date'] ?? null,
                'transport_cost' => (string) ($data['transport_cost'] ?? '0'),
                'is_draft' => false,
                'draft_payload' => null,
                'draft_revision' => $draft->draft_revision + 1,
            ]);
            foreach ($data['lines'] as $line) {
                PurchaseOrderLine::create(['purchase_order_id' => $draft->id] + collect($line)->only(['product_id', 'uom_id', 'qty_ordered', 'unit_price', 'trade_price', 'discount_pct', 'tax_code_id'])->all());
            }
            AuditLog::record('PO_CREATED', 'purchase_order', $draft->id, ['reference' => $draft->doc_number]);

            return response()->json($draft->load('lines'), 201);
        });
    }

    /** DELETE /api/purchase-orders/{po}/draft — discards a draft. Nothing has been posted from it, so it is removed outright. */
    public function discardPurchaseOrderDraft(Request $request, string $po): Response
    {
        $this->requirePermission($request, 'po.create');
        $order = $this->findPo($request, $po);
        if (! $order->is_draft) {
            return $this->notADraft($order->doc_number);
        }

        AuditLog::record('PO_DRAFT_DISCARDED', 'purchase_order', $order->id, ['reference' => $order->doc_number]);
        $order->delete();

        return response()->noContent();
    }

    /**
     * POST /api/purchase-orders/import — draft purchase orders from a
     * spreadsheet, one PO per supplier_code in the file. All-or-nothing;
     * errors come back per row like the product import.
     */
    public function importPurchaseOrders(Request $request, PurchaseOrderImportService $importer): JsonResponse
    {
        $this->requirePermission($request, 'po.create');

        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*' => ['array'],
            'dry_run' => ['sometimes', 'boolean'],
            // A file without supplier_code columns is fine: this supplier
            // takes every row that names none.
            'supplier_id' => ['nullable', 'uuid', TenantRules::exists('suppliers')],
        ]);

        try {
            $summary = $importer->import(
                $this->organisationId($request),
                $this->branchId($request),
                $request->user()->id,
                array_values($data['rows']),
                $request->boolean('dry_run'),
                $data['supplier_id'] ?? null,
            );
        } catch (PurchaseOrderImportValidationException $e) {
            return $this->error('PO_IMPORT_INVALID', $e->getMessage(), 422, ['rows' => $e->rowErrors]);
        }

        return response()->json($summary, $summary['dry_run'] ? 200 : 201);
    }

    public function approvePurchaseOrder(Request $request, string $po): JsonResponse
    {
        $this->requirePermission($request, 'po.approve');
        $po = $this->findPo($request, $po);
        if ($po->is_draft) {
            return $this->error('INVALID_STATE', "Purchase order {$po->doc_number} is an unposted draft; post it before approving.", 409);
        }
        if (! in_array($po->status, ['DRAFT', 'PENDING_APPROVAL'], true)) {
            return $this->error('INVALID_STATE', "Purchase order {$po->doc_number} is {$po->status}.", 409);
        }

        $po->update(['status' => 'APPROVED', 'approved_by' => $request->user()->id]);
        AuditLog::record('PO_APPROVED', 'purchase_order', $po->id, ['reference' => $po->doc_number]);

        return response()->json($po->fresh('lines'));
    }

    public function sendPurchaseOrder(Request $request, string $po, Notifier $notifier): JsonResponse
    {
        $this->requirePermission($request, 'po.create');
        $po = $this->findPo($request, $po);
        if ($po->status !== 'APPROVED') {
            return $this->error('INVALID_STATE', "Purchase order {$po->doc_number} must be APPROVED before it is sent; it is {$po->status}.", 409);
        }

        $po->update(['status' => 'SENT', 'sent_at' => now()]);
        $po->load(['lines.product:id,code,name', 'lines.uom:id,code', 'supplier']);

        // Sending the order is what starts the supplier's dispatch, so this
        // is the moment they are told. A supplier is not a user of this
        // system, so the only way to reach them is the address on their
        // record; a missing one is reported rather than silently ignored.
        $delivered = $this->emailSupplier($request, $po);

        $notifier->toPermission(
            'grn.create',
            $this->branchId($request),
            "Purchase order {$po->doc_number} sent to {$po->supplier?->name}",
            $delivered
                ? "{$po->supplier?->name} has been emailed and can dispatch. Expect delivery".($po->expected_date ? ' by '.$po->expected_date->format('j M Y') : '').'.'
                : "The order is marked sent, but {$po->supplier?->name} has no email address on file — send it to them by hand.",
            category: 'PURCHASE_ORDER',
            link: '/buy/purchase-orders?po='.$po->id,
            priority: $delivered ? 'NORMAL' : 'HIGH',
            exceptUserId: null,
        );

        return response()->json($po->fresh('lines')->toArray() + ['supplier_notified' => $delivered]);
    }

    /**
     * Emails the order to the supplier. Returns false when there is nobody
     * to send it to, or the mail could not be handed over.
     */
    private function emailSupplier(Request $request, PurchaseOrder $po): bool
    {
        $address = trim((string) ($po->supplier->email ?? ''));
        if ($address === '') {
            return false;
        }

        $branch = Branch::find($this->branchId($request));
        $organisationName = (string) (Organisation::where('id', $branch?->organisation_id)->value('name') ?? config('app.name'));

        try {
            Mail::to($address, $po->supplier->contact_name ?: $po->supplier->name)->send(
                new PurchaseOrderSentMail($po, $organisationName, (string) $branch?->name)
            );

            AuditLog::record('PURCHASE_ORDER_SENT_TO_SUPPLIER', 'purchase_order', $po->id, [
                'reference' => $po->doc_number,
                'after_json' => ['to' => $address, 'supplier' => $po->supplier->code],
            ]);

            return true;
        } catch (\Throwable $e) {
            // The order is already SENT in the books; failing the request now
            // would leave the two disagreeing. Report it instead.
            Log::error('Purchase order email failed', ['po' => $po->doc_number, 'to' => $address, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'po.create');

        return response()->json(
            PurchaseOrder::where('branch_id', $this->branchId($request))
                ->when($request->input('status'), fn ($q, $v) => $q->where('status', $v))
                ->with('supplier:id,code,name')->withCount('lines')
                ->orderByDesc('created_at')->orderByDesc('id')->paginate($request->integer('per_page', 25))
        );
    }

    /** The goods receipt fields a draft line keeps between saves. */
    private const GOODS_RECEIPT_LINE_FIELDS = [
        'purchase_order_line_id', 'product_id', 'uom_id', 'qty_delivered', 'qty_accepted', 'qty_rejected',
        'rejection_reason', 'batch_number', 'brand_name', 'expiry_date', 'manufacture_date', 'unit_cost',
        'trade_price', 'discount_pct', 'vat', 'temperature_on_arrival', 'coa_received', 'selling_prices',
        'product_label', 'uom_options', 'is_extra_batch', 'key',
    ];

    /**
     * The rules a goods receipt passes to be posted (Part 9.2, PPB traceability).
     * A draft is held to these only when it is posted.
     *
     * @return array<string, mixed>
     */
    private function goodsReceiptRules(): array
    {
        return [
            'purchase_order_id' => ['nullable', 'uuid', TenantRules::exists('purchase_orders')],
            'supplier_id' => ['required', 'uuid', TenantRules::exists('suppliers')],
            'store_id' => ['required', 'uuid', TenantRules::exists('stores')],
            'is_emergency' => ['nullable', 'boolean'],
            'delivery_note_number' => ['nullable', 'string', 'max:100'],
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'verification_override_reason' => ['nullable', 'string', 'min:5', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['nullable', 'uuid', TenantRules::exists('purchase_order_lines')],
            'lines.*.product_id' => ['required', 'uuid', TenantRules::exists('products')],
            'lines.*.uom_id' => ['required', 'uuid', TenantRules::exists('units_of_measure')],
            'lines.*.dn_batch_number' => ['nullable', 'string', 'max:100'],
            'lines.*.dn_expiry_date' => ['nullable', 'date'],
            'lines.*.inv_batch_number' => ['nullable', 'string', 'max:100'],
            'lines.*.inv_expiry_date' => ['nullable', 'date'],
            'lines.*.qty_delivered' => ['required', 'numeric', 'min:0'],
            'lines.*.qty_accepted' => ['required', 'numeric', 'min:0'],
            'lines.*.qty_rejected' => ['nullable', 'numeric', 'min:0'],
            'lines.*.rejection_reason' => ['nullable', 'string', 'max:255'],
            'lines.*.batch_number' => ['required', 'string', 'max:100'],
            'lines.*.brand_name' => ['nullable', 'string', 'max:150'],
            'lines.*.expiry_date' => ['required', 'date'],
            'lines.*.manufacture_date' => ['nullable', 'date'],
            'lines.*.unit_cost' => ['nullable', 'required_without:lines.*.trade_price', 'numeric', 'min:0'],
            'lines.*.trade_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.vat' => ['nullable', 'in:STANDARD,ZERO'],
            'lines.*.temperature_on_arrival' => ['nullable', 'numeric'],
            'lines.*.coa_received' => ['nullable', 'boolean'],
            'lines.*.selling_prices' => ['nullable', 'array'],
            'lines.*.selling_prices.*.price_list_id' => ['required', 'uuid', 'distinct', TenantRules::exists('price_lists')],
            'lines.*.selling_prices.*.unit_price' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * The rules an autosaved goods receipt draft passes. They take whatever has
     * been entered so far; posting applies goodsReceiptRules().
     *
     * @return array<string, mixed>
     */
    private function goodsReceiptDraftRules(): array
    {
        return [
            'purchase_order_id' => ['nullable', 'uuid', TenantRules::exists('purchase_orders')],
            'supplier_id' => ['nullable', 'uuid', TenantRules::exists('suppliers')],
            'store_id' => ['nullable', 'uuid', TenantRules::exists('stores')],
            'is_emergency' => ['nullable', 'boolean'],
            'delivery_note_number' => ['nullable', 'string', 'max:100'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'lines' => ['present', 'array', 'max:500'],
            'lines.*.purchase_order_line_id' => ['nullable', 'uuid'],
            'lines.*.product_id' => ['nullable', 'uuid', TenantRules::exists('products')],
            'lines.*.uom_id' => ['nullable', 'uuid', TenantRules::exists('units_of_measure')],
            'lines.*.qty_delivered' => ['nullable', 'string', 'max:20'],
            'lines.*.qty_accepted' => ['nullable', 'string', 'max:20'],
            'lines.*.qty_rejected' => ['nullable', 'string', 'max:20'],
            'lines.*.rejection_reason' => ['nullable', 'string', 'max:255'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:100'],
            'lines.*.brand_name' => ['nullable', 'string', 'max:150'],
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.manufacture_date' => ['nullable', 'date'],
            'lines.*.unit_cost' => ['nullable', 'string', 'max:20'],
            'lines.*.trade_price' => ['nullable', 'string', 'max:20'],
            'lines.*.discount_pct' => ['nullable', 'string', 'max:20'],
            'lines.*.vat' => ['nullable', 'string', 'max:10'],
            'lines.*.temperature_on_arrival' => ['nullable', 'string', 'max:10'],
            'lines.*.coa_received' => ['nullable', 'boolean'],
            'lines.*.selling_prices' => ['nullable', 'array'],
            'lines.*.product_label' => ['nullable', 'string', 'max:255'],
            'lines.*.uom_options' => ['nullable', 'array', 'max:20'],
            'lines.*.is_extra_batch' => ['nullable', 'boolean'],
            'lines.*.key' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * The entries a goods receipt draft keeps between saves.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function goodsReceiptDraftPayload(array $data): array
    {
        return [
            'purchase_order_id' => $data['purchase_order_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'store_id' => $data['store_id'] ?? null,
            'is_emergency' => (bool) ($data['is_emergency'] ?? false),
            'delivery_note_number' => $data['delivery_note_number'] ?? null,
            'received_on' => $data['received_on'] ?? null,
            'lines' => array_values(array_map(
                fn (array $line) => collect(self::GOODS_RECEIPT_LINE_FIELDS)->mapWithKeys(fn (string $field) => [$field => $line[$field] ?? null])->all(),
                $data['lines'] ?? [],
            )),
        ];
    }

    /** POST /api/goods-receipts/drafts — opens a new goods receipt as a draft. It takes its document number now and is autosaved until posted. */
    public function createGoodsReceiptDraft(Request $request, GoodsReceiptService $receipts): JsonResponse
    {
        $this->requirePermission($request, 'grn.create');

        $data = $request->validate([
            'purchase_order_id' => ['nullable', 'uuid', TenantRules::exists('purchase_orders')],
        ]);

        $branchId = $this->branchId($request);
        $receipt = GoodsReceipt::create([
            'doc_number' => $receipts->newDocNumber($branchId),
            'purchase_order_id' => $data['purchase_order_id'] ?? null,
            'branch_id' => $branchId,
            'status' => 'DRAFT',
            'is_emergency' => false,
            'received_by' => $request->user()->id,
            'draft_payload' => $this->goodsReceiptDraftPayload($data),
            'draft_revision' => 0,
        ]);
        AuditLog::record('GRN_DRAFT_CREATED', 'goods_receipt', $receipt->id, ['reference' => $receipt->doc_number]);

        return response()->json($receipt->load('lines'), 201);
    }

    /**
     * PUT /api/goods-receipts/{receipt}/draft — autosave. base_revision works as it
     * does for purchase orders: a save against an older revision is refused (DRAFT_CONFLICT).
     */
    public function saveGoodsReceiptDraft(Request $request, string $receipt): JsonResponse
    {
        $this->requirePermission($request, 'grn.create');
        $draft = $this->findGoodsReceipt($request, $receipt);
        if ($draft->status !== 'DRAFT') {
            return $this->notADraft($draft->doc_number);
        }

        $data = $request->validate(['base_revision' => ['required', 'integer', 'min:0']] + $this->goodsReceiptDraftRules());

        $conflict = $this->writeDraftRevision($draft, (int) $data['base_revision'], [
            'purchase_order_id' => $data['purchase_order_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'store_id' => $data['store_id'] ?? null,
            'is_emergency' => (bool) ($data['is_emergency'] ?? false),
            'delivery_note_number' => $data['delivery_note_number'] ?? null,
            'draft_payload' => $this->goodsReceiptDraftPayload($data),
        ]);

        return $conflict ?? response()->json($draft->refresh()->load('lines'));
    }

    /**
     * POST /api/goods-receipts/{receipt}/post — posts a draft. Its entries are checked
     * in full and posted (batches created, stock received) under the draft's own document number.
     */
    public function postGoodsReceiptDraft(Request $request, string $receipt, GoodsReceiptService $receipts, PriceListWriter $prices, ReceiptVerificationService $verifier): JsonResponse
    {
        $this->requirePermission($request, 'grn.create');
        $draft = $this->findGoodsReceipt($request, $receipt);
        if ($draft->status !== 'DRAFT') {
            return $this->notADraft($draft->doc_number);
        }

        $data = $request->validate(['base_revision' => ['required', 'integer', 'min:0']] + $this->goodsReceiptRules());

        return $this->postGoodsReceipt($request, $draft, $data, (int) $data['base_revision'], $receipts, $prices, $verifier);
    }

    /** DELETE /api/goods-receipts/{receipt}/draft — discards a draft. Nothing has been posted from it, so it is removed outright. */
    public function discardGoodsReceiptDraft(Request $request, string $receipt): Response
    {
        $this->requirePermission($request, 'grn.create');
        $draft = $this->findGoodsReceipt($request, $receipt);
        if ($draft->status !== 'DRAFT') {
            return $this->notADraft($draft->doc_number);
        }

        AuditLog::record('GRN_DRAFT_DISCARDED', 'goods_receipt', $draft->id, ['reference' => $draft->doc_number]);
        $draft->lines()->delete();
        $draft->delete();

        return response()->noContent();
    }

    /**
     * Writes the next revision of a draft when the client saw the current one; returns
     * the conflict to answer with otherwise, or null once saved.
     *
     * @param  array<string, mixed>  $changes
     */
    private function writeDraftRevision(Model $draft, int $baseRevision, array $changes): ?JsonResponse
    {
        return DB::transaction(function () use ($draft, $baseRevision, $changes) {
            $current = $draft->newQuery()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();
            if ((int) $current->draft_revision !== $baseRevision) {
                return $this->draftConflict($current);
            }
            $current->update($changes + ['draft_revision' => $current->draft_revision + 1]);

            return null;
        });
    }

    private function draftConflict(Model $draft): JsonResponse
    {
        return $this->error('DRAFT_CONFLICT', 'This draft was changed in another window. Reload it before saving again.', 409, ['current_revision' => (int) $draft->draft_revision]);
    }

    private function notADraft(string $docNumber): JsonResponse
    {
        return $this->error('NOT_A_DRAFT', "{$docNumber} is already posted; it can no longer be changed as a draft.", 409);
    }

    private function findGoodsReceipt(Request $request, string $id): GoodsReceipt
    {
        return GoodsReceipt::where('branch_id', $this->branchId($request))->findOrFail($id);
    }

    /** POST /api/goods-receipts — lines mandatory; batch + expiry mandatory (Part 9.2). */
    public function storeGoodsReceipt(Request $request, GoodsReceiptService $receipts, PriceListWriter $prices, ReceiptVerificationService $verifier): JsonResponse
    {
        $this->requirePermission($request, 'grn.create');

        $data = $request->validate($this->goodsReceiptRules());

        return $this->postGoodsReceipt($request, null, $data, null, $receipts, $prices, $verifier);
    }

    /**
     * The checks a goods receipt must pass to post, then the posting itself: its
     * lines create batches and stock (Part 9.2). $draft is the draft being posted;
     * without one, a new receipt is created.
     *
     * @param  array<string, mixed>  $data
     */
    private function postGoodsReceipt(Request $request, ?GoodsReceipt $draft, array $data, ?int $baseRevision, GoodsReceiptService $receipts, PriceListWriter $prices, ReceiptVerificationService $verifier): JsonResponse
    {
        $data['lines'] = array_map(fn (array $line) => TradeTerms::applyTo($line, 'unit_cost'), $data['lines']);

        if (empty($data['purchase_order_id']) && ! ($data['is_emergency'] ?? false)) {
            return $this->error('PO_REQUIRED', 'A goods receipt must reference a purchase order unless it is flagged as an emergency receipt (Part 9.2).', 422);
        }

        // Selling prices set on arrival are a price change like any other.
        $setsPrices = collect($data['lines'])->contains(fn (array $line) => ! empty($line['selling_prices']));
        if ($setsPrices && ! $request->user()->can('price.manage')) {
            return $this->error('FORBIDDEN', "Setting selling prices needs the 'price.manage' permission. Post the receipt without them, or ask a manager.", 403);
        }

        foreach ($data['lines'] as $i => $line) {
            $rejected = (string) ($line['qty_rejected'] ?? '0');
            if (bccomp(bcadd((string) $line['qty_accepted'], $rejected, 4), (string) $line['qty_delivered'], 4) > 0) {
                return $this->error('INVALID_INPUT', 'Line '.($i + 1).': accepted + rejected exceeds delivered.', 422);
            }
            if (bccomp($rejected, '0', 4) > 0 && empty($line['rejection_reason'])) {
                return $this->error('INVALID_INPUT', 'Line '.($i + 1).': a rejection reason is mandatory when quantity is rejected.', 422);
            }
            if ($line['expiry_date'] <= now()->toDateString()) {
                return $this->error('BATCH_EXPIRED', 'Line '.($i + 1).": expiry {$line['expiry_date']} is not in the future.", 422);
            }
            if (! empty($data['purchase_order_id']) && empty($line['purchase_order_line_id'])) {
                return $this->error('INVALID_INPUT', 'Line '.($i + 1).': every line of a PO-backed receipt must reference its PO line.', 422);
            }
        }

        // PPB traceability: what is printed on the physical product must equal the supplier's documents.
        // Lines keyed without supplier-document values are not checked.
        $checks = array_map(fn (array $line) => empty($line['dn_batch_number']) && empty($line['dn_expiry_date'])
            ? ['status' => ReceiptVerificationService::VERIFIED, 'findings' => []]
            : $verifier->compare(
                ['batch_number' => $line['batch_number'], 'expiry_date' => $line['expiry_date']],
                ['batch_number' => $line['dn_batch_number'] ?? null, 'expiry_date' => $line['dn_expiry_date'] ?? null],
                ['batch_number' => $line['inv_batch_number'] ?? null, 'expiry_date' => $line['inv_expiry_date'] ?? null],
            ), $data['lines']);
        $mismatched = array_keys(array_filter($checks, fn (array $c) => $c['status'] === ReceiptVerificationService::MISMATCH));
        $overrideReason = trim((string) ($data['verification_override_reason'] ?? ''));
        $overriding = $mismatched !== [] && $overrideReason !== '';

        if ($mismatched !== []) {
            $findings = array_map(fn (int $i) => ['line' => $i + 1, 'product_id' => $data['lines'][$i]['product_id']] + $checks[$i], $mismatched);
            if (! $overriding || ! $request->user()->can('grn.verify.override')) {
                AuditLog::record($overriding ? 'GRN_VERIFICATION_OVERRIDE_DENIED' : 'GRN_VERIFICATION_BLOCKED', 'goods_receipt', (string) Str::uuid(), [
                    'reference' => $data['delivery_note_number'] ?? null, 'reason' => $overriding ? $overrideReason : null, 'after_json' => ['supplier_id' => $data['supplier_id'], 'findings' => $findings],
                ]);
                if ($overriding) {
                    return $this->error('FORBIDDEN', "Receiving stock whose batch or expiry does not match the supplier's documents needs the 'grn.verify.override' permission.", 403);
                }

                return response()->json(['error' => [
                    'code' => 'GRN_VERIFICATION_MISMATCH',
                    'message' => "The batch number or expiry date on the product does not match the supplier's delivery note or invoice on line(s) ".implode(', ', array_column($findings, 'line')).'. Correct the entry, reject the line, or have a user with override rights post it with a reason; the stock is then held in quarantine.',
                    'findings' => $findings,
                ]], 422);
            }
        }

        $branchId = $this->branchId($request);
        $receipt = DB::transaction(function () use ($data, $branchId, $request, $receipts, $prices, $checks, $overriding, $overrideReason, $draft, $baseRevision) {
            $header = [
                'delivery_note_number' => isset($data['delivery_note_number']) ? trim($data['delivery_note_number']) : null,
                'verification_status' => $overriding ? ReceiptVerificationService::OVERRIDDEN : ReceiptVerificationService::VERIFIED,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'store_id' => $data['store_id'],
                'is_emergency' => (bool) ($data['is_emergency'] ?? false),
                'received_by' => $request->user()->id,
                // A delivery keyed in after the day it arrived keeps the day it arrived.
                'received_at' => empty($data['received_on']) || $data['received_on'] === today()->toDateString()
                    ? null
                    : Carbon::parse($data['received_on'])->setTimeFrom(now()),
            ];
            if ($draft !== null) {
                $receipt = GoodsReceipt::whereKey($draft->id)->lockForUpdate()->firstOrFail();
                if ($receipt->status !== 'DRAFT') {
                    return $this->notADraft($receipt->doc_number);
                }
                if ((int) $receipt->draft_revision !== $baseRevision) {
                    return $this->draftConflict($receipt);
                }
                $receipt->update($header + ['draft_payload' => null, 'draft_revision' => $receipt->draft_revision + 1]);
                $receipt->lines()->delete();
            } else {
                $receipt = GoodsReceipt::create(['doc_number' => $receipts->newDocNumber($branchId), 'branch_id' => $branchId] + $header + ['status' => 'DRAFT']);
            }

            // The order's transport, shared per unit across its lines, is part of
            // what the received stock really cost.
            $order = ! empty($data['purchase_order_id']) ? PurchaseOrder::with('lines')->find($data['purchase_order_id']) : null;
            $transportShares = $order ? $order->transportShares() : [];

            foreach ($data['lines'] as $i => $line) {
                $poLine = ! empty($line['purchase_order_line_id']) ? PurchaseOrderLine::find($line['purchase_order_line_id']) : null;
                $grnLine = GoodsReceiptLine::create([
                    'goods_receipt_id' => $receipt->id,
                    'purchase_order_line_id' => $poLine?->id,
                    'product_id' => $line['product_id'],
                    'uom_id' => $line['uom_id'],
                    'qty_ordered' => $poLine->qty_ordered ?? 0,
                    'qty_delivered' => $line['qty_delivered'],
                    'qty_accepted' => $line['qty_accepted'],
                    'qty_rejected' => $line['qty_rejected'] ?? 0,
                    'rejection_reason' => $line['rejection_reason'] ?? null,
                    'batch_number' => $line['batch_number'],
                    'brand_name' => isset($line['brand_name']) && trim($line['brand_name']) !== '' ? trim($line['brand_name']) : null,
                    'expiry_date' => $line['expiry_date'],
                    'manufacture_date' => $line['manufacture_date'] ?? null,
                    'dn_batch_number' => $line['dn_batch_number'] ?? null,
                    'dn_expiry_date' => $line['dn_expiry_date'] ?? null,
                    'inv_batch_number' => $line['inv_batch_number'] ?? null,
                    'inv_expiry_date' => $line['inv_expiry_date'] ?? null,
                    'verification_status' => $checks[$i]['status'] === ReceiptVerificationService::MISMATCH ? ReceiptVerificationService::OVERRIDDEN : ReceiptVerificationService::VERIFIED,
                    'verification_findings' => $checks[$i]['findings'] ?: null,
                    'verification_override_reason' => $checks[$i]['status'] === ReceiptVerificationService::MISMATCH ? $overrideReason : null,
                    'verification_override_by' => $checks[$i]['status'] === ReceiptVerificationService::MISMATCH ? $request->user()->id : null,
                    'verification_override_at' => $checks[$i]['status'] === ReceiptVerificationService::MISMATCH ? now() : null,
                    'unit_cost' => $line['unit_cost'],
                    'trade_price' => $line['trade_price'],
                    'discount_pct' => $line['discount_pct'],
                    'tax_code_id' => $this->captureVat($line, $this->organisationId($request)),
                    'temperature_on_arrival' => $line['temperature_on_arrival'] ?? null,
                    'coa_received' => (bool) ($line['coa_received'] ?? false),
                ]);

                $share = $poLine ? ($transportShares[(string) $poLine->id] ?? '0') : '0';
                if (bccomp($share, '0', 4) > 0) {
                    // The share is per ordered unit; received in another pack, it scales by the base-unit factors.
                    $poFactor = (int) (ProductUom::where('product_id', $poLine->product_id)->where('uom_id', $poLine->uom_id)->value('factor_to_base') ?? 1);
                    $perReceivedUnit = bcmul(bcdiv($share, (string) max($poFactor, 1), 8), (string) $grnLine->factorToBase(), 4);
                    $grnLine->update(['landed_unit_cost' => bcadd((string) $grnLine->unit_cost, $perReceivedUnit, 4)]);
                }
            }

            $posted = $receipts->post($receipt->fresh(['lines']));
            $this->applySellingPrices($request, $data['lines'], $posted, $prices);

            return $posted;
        });

        if ($receipt instanceof JsonResponse) {
            return $receipt;
        }

        AuditLog::record('GRN_POSTED', 'goods_receipt', $receipt->id, ['reference' => $receipt->doc_number]);
        AuditLog::record($overriding ? 'GRN_VERIFICATION_OVERRIDDEN' : 'GRN_VERIFIED', 'goods_receipt', $receipt->id, [
            'reference' => $receipt->doc_number,
            'reason' => $overriding ? $overrideReason : null,
            'after_json' => [
                'delivery_note_number' => $receipt->delivery_note_number,
                'lines' => $receipt->lines->map(fn (GoodsReceiptLine $l) => [
                    'batch_number' => $l->batch_number, 'expiry_date' => $l->expiry_date?->toDateString(),
                    'dn_batch_number' => $l->dn_batch_number, 'dn_expiry_date' => $l->dn_expiry_date?->toDateString(),
                    'inv_batch_number' => $l->inv_batch_number, 'inv_expiry_date' => $l->inv_expiry_date?->toDateString(),
                    'status' => $l->verification_status, 'findings' => $l->verification_findings,
                ])->all(),
            ],
        ]);

        return response()->json($receipt->load('lines.batch'), 201);
    }

    /**
     * Part 13 — the VAT treatment as it appears on the supplier's invoice,
     * captured while the goods are being received. There are only two
     * answers at the receiving bay: the invoice charged 16%, or it did not.
     * The choice is kept on the receipt line as evidence and carried to the
     * product, because that is what the till charges the customer.
     *
     * Returns the tax code recorded on the line, or null when the receiver
     * made no choice (the product keeps whatever treatment it already had).
     *
     * @param  array<string, mixed>  $line
     */
    private function captureVat(array $line, string $organisationId): ?string
    {
        $choice = $line['vat'] ?? null;
        if ($choice === null) {
            return null;
        }

        $taxCode = TaxCode::where('organisation_id', $organisationId)
            ->where('code', $choice === 'STANDARD' ? 'VAT_STD' : 'VAT_ZERO')
            ->where('is_active', true)
            ->first();

        if (! $taxCode) {
            throw ValidationException::withMessages(['lines' => 'The VAT codes have not been set up for this organisation yet.']);
        }

        $product = Product::find($line['product_id']);
        if ($product && $product->tax_code_id !== $taxCode->id) {
            $before = $product->taxCode?->code;
            $product->update(['tax_code_id' => $taxCode->id]);

            AuditLog::record('PRODUCT_TAX_CODE_SET_ON_RECEIPT', 'product', $product->id, [
                'reference' => $product->code,
                'before_json' => ['tax_code' => $before],
                'after_json' => ['tax_code' => $taxCode->code],
            ]);
        }

        return $taxCode->id;
    }

    /**
     * Writes the selling prices keyed on the receipt as fixed prices,
     * inside the receipt's own transaction — the stock and its new price
     * land together. The price is given in the received unit, but the till
     * may sell in any unit, so the same per-base-unit rate is written for
     * every sellable unit of the product; the product's default (fallback)
     * price follows too. The price defined at receiving IS the price
     * everywhere until someone deliberately changes it.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function applySellingPrices(Request $request, array $lines, GoodsReceipt $receipt, PriceListWriter $prices): void
    {
        $organisationId = $this->organisationId($request);

        foreach ($lines as $line) {
            if (empty($line['selling_prices'])) {
                continue;
            }

            $uoms = ProductUom::where('product_id', $line['product_id'])->get();
            $received = $uoms->firstWhere('uom_id', $line['uom_id']);
            $targets = $received
                ? $uoms->filter(fn (ProductUom $u) => $u->is_sales || $u->is_base || $u->uom_id === $line['uom_id'])
                : $uoms->where('uom_id', $line['uom_id']);

            foreach ($line['selling_prices'] as $entry) {
                $list = PriceList::where('organisation_id', $organisationId)->where('is_active', true)->find($entry['price_list_id']);
                if (! $list) {
                    throw ValidationException::withMessages(['selling_prices' => 'A price list chosen for the new selling prices is no longer active.']);
                }

                $perBase = $received
                    ? bcdiv((string) $entry['unit_price'], (string) $received->factor_to_base, 8)
                    : null;

                foreach ($targets as $target) {
                    $prices->write($list, [
                        'product_id' => $line['product_id'],
                        'uom_id' => $target->uom_id,
                        'factor_type' => 'FIXED',
                        'unit_price' => $perBase !== null
                            ? bcadd(bcmul($perBase, (string) $target->factor_to_base, 8), '0', 4)
                            : (string) $entry['unit_price'],
                    ], ['source' => 'goods_receipt', 'goods_receipt' => $receipt->doc_number, 'buying_cost' => (string) $line['unit_cost']]);
                }
            }

            $this->syncDefaultPrice($line, $received, $receipt);
        }
    }

    /**
     * The product's default price is the last-resort fallback when no list
     * matches a sale; left stale it quotes a different number than the one
     * just set at receiving. It follows the receipt's price, per base unit.
     *
     * @param  array<string, mixed>  $line
     */
    private function syncDefaultPrice(array $line, ?ProductUom $received, GoodsReceipt $receipt): void
    {
        if (! $received) {
            return;
        }

        // Several lists may be priced on one line; the fallback follows the
        // cheapest, so a forgotten list can never overcharge a walk-in.
        $perBase = collect($line['selling_prices'])
            ->map(fn (array $entry) => bcdiv((string) $entry['unit_price'], (string) $received->factor_to_base, 8))
            ->sort(fn (string $a, string $b) => bccomp($a, $b, 8))
            ->first();
        $perBase = bcadd($perBase, '0', 4);

        $product = Product::findOrFail($line['product_id']);
        if (bccomp((string) ($product->default_price ?? '0'), $perBase, 4) === 0) {
            return;
        }

        $before = $product->default_price;
        $product->update(['default_price' => $perBase]);
        AuditLog::record('PRODUCT_DEFAULT_PRICE_SET_ON_RECEIPT', 'product', $product->id, [
            'reference' => $product->code,
            'before_json' => ['default_price' => $before],
            'after_json' => ['default_price' => $perBase, 'goods_receipt' => $receipt->doc_number],
        ]);
    }

    public function goodsReceipt(Request $request, string $receipt): JsonResponse
    {
        $this->requirePermission($request, 'grn.create');

        return response()->json(GoodsReceipt::where('branch_id', $this->branchId($request))->with([
            'lines.batch', 'lines.product:id,code,name,base_uom_id', 'lines.product.baseUom:id,code', 'lines.product.uoms.uom:id,code', 'lines.uom:id,code', 'lines.purchaseOrderLine:id,uom_id', 'lines.purchaseOrderLine.uom:id,code', 'purchaseOrder:id,doc_number,status', 'supplier:id,code,name', 'store:id,code,name',
        ])->findOrFail($receipt));
    }

    /**
     * POST /api/goods-receipts/{id}/correct — fix a posted receipt's
     * quantities, unit, cost, batch details or received date. Posted
     * through reversing and adjusting entries; see GoodsReceiptCorrectionService.
     */
    public function correctGoodsReceipt(Request $request, string $receipt, GoodsReceiptCorrectionService $corrections): JsonResponse
    {
        $this->requirePermission($request, 'grn.correct');
        $receipt = GoodsReceipt::where('branch_id', $this->branchId($request))->findOrFail($receipt);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'received_at' => ['nullable', 'date', 'before_or_equal:today'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'uuid', 'distinct', Rule::exists('goods_receipt_lines', 'id')->where('goods_receipt_id', $receipt->id)],
            'lines.*.qty_accepted' => ['required', 'numeric', 'min:0'],
            'lines.*.qty_rejected' => ['nullable', 'numeric', 'min:0'],
            'lines.*.uom_id' => ['required', 'uuid', TenantRules::exists('units_of_measure')],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'lines.*.batch_number' => ['required', 'string', 'max:100'],
            'lines.*.expiry_date' => ['required', 'date'],
            'lines.*.manufacture_date' => ['nullable', 'date'],
            'lines.*.dn_batch_number' => ['sometimes', 'string', 'max:100'],
            'lines.*.dn_expiry_date' => ['sometimes', 'date'],
            'lines.*.inv_batch_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lines.*.inv_expiry_date' => ['sometimes', 'nullable', 'date'],
        ]);

        try {
            $corrected = $corrections->correct($receipt, $data, $data['reason'], $request->user()->id);
        } catch (GoodsReceiptCorrectionBlockedException|\DomainException $e) {
            return $this->error('GRN_CORRECTION_BLOCKED', $e->getMessage(), 409);
        } catch (NoOpenPeriodException $e) {
            return $this->error('PERIOD_CLOSED', $e->getMessage().' The correction touches a closed period; reopen it or ask Finance to post an adjustment.', 409);
        }

        return response()->json($corrected->load(['lines.batch', 'lines.product:id,code,name,base_uom_id', 'lines.product.baseUom:id,code', 'lines.product.uoms.uom:id,code', 'lines.uom:id,code']));
    }

    /** POST /api/supplier-invoices — the invoice as the supplier sent it; matching is a separate step. */
    public function storeSupplierInvoice(Request $request, ThreeWayMatchService $matcher): JsonResponse
    {
        $this->requirePermission($request, 'invoice.match');
        $data = $request->validate($this->supplierInvoiceRules());

        $branchId = $this->branchId($request);
        $invoice = DB::transaction(function () use ($data, $branchId, $request, $matcher) {
            $invoice = SupplierInvoice::create([
                'doc_number' => NumberSequence::next($this->organisationId($request), 'SUPPLIER_INVOICE', $branchId, 'SINV'),
                'branch_id' => $branchId,
            ] + $this->supplierInvoiceHeader($data));
            $this->writeSupplierInvoiceLines($invoice, $data['lines'], $matcher);
            AuditLog::record('SUPPLIER_INVOICE_RECORDED', 'supplier_invoice', $invoice->id, ['reference' => $invoice->invoice_number, 'after_json' => ['grand_total' => (string) $invoice->grand_total]]);

            return $invoice;
        });

        return response()->json($invoice->fresh('lines'), 201);
    }

    /**
     * PUT /api/supplier-invoices/{id} — correct the invoice as recorded. A
     * matched invoice is first taken back off the books (its payable and
     * journal reversed) and must be matched again after the correction.
     */
    public function updateSupplierInvoice(Request $request, string $invoice, ThreeWayMatchService $matcher): JsonResponse
    {
        $this->requirePermission($request, 'invoice.match');
        $invoice = SupplierInvoice::where('branch_id', $this->branchId($request))->findOrFail($invoice);
        $data = $request->validate($this->supplierInvoiceRules());

        $before = $invoice->only(['invoice_number', 'invoice_date', 'due_date', 'grand_total', 'match_status']);
        try {
            DB::transaction(function () use ($invoice, $data, $matcher, $request) {
                $matcher->unmatch($invoice, 'corrected', $request->user()->id);
                $invoice->update($this->supplierInvoiceHeader($data) + ['match_status' => 'UNMATCHED', 'matched_at' => null]);
                $invoice->lines()->delete();
                $this->writeSupplierInvoiceLines($invoice, $data['lines'], $matcher);
            });
        } catch (\DomainException $e) {
            return $this->error('INVOICE_PAID', $e->getMessage(), 409);
        }
        AuditLog::record('SUPPLIER_INVOICE_UPDATED', 'supplier_invoice', $invoice->id, [
            'reference' => $invoice->invoice_number, 'before_json' => $before, 'after_json' => $invoice->only(['invoice_number', 'invoice_date', 'due_date', 'grand_total', 'match_status']),
        ]);

        return response()->json($invoice->fresh('lines'));
    }

    /**
     * DELETE /api/supplier-invoices/{id} — remove an invoice recorded in
     * error. A matched one has its payable and journal reversed first, so the
     * books stay balanced; the full invoice is kept in the audit log.
     */
    public function destroySupplierInvoice(Request $request, string $invoice, ThreeWayMatchService $matcher): JsonResponse
    {
        $this->requirePermission($request, 'invoice.match');
        $this->requirePermission($request, 'record.delete');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $invoice = SupplierInvoice::where('branch_id', $this->branchId($request))->with('lines')->findOrFail($invoice);

        try {
            DB::transaction(function () use ($invoice, $data, $matcher, $request) {
                $matcher->unmatch($invoice, $data['reason'], $request->user()->id);
                AuditLog::record('SUPPLIER_INVOICE_DELETED', 'supplier_invoice', $invoice->id, [
                    'reference' => $invoice->invoice_number, 'reason' => $data['reason'],
                    'before_json' => $invoice->toArray(),
                ]);
                $invoice->delete();
            });
        } catch (\DomainException $e) {
            return $this->error('INVOICE_PAID', $e->getMessage(), 409);
        }

        return response()->json(['deleted' => true, 'doc_number' => $invoice->doc_number]);
    }

    /** @return array<string, mixed> */
    private function supplierInvoiceRules(): array
    {
        return [
            'supplier_id' => ['required', 'uuid', TenantRules::exists('suppliers')],
            'invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', 'uuid', TenantRules::exists('purchase_order_lines')],
            'lines.*.product_id' => ['required', 'uuid', TenantRules::exists('products')],
            'lines.*.batch_number' => ['nullable', 'required_with:lines.*.expiry_date', 'string', 'max:100'],
            'lines.*.expiry_date' => ['nullable', 'required_with:lines.*.batch_number', 'date'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function supplierInvoiceHeader(array $data): array
    {
        return [
            'supplier_id' => $data['supplier_id'],
            'invoice_number' => $data['invoice_number'],
            'invoice_date' => $data['invoice_date'],
            'due_date' => $data['due_date'] ?? null,
            // No tax is added on a supplier invoice: it comes to the goods plus the order's transport.
            'tax_total' => '0',
        ];
    }

    /**
     * The invoice's lines and its totals. Transport is never keyed on the
     * invoice: it is the order's own, for the quantities billed.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function writeSupplierInvoiceLines(SupplierInvoice $invoice, array $lines, ThreeWayMatchService $matcher): void
    {
        $subtotal = '0.0000';
        foreach ($lines as $line) {
            $lineTotal = bcmul((string) $line['qty'], (string) $line['unit_price'], 4);
            // Batch and expiry as printed on the invoice are checked against what was received.
            $check = null;
            if (! empty($line['batch_number'])) {
                $received = GoodsReceiptLine::where('purchase_order_line_id', $line['purchase_order_line_id'])->with('goodsReceipt:id,status')->get();
                $check = app(ReceiptVerificationService::class)->compareInvoiceLine($line['batch_number'], $line['expiry_date'] ?? null, $received);
            }
            $invoiceLine = SupplierInvoiceLine::create([
                'supplier_invoice_id' => $invoice->id, 'line_total' => $lineTotal,
                'verification_status' => $check['status'] ?? null, 'verification_findings' => ($check['findings'] ?? []) ?: null,
            ] + collect($line)->only(['purchase_order_line_id', 'product_id', 'batch_number', 'expiry_date', 'qty', 'unit_price'])->all());
            if ($check) {
                AuditLog::record($check['status'] === ReceiptVerificationService::VERIFIED ? 'SUPPLIER_INVOICE_BATCH_VERIFIED' : 'SUPPLIER_INVOICE_BATCH_MISMATCH', 'supplier_invoice', $invoice->id, [
                    'reference' => $invoice->invoice_number,
                    'after_json' => ['line_id' => $invoiceLine->id, 'product_id' => $line['product_id'], 'batch_number' => $line['batch_number'], 'expiry_date' => $line['expiry_date'] ?? null, 'findings' => $check['findings']],
                ]);
            }
            $subtotal = bcadd($subtotal, $lineTotal, 4);
        }
        $transport = $matcher->transportFor($lines);
        $invoice->update(['subtotal' => $subtotal, 'transport_total' => $transport, 'grand_total' => bcadd($subtotal, $transport, 4)]);
    }

    /**
     * GET /api/supplier-invoices/{id}/comparison — the PO, GRN and invoice
     * figures side by side, line by line, with the checks the match applies.
     */
    public function supplierInvoiceComparison(Request $request, string $invoice, ThreeWayMatchService $matcher): JsonResponse
    {
        $this->requirePermission($request, 'invoice.match');

        $invoice = SupplierInvoice::where('branch_id', $this->branchId($request))->with('supplier:id,code,name')->findOrFail($invoice);
        $lines = $matcher->compare($invoice);

        return response()->json([
            'invoice' => $invoice->only(['id', 'doc_number', 'invoice_number', 'invoice_date', 'due_date', 'match_status', 'matched_at', 'subtotal', 'transport_total', 'tax_total', 'grand_total', 'supplier']),
            'tolerances' => $matcher->tolerances(),
            'lines' => $lines,
            'totals' => $totals = $matcher->totals($invoice),
            'would_match' => collect($lines)->every(fn (array $line) => $line['failures'] === []) && $totals['failures'] === [],
        ]);
    }

    /** POST /api/supplier-invoices/{id}/match — Part 9.4. Only a match creates a payable. */
    public function matchSupplierInvoice(Request $request, string $invoice, ThreeWayMatchService $matcher): JsonResponse
    {
        $this->requirePermission($request, 'invoice.match');

        $invoice = SupplierInvoice::where('branch_id', $this->branchId($request))->with('lines')->findOrFail($invoice);
        $result = $matcher->match($invoice, $request->user()->id);

        return response()->json([
            'matched' => $result->matched,
            'failures' => $result->failures,
            'invoice' => $invoice->fresh('lines'),
        ]);
    }

    /** POST /api/supplier-payments — Dr AP / Cr Bank, never above what is owed. */
    public function storeSupplierPayment(Request $request, SupplierPaymentService $payments): JsonResponse
    {
        $this->requirePermission($request, 'payment.record');

        $data = $request->validate([
            'supplier_id' => ['required', 'uuid', TenantRules::exists('suppliers')],
            'method' => ['required', 'in:CASH,MPESA,BANK,CHEQUE'],
            'reference' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $payment = $payments->pay($data + [
            'organisation_id' => $this->organisationId($request),
            'branch_id' => $this->branchId($request),
            'amount' => (string) $data['amount'],
            'paid_by' => $request->user()->id,
        ]);

        return response()->json($payment->toArray() + ['payable_balance' => AccountsPayable::balanceFor($payment->supplier_id)], 201);
    }

    private function findPo(Request $request, string $id): PurchaseOrder
    {
        return PurchaseOrder::where('branch_id', $this->branchId($request))->findOrFail($id);
    }
}
