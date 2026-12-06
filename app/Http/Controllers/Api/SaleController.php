<?php

namespace App\Http\Controllers\Api;

use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\NoOpenPeriodException;
use App\Services\Finance\ReceiptService;
use App\Services\Inventory\InsufficientStockException;
use App\Services\Sales\CheckoutService;
use App\Services\Sales\SaleCorrectionBlockedException;
use App\Services\Sales\SaleCorrectionService;
use App\Services\Sales\VoidSaleService;
use App\Services\Tenancy\TenantRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SaleController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'sale.view');

        $filters = $request->validate([
            'sale_mode' => ['nullable', 'in:RETAIL,WHOLESALE,DISPENSING'],
            'status' => ['nullable', 'in:DRAFT,POSTED,VOIDED'],
            'customer_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $sales = Sale::query()
            ->where('branch_id', $this->branchId($request))
            ->whereNotIn('store_id', Store::outsideBusinessMode())
            ->when($filters['sale_mode'] ?? null, fn ($q, $v) => $q->where('sale_mode', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['customer_id'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('posted_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('posted_at', '<=', $v))
            ->with('customer:id,code,name')
            ->orderByDesc('posted_at')
            ->paginate($filters['per_page'] ?? 25);

        // What each invoice still owes (Part 21.13): receipts and credit notes
        // already applied come off the grand total.
        $receipts = app(ReceiptService::class);
        $sales->getCollection()->transform(fn (Sale $sale) => $sale->toArray() + [
            'balance_due' => $sale->status === 'POSTED' && $sale->isCreditSale() ? $receipts->outstandingBalance($sale->id) : '0.0000',
        ]);

        return response()->json($sales);
    }

    public function show(Request $request, string $sale): JsonResponse
    {
        $this->requirePermission($request, 'sale.view');

        $sale = Sale::where('branch_id', $this->branchId($request))
            ->with(['customer:id,code,name,customer_type', 'lines.product:id,code,name,brand_name,strength,description,base_uom_id', 'lines.product.baseUom:id,code', 'lines.uom:id,code', 'lines.batchAllocations.batch:id,batch_number,expiry_date'])
            ->findOrFail($sale);

        // What a reprinted receipt needs: who made the sale, and the money
        // allocated to it (a sale has no direct payment relation).
        $payload = $sale->toArray() + [
            'served_by' => User::where('id', $sale->user_id)->value('name'),
            'payments' => DB::table('payment_allocations as pa')
                ->join('payments as p', 'p.id', '=', 'pa.payment_id')
                ->where('pa.allocated_to_type', 'sale')->where('pa.allocated_to_id', $sale->id)
                ->get(['p.method', 'p.reference', 'pa.amount']),
        ];
        if (! $request->user()->can('product.cost.view')) {
            // Part 18.2 — cost and margin are gated fields, not hidden buttons.
            unset($payload['cost_total']);
            foreach ($payload['lines'] as &$line) {
                unset($line['unit_cost'], $line['line_cost']);
                foreach ($line['batch_allocations'] as &$alloc) {
                    unset($alloc['unit_cost']);
                }
            }
        }

        return response()->json($payload);
    }

    /**
     * POST /api/sales/checkout — Part 10.3. Atomic; bound to a quote_id;
     * idempotent on the Idempotency-Key header (DUPLICATE_REQUEST → 200).
     */
    public function checkout(Request $request, CheckoutService $checkout): JsonResponse
    {
        $this->requirePermission($request, 'sale.create');

        $data = $request->validate([
            'quote_id' => ['required', 'uuid'],
            'store_id' => ['required', 'uuid', TenantRules::exists('stores')],
            'terminal_id' => ['nullable', 'string', 'max:50'],
            'sub_type' => ['nullable', 'string', 'max:30'],
            'approve' => ['nullable', 'boolean'],
            'sale_date' => ['nullable', 'date_format:Y-m-d'],
            'backdate_reason' => ['nullable', 'string', 'max:255'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', 'in:CASH,MPESA,BANK,CARD,CHEQUE'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ]);

        $key = $this->idempotencyKey($request);
        if ($existing = Sale::where('idempotency_key', $key)->first()) {
            return response()->json($existing->load('lines.batchAllocations'))->header('X-Idempotent-Replay', 'true');
        }

        $effectiveAt = null;
        if (! empty($data['sale_date']) && $data['sale_date'] !== today()->toDateString()) {
            if ($data['sale_date'] > today()->toDateString()) {
                return $this->error('SALE_DATE_IN_FUTURE', 'A sale cannot be dated in the future.', 422);
            }
            $this->requirePermission($request, 'sale.backdate');
            if (blank($data['backdate_reason'] ?? null)) {
                return $this->error('BACKDATE_REASON_REQUIRED', 'Say why this sale was not recorded on the day.', 422);
            }
            // The date the sale happened, at the time it was keyed in, so ordering within the day holds.
            $effectiveAt = Carbon::parse($data['sale_date'])->setTimeFrom(now());
        }

        $approvedBy = null;
        if ($request->boolean('approve')) {
            $this->requirePermission($request, 'sale.discount.approve');
            $approvedBy = $request->user()->id;
        }

        $sale = $checkout->checkoutFromQuote($data['quote_id'], [
            'store_id' => $data['store_id'],
            'user_id' => $request->user()->id,
            'terminal_id' => $data['terminal_id'] ?? null,
            'sub_type' => $data['sub_type'] ?? null,
            'idempotency_key' => $key,
            'payments' => array_map(fn ($p) => ['method' => $p['method'], 'amount' => (string) $p['amount'], 'reference' => $p['reference'] ?? null], $data['payments'] ?? []),
            'approved_by' => $approvedBy,
            'effective_at' => $effectiveAt,
            'backdate_reason' => $data['backdate_reason'] ?? null,
        ]);

        return response()->json($sale, 201);
    }

    /**
     * POST /api/sales/{id}/void — Part 6.8. Reason mandatory; never a delete.
     */
    public function void(Request $request, string $sale, VoidSaleService $voids): JsonResponse
    {
        $this->requirePermission($request, 'sale.void');

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $sale = Sale::where('branch_id', $this->branchId($request))->findOrFail($sale);

        return response()->json($voids->void($sale, $data['reason'], $request->user()->id));
    }

    /**
     * POST /api/sales/{id}/correct — fix a posted invoice's date, line
     * quantities or unit prices (net of VAT). See SaleCorrectionService.
     */
    public function correct(Request $request, string $sale, SaleCorrectionService $corrections): JsonResponse
    {
        $this->requirePermission($request, 'sale.correct');
        $sale = Sale::where('branch_id', $this->branchId($request))->findOrFail($sale);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'posted_at' => ['nullable', 'date', 'before_or_equal:today'],
            'lines' => ['nullable', 'array'],
            'lines.*.id' => ['required', 'uuid', 'distinct', Rule::exists('sale_lines', 'id')->where('sale_id', $sale->id)],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $corrected = $corrections->correct($sale, $data, $data['reason'], $request->user()->id);
        } catch (SaleCorrectionBlockedException|InsufficientStockException $e) {
            return $this->error('SALE_CORRECTION_BLOCKED', $e->getMessage(), 409);
        } catch (NoOpenPeriodException $e) {
            return $this->error('PERIOD_CLOSED', $e->getMessage().' The correction touches a closed period; issue a credit note instead.', 409);
        }

        return response()->json($corrected);
    }
}
