import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PackageCheck, Plus, Trash2, Truck } from 'lucide-react'
import { Fragment, useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { PdfDownloadButton } from '../../components/PdfDownloadButton'
import { GrnExcelButton } from './GrnExcelButton'
import { ProductSearch } from '../../components/ProductSearch'
import { DataTable, type Column } from '../../components/ui/DataTable'
import { Drawer } from '../../components/ui/Drawer'
import { CorrectReceiptModal } from '../corrections/CorrectionModals'
import { MoneyCell, QtyCell } from '../../components/ui/MoneyCell'
import { FilterBar, Page, PageHeader } from '../../components/ui/PageHeader'
import { Pagination } from '../../components/ui/Pagination'
import { InlineError, LoadingSkeleton } from '../../components/ui/States'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { Button, DescriptionList, DrawerFooter, Field, FormSection, PrimaryAction, Select } from '../../components/ui/primitives'
import { apiDelete, apiGet, apiPost, apiPut } from '../../lib/api'
import { formatDate, formatDateTime } from '../../lib/format'
import { usePurchaseOrder, useStores, useSuppliers, useTaxCodes } from '../../lib/hooks'
import { usePermission } from '../../lib/permissions'
import { toast } from '../../lib/toast'
import type { GoodsReceipt, Paginated, Product, PurchaseOrder } from '../../lib/types'
import { DraftConflictBanner, DraftSaveStatus } from './DraftSaveStatus'
import { SellingPricesPanel } from './SellingPricesPanel'
import { asDraftConflict, useDraftAutosave } from './useDraftAutosave'
import { decimalInput, netFromTrade, tradeTermsLabel } from './tradeTerms'

type GrnLine = {
  key: string
  purchase_order_line_id: string | null
  product_id: string
  product_label: string
  uom_id: string
  uom_options: { id: string; code: string }[]
  qty_ordered: string
  qty_delivered: string
  qty_accepted: string
  qty_rejected: string
  rejection_reason: string
  batch_number: string
  /** The brand this batch of the generic came as; blank when it is the product's own. */
  brand_name: string
  expiry_date: string
  manufacture_date: string
  unit_cost: string
  trade_price: string
  discount_pct: string
  /** VAT as charged on the supplier's invoice: 16% or zero-rated. Blank until the receiver answers. */
  vat: '' | 'STANDARD' | 'ZERO'
  temperature_on_arrival: string
  coa_received: boolean
  /** New selling price per price list id, in the received unit; blank means leave as is. */
  selling_prices: Record<string, string>
  /** A further batch of the line above it: same product and order line, its own batch number and expiry. */
  is_extra_batch?: boolean
}

/** One ordered line can arrive in several batches; these rows share its order line (or, without an order, its product). */
const sameOrderedLine = (a: GrnLine, b: GrnLine) => (a.purchase_order_line_id ? a.purchase_order_line_id === b.purchase_order_line_id : a.product_id === b.product_id)

function blankLine(): Omit<GrnLine, 'key' | 'product_id' | 'product_label' | 'uom_id' | 'uom_options'> {
  return { purchase_order_line_id: null, qty_ordered: '', qty_delivered: '', qty_accepted: '', qty_rejected: '', rejection_reason: '', batch_number: '', brand_name: '', expiry_date: '', manufacture_date: '', unit_cost: '', trade_price: '', discount_pct: '', vat: '', temperature_on_arrival: '', coa_received: false, selling_prices: {} }
}

/** Part 9.2 — PO-backed receipt; batch + expiry mandatory; creates the batch as PENDING_QC. */
export default function GoodsReceiptsPage() {
  const [params, setParams] = useSearchParams()
  const canCreate = usePermission('grn.create')
  const suppliers = useSuppliers()
  const [status, setStatus] = useState('')
  const [supplierFilter, setSupplierFilter] = useState('')
  const [page, setPage] = useState(1)
  const queryClient = useQueryClient()
  // The draft open in the form. A new receipt is opened straight away, so no work is held only in the window.
  const [draftId, setDraftId] = useState<string | null>(null)
  const selectedId = params.get('receipt')

  const startDraft = useMutation({
    meta: { silent: true },
    mutationFn: (purchaseOrderId: string | null) => apiPost<GoodsReceipt>('/api/goods-receipts/drafts', { purchase_order_id: purchaseOrderId }),
    onSuccess: (grn) => {
      queryClient.invalidateQueries({ queryKey: ['goods-receipts'] })
      setDraftId(grn.id)
    },
  })

  // A link from a purchase order opens a receipt already against that order.
  const openedFromOrder = useRef(false)
  useEffect(() => {
    const purchaseOrder = params.get('po')
    if (!purchaseOrder || openedFromOrder.current) return
    openedFromOrder.current = true
    startDraft.mutate(purchaseOrder)
    setParams({})
    // Runs once for the link that opened the page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const list = useQuery({
    queryKey: ['goods-receipts', 'list', status, supplierFilter, page],
    queryFn: () => apiGet<Paginated<GoodsReceipt>>('/api/goods-receipts', { status, supplier_id: supplierFilter, page, per_page: 50 }),
    placeholderData: (prev) => prev,
  })

  const columns: Column<GoodsReceipt>[] = [
    { key: 'doc', header: 'Document', render: (g) => <span className="font-semibold tabular">{g.doc_number}</span>, sortValue: (g) => g.doc_number },
    {
      key: 'po',
      header: 'Purchase order',
      render: (g) =>
        g.purchase_order ? (
          <span className="tabular">{g.purchase_order.doc_number}</span>
        ) : g.status === 'DRAFT' ? (
          <span className="text-xs text-slate-500">Not chosen yet</span>
        ) : (
          <StatusBadge status="EMERGENCY" tone="amber" label="Emergency" />
        ),
    },
    { key: 'supplier', header: 'Supplier', render: (g) => g.supplier?.name ?? '—', sortValue: (g) => g.supplier?.name ?? '' },
    { key: 'store', header: 'Store', render: (g) => g.store?.code ?? '—' },
    { key: 'status', header: 'Status', render: (g) => <StatusBadge status={g.status} /> },
    {
      key: 'lines',
      header: 'Lines',
      align: 'right',
      render: (g) => <span className="tabular">{g.status === 'DRAFT' ? ((g.draft_payload?.lines as unknown[] | undefined)?.length ?? 0) : (g.lines_count ?? '—')}</span>,
    },
    { key: 'received', header: 'Received', render: (g) => formatDateTime(g.received_at ?? g.created_at), sortValue: (g) => g.received_at ?? g.created_at ?? '' },
    {
      key: 'pdf',
      header: 'Download',
      align: 'right',
      render: (g) =>
        g.status === 'DRAFT' ? null : (
          <span className="inline-flex gap-1 whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
            <PdfDownloadButton url={`/api/goods-receipts/${g.id}/pdf`} filename={g.doc_number} label="PDF" />
            <GrnExcelButton id={g.id} docNumber={g.doc_number} />
          </span>
        ),
    },
  ]

  return (
    <Page>
      <PageHeader
        parent="Procurement & Supply"
        title="Goods Receipts (GRN)"
        subtitle="Mandatory batch & expiry verification, cold chain temperature logging, and PENDING QC quarantine creation"
        actions={
          canCreate ? (
            <div id="tour-grn-new">
              <PrimaryAction icon={Plus} onClick={() => startDraft.mutate(params.get('po'))} disabled={startDraft.isPending}>
                New goods receipt
              </PrimaryAction>
            </div>
          ) : null
        }
      />
      <div id="tour-grn-filters">
        <FilterBar>
          <Field label="Status"><Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}><option value="">All Statuses</option><option value="DRAFT">Draft</option><option value="POSTED">Posted</option></Select></Field>
          <Field label="Supplier"><Select value={supplierFilter} onChange={(e) => { setSupplierFilter(e.target.value); setPage(1) }}><option value="">All Suppliers</option>{(suppliers.data?.data ?? []).map((s) => (<option key={s.id} value={s.id}>{s.name}</option>))}</Select></Field>
        </FilterBar>
      </div>
      <div id="tour-grn-table" className="ui-card">
        <DataTable columns={columns} rows={list.data?.data} rowKey={(g) => g.id} isLoading={list.isLoading} error={list.error} onRetry={() => list.refetch()} onRowClick={(g) => (g.status === 'DRAFT' ? setDraftId(g.id) : setParams({ receipt: g.id }))} selectedKey={draftId ?? selectedId} emptyTitle="No goods receipts" />
        <Pagination page={list.data} onPage={setPage} />
      </div>
      {draftId && (
        <GoodsReceiptDraftDrawer
          id={draftId}
          onClose={() => {
            setDraftId(null)
            queryClient.invalidateQueries({ queryKey: ['goods-receipts'] })
          }}
          onPosted={(grn) => {
            setDraftId(null)
            setParams({ receipt: grn.id })
          }}
        />
      )}
      <ReceiptDrawer id={selectedId} onClose={() => setParams({})} />
    </Page>
  )
}

/** The goods receipt form while it is a draft: the same fields as a receipt, saved as they are typed. */
type GrnDraftForm = {
  purchase_order_id: string
  supplier_id: string
  store_id: string
  is_emergency: boolean
  received_on: string
  lines: GrnLine[]
}

/** The form as the server's draft holds it. Unfilled values come back as nulls; they read as blanks. */
function readGrnForm(grn: GoodsReceipt): GrnDraftForm {
  const payload = (grn.draft_payload ?? {}) as Partial<Omit<GrnDraftForm, 'lines'>> & { lines?: Array<Record<string, unknown>> }
  return {
    purchase_order_id: payload.purchase_order_id ?? grn.purchase_order_id ?? '',
    supplier_id: payload.supplier_id ?? grn.supplier_id ?? '',
    store_id: payload.store_id ?? grn.store_id ?? '',
    is_emergency: payload.is_emergency ?? grn.is_emergency,
    received_on: payload.received_on ?? '',
    lines: (payload.lines ?? []).map((saved, index) => {
      const line = { ...blankLine() } as Record<string, unknown>
      for (const field of Object.keys(blankLine())) {
        if (saved[field] !== undefined && saved[field] !== null) line[field] = saved[field]
      }
      return {
        ...line,
        key: (saved.key as string | undefined) ?? `${String(saved.product_id ?? 'line')}-${index}`,
        product_id: (saved.product_id as string | null) ?? '',
        product_label: (saved.product_label as string | undefined) ?? '',
        uom_id: (saved.uom_id as string | null) ?? '',
        uom_options: (saved.uom_options as GrnLine['uom_options'] | undefined) ?? [],
        is_extra_batch: saved.is_extra_batch === true,
      } as unknown as GrnLine
    }),
  }
}

/** Every field of the form, as the autosave sends it. */
function grnDraftBody(form: GrnDraftForm, baseRevision: number) {
  return {
    base_revision: baseRevision,
    purchase_order_id: form.is_emergency ? null : form.purchase_order_id || null,
    supplier_id: form.supplier_id || null,
    store_id: form.store_id || null,
    is_emergency: form.is_emergency,
    received_on: form.received_on || null,
    lines: form.lines,
  }
}

/** The body that posts the draft: the receipt as it is checked, with the rules applied in full. */
function grnPostBody(form: GrnDraftForm, baseRevision: number, options: { defaultStoreId: string; todayIso: string; canSetPrices: boolean }) {
  return {
    base_revision: baseRevision,
    purchase_order_id: form.is_emergency ? null : form.purchase_order_id || null,
    supplier_id: form.supplier_id,
    store_id: form.store_id || options.defaultStoreId,
    is_emergency: form.is_emergency,
    received_on: form.received_on || options.todayIso,
    lines: form.lines.map((l) => ({
      purchase_order_line_id: form.is_emergency ? null : l.purchase_order_line_id,
      product_id: l.product_id,
      uom_id: l.uom_id,
      qty_delivered: l.qty_delivered,
      qty_accepted: l.qty_accepted,
      qty_rejected: l.qty_rejected || '0',
      rejection_reason: l.rejection_reason || null,
      batch_number: l.batch_number,
      brand_name: l.brand_name.trim() || null,
      expiry_date: l.expiry_date,
      manufacture_date: l.manufacture_date || null,
      unit_cost: l.unit_cost,
      trade_price: l.trade_price || null,
      discount_pct: l.trade_price ? l.discount_pct || '0' : null,
      vat: l.vat || null,
      temperature_on_arrival: l.temperature_on_arrival || null,
      coa_received: l.coa_received,
      ...(options.canSetPrices ? { selling_prices: sellingPriceEntries(l) } : {}),
    })),
  }
}

export interface GoodsReceiptDraftDrawerProps {
  id: string
  onClose: () => void
  onPosted: (grn: GoodsReceipt) => void
}

/** A goods receipt still being entered. It is saved as it is typed, so closing the form loses nothing. */
function GoodsReceiptDraftDrawer({ id, onClose, onPosted }: GoodsReceiptDraftDrawerProps) {
  const draft = useQuery({
    queryKey: ['goods-receipts', id],
    queryFn: () => apiGet<GoodsReceipt>(`/api/goods-receipts/${id}`),
    staleTime: Infinity,
    refetchOnWindowFocus: false,
  })

  if (draft.isPending) {
    return (
      <Drawer open onClose={onClose} title="Opening draft…" width={1180}>
        <LoadingSkeleton rows={4} />
      </Drawer>
    )
  }
  if (draft.isError || draft.data.status !== 'DRAFT') {
    return (
      <Drawer open onClose={onClose} title="Goods receipt draft" width={1180}>
        <InlineError error={draft.error ?? new Error('This goods receipt has already been posted, so it is no longer a draft.')} />
      </Drawer>
    )
  }
  return <GoodsReceiptDraftForm key={draft.data.id} draft={draft.data} onClose={onClose} onPosted={onPosted} />
}

function GoodsReceiptDraftForm({ draft, onClose, onPosted }: { draft: GoodsReceipt } & Omit<GoodsReceiptDraftDrawerProps, 'id'>) {
  const queryClient = useQueryClient()
  const stores = useStores()
  const suppliers = useSuppliers()
  const canSetPrices = usePermission('price.manage')
  const taxCodes = useTaxCodes()
  // The two answers the receiving bay can give, mapped to this organisation's VAT codes.
  const vatOf = (taxCodeId: string | null | undefined): GrnLine['vat'] => {
    const code = (taxCodes.data ?? []).find((t) => t.id === taxCodeId)?.code
    return code === 'VAT_STD' ? 'STANDARD' : code === 'VAT_ZERO' ? 'ZERO' : ''
  }
  const todayIso = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)

  const autosave = useDraftAutosave<GrnDraftForm>({
    storageKey: `goods-receipt:${draft.id}`,
    saved: readGrnForm(draft),
    revision: draft.draft_revision ?? 0,
    save: async (form, baseRevision) => {
      try {
        const saved = await apiPut<GoodsReceipt>(`/api/goods-receipts/${draft.id}/draft`, grnDraftBody(form, baseRevision))
        return saved.draft_revision ?? baseRevision + 1
      } catch (error) {
        throw asDraftConflict(error)
      }
    },
  })

  const form = autosave.value
  const setForm = (patch: Partial<GrnDraftForm>) => autosave.setValue((current) => ({ ...current, ...patch }))
  const poId = form.purchase_order_id
  const supplierId = form.supplier_id
  const setSupplierId = (supplier_id: string) => setForm({ supplier_id })
  const storeId = form.store_id
  const setStoreId = (store_id: string) => setForm({ store_id })
  const emergency = form.is_emergency
  const receivedOn = form.received_on || todayIso
  const setReceivedOn = (received_on: string) => setForm({ received_on })
  const lines = form.lines
  const setLines = (next: GrnLine[]) => setForm({ lines: next })
  const [pricesOpen, setPricesOpen] = useState<string | null>(null)
  const defaultStoreId = stores.data?.find((s) => s.store_type === 'MAIN')?.id || stores.data?.[0]?.id || ''
  const effectiveStore = storeId || defaultStoreId

  const pos = useQuery({ queryKey: ['purchase-orders', 'receivable'], queryFn: () => apiGet<Paginated<PurchaseOrder>>('/api/purchase-orders', { per_page: 200 }) })
  const receivable = (pos.data?.data ?? []).filter((po) => ['APPROVED', 'SENT', 'PARTIALLY_RECEIVED'].includes(po.status))
  const po = usePurchaseOrder(emergency ? null : poId || null)

  /** Choosing an order fills its lines (product, unit, ordered quantity, price) for the receiving bay to check. */
  async function choosePurchaseOrder(nextPoId: string) {
    if (!nextPoId) {
      setForm({ purchase_order_id: '', lines: [] })
      return
    }
    const detail = await apiGet<PurchaseOrder>(`/api/purchase-orders/${nextPoId}`)
    setForm({
      purchase_order_id: nextPoId,
      supplier_id: detail.supplier_id ?? '',
      lines: (detail.lines ?? []).map((l) => ({
        key: l.id,
        ...blankLine(),
        purchase_order_line_id: l.id,
        product_id: l.product_id,
        product_label: l.product ? `${l.product.name} · ${l.product.code ?? ''}` : l.product_id.slice(0, 8),
        uom_id: l.uom_id,
        uom_options: [{ id: l.uom_id, code: l.uom?.code ?? l.uom_id.slice(0, 8) }],
        qty_ordered: l.qty_ordered,
        qty_delivered: String(Number(l.qty_ordered)),
        qty_accepted: String(Number(l.qty_ordered)),
        unit_cost: String(Number(l.unit_price)),
        trade_price: l.trade_price != null ? String(Number(l.trade_price)) : '',
        discount_pct: l.discount_pct != null ? String(Number(l.discount_pct)) : '',
        vat: vatOf(l.product?.tax_code_id),
      })),
    })
  }

  // A receipt opened from an order fills its lines the first time it is shown.
  const prefilled = useRef(false)
  useEffect(() => {
    if (prefilled.current || emergency || !poId || lines.length > 0) return
    prefilled.current = true
    void choosePurchaseOrder(poId)
    // Runs once, when the draft is first shown.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const reloadSaved = useMutation({
    mutationFn: () => apiGet<GoodsReceipt>(`/api/goods-receipts/${draft.id}`),
    onSuccess: (fresh) => autosave.reload(readGrnForm(fresh), fresh.draft_revision ?? 0),
  })

  const post = useMutation({
    mutationFn: async () => {
      if (!(await autosave.flush())) {
        throw new Error('Not every change is saved yet. Resolve the save status, then post again.')
      }
      const current = autosave.snapshot()
      return apiPost<GoodsReceipt>(`/api/goods-receipts/${draft.id}/post`, grnPostBody(current.value, current.revision, { defaultStoreId, todayIso, canSetPrices }))
    },
    onSuccess: (grn) => {
      autosave.finish()
      queryClient.setQueryData(['goods-receipts', grn.id], grn)
      queryClient.invalidateQueries({ queryKey: ['goods-receipts'] })
      queryClient.invalidateQueries({ queryKey: ['inventory'] })
      queryClient.invalidateQueries({ queryKey: ['batches'] })
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] })
      queryClient.invalidateQueries({ queryKey: ['selling-prices'] })
      queryClient.invalidateQueries({ queryKey: ['price-lists'] })
      toast.success(`Goods receipt ${grn.doc_number} posted`, 'Batches created as PENDING QC; release them in Batches & Expiry.')
      onPosted(grn)
    },
  })

  const discard = useMutation({
    mutationFn: () => apiDelete(`/api/goods-receipts/${draft.id}/draft`),
    onSuccess: () => {
      autosave.finish()
      queryClient.invalidateQueries({ queryKey: ['goods-receipts'] })
      toast.success(`${draft.doc_number} discarded`)
      onClose()
    },
  })

  function addManualLine(p: Product) {
    const uoms = (p.uoms ?? []).filter((u) => u.is_purchase || u.is_base)
    setLines([...lines, { key: `${p.id}-${Date.now()}`, ...blankLine(), product_id: p.id, product_label: `${p.name} · ${p.code}`, uom_id: uoms[0]?.uom_id ?? p.base_uom_id, uom_options: uoms.map((u) => ({ id: u.uom_id, code: u.uom?.code ?? '' })), vat: vatOf(p.tax_code_id) }])
  }
  /**
   * Adds a row for another batch of the same delivered line, right after its
   * last batch: product, unit, prices and VAT carry over; batch, expiry and
   * dates are new, and the quantity defaults to what is still undelivered.
   */
  function addBatch(line: GrnLine) {
    const group = lines.filter((x) => sameOrderedLine(x, line))
    const delivered = group.reduce((sum, x) => sum + (Number(x.qty_delivered) || 0), 0)
    const remaining = Math.max(0, (Number(line.qty_ordered) || 0) - delivered)
    const qty = remaining > 0 ? String(remaining) : ''
    const extra: GrnLine = {
      ...line,
      key: `${line.product_id}-${Date.now()}`,
      qty_delivered: qty,
      qty_accepted: qty,
      qty_rejected: '',
      rejection_reason: '',
      batch_number: '',
      expiry_date: '',
      manufacture_date: '',
      temperature_on_arrival: '',
      coa_received: false,
      // Selling prices are set once per product, on its first row.
      selling_prices: {},
      is_extra_batch: true,
    }
    const last = lines.lastIndexOf(group[group.length - 1])
    setLines([...lines.slice(0, last + 1), extra, ...lines.slice(last + 1)])
  }
  function update(key: string, patch: Partial<GrnLine>) {
    setLines(lines.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  }
  /** Trade price or discount changed: the unit cost follows; the receiver can still key their own. */
  function updateTerms(line: GrnLine, patch: Pick<Partial<GrnLine>, 'trade_price' | 'discount_pct'>) {
    const next = { ...line, ...patch }
    update(line.key, { ...patch, unit_cost: netFromTrade(next.trade_price, next.discount_pct) || line.unit_cost })
  }

  const valid =
    !!supplierId && !!effectiveStore && lines.length > 0 && (emergency || !!poId) &&
    lines.every((l) => l.product_id && l.uom_id && l.batch_number && l.expiry_date && !!l.vat && /^\d+(\.\d+)?$/.test(l.qty_delivered) && /^\d+(\.\d+)?$/.test(l.qty_accepted) && /^\d+(\.\d+)?$/.test(l.unit_cost) && Number(l.discount_pct || 0) <= 100 && (emergency || l.purchase_order_line_id) && Object.values(l.selling_prices).every((v) => v === '' || /^\d+(\.\d+)?$/.test(v)))

  return (
    <Drawer
      open
      onClose={onClose}
      title={`Goods receipt ${draft.doc_number}`}
      subtitle="Draft: saved as you type. Post it once the delivery has been checked."
      width={1180}
      footer={
        <DrawerFooter
          badge={`${lines.length} lines`}
          summary={<DraftSaveStatus status={autosave.status} savedAt={autosave.savedAt} errorMessage={autosave.errorMessage} restoredFromDevice={autosave.restoredFromDevice} />}
          onCancel={onClose}
          onSubmit={() => post.mutate()}
          submitLabel="Post goods receipt"
          disabled={!valid || post.isPending}
          isPending={post.isPending}
        >
          <Button size="sm" variant="ghost" onClick={() => { if (window.confirm(`Discard ${draft.doc_number}? Nothing has been posted from it, so it is removed for good.`)) discard.mutate() }} className="text-rose-600 hover:bg-rose-50">
            Discard draft
          </Button>
        </DrawerFooter>
      }
    >
      <div className="space-y-4">
        {autosave.status === 'conflict' && (
          <DraftConflictBanner busy={reloadSaved.isPending} onLoadSaved={() => reloadSaved.mutate()} onKeepMine={() => autosave.keepMine()} />
        )}
        <FormSection
          title="Procurement Source & Receiving Store"
          description="Link to an approved purchase order or initiate an emergency audited receipt"
          icon={Truck}
          badge="Required"
        >
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <Field label="Purchase Order" required={!emergency} className="sm:col-span-2">
              <Select value={poId} disabled={emergency} onChange={(e) => void choosePurchaseOrder(e.target.value)}>
                <option value="">Choose approved purchase order…</option>
                {receivable.map((p) => (<option key={p.id} value={p.id}>{p.doc_number} · {p.supplier?.name} · {p.status}</option>))}
              </Select>
            </Field>
            <Field label="Receiving Store" required>
              <Select value={effectiveStore} onChange={(e) => setStoreId(e.target.value)}>
                {(stores.data ?? []).map((s) => (<option key={s.id} value={s.id}>{s.code} · {s.name}</option>))}
              </Select>
            </Field>
            <Field label="Date received" required>
              <input type="date" value={receivedOn} max={todayIso} onChange={(e) => setReceivedOn(e.target.value)} className="ui-input h-9" />
            </Field>
            {emergency && (
              <Field label="Supplier" required className="sm:col-span-3">
                <Select value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
                  <option value="">Choose supplier…</option>
                  {(suppliers.data?.data ?? []).map((s) => (<option key={s.id} value={s.id}>{s.name}</option>))}
                </Select>
              </Field>
            )}
          </div>
          <label className="flex items-center gap-2 text-xs font-semibold text-slate-700 mt-2 cursor-pointer">
            <input type="checkbox" checked={emergency} onChange={(e) => setForm(e.target.checked ? { is_emergency: true, purchase_order_id: '', lines: [] } : { is_emergency: false })} className="rounded border-slate-300 text-blue-600 focus:ring-blue-500" />
            <span>Emergency receipt without a purchase order (audited log entry created)</span>
          </label>
        </FormSection>

        {po.isLoading && <LoadingSkeleton rows={3} />}
        {po.isError && <InlineError error={po.error} />}
        {po.data && (po.data.goods_receipts ?? []).length > 0 && (
          <div className="p-3 bg-blue-50/60 border border-blue-200/60 rounded-xl text-xs text-blue-800">
            <strong>Previous Receipts:</strong> {po.data.goods_receipts!.map((g) => `${g.doc_number} (${g.status})`).join(', ')}. Adjust delivered quantities to what arrived today.
          </div>
        )}
        {emergency && <Field label="Add Products"><ProductSearch onSelect={addManualLine} /></Field>}

        <FormSection
          title="Received Line Items & Batch Verification"
          description="Verify delivered, accepted, and rejected units with batch numbers and cold-chain temperature"
          icon={PackageCheck}
          badge={`${lines.length} lines`}
        >
          {lines.length > 0 ? (
            <div className="overflow-x-auto rounded-xl border border-slate-200">
              <table className="ui-table min-w-[1260px]">
                <thead><tr><th>Product</th><th>UOM</th><th className="text-right">Ordered</th><th>Delivered</th><th>Accepted</th><th>Rejected</th><th>Batch no.</th><th>Brand</th><th>Expiry</th><th>Mfg date</th><th>Trade price</th><th>Disc. %</th><th>Unit cost</th><th>VAT on invoice</th><th>Temp °C</th><th>COA</th><th /></tr></thead>
                <tbody>
                  {lines.map((l) => (
                    <Fragment key={l.key}>
                    <tr>
                      <td className={`text-xs font-semibold text-slate-900 ${l.is_extra_batch ? 'pl-6 border-l-2 border-blue-200' : ''}`}>
                        {l.is_extra_batch ? <span className="text-slate-500">↳ another batch of {l.product_label}</span> : l.product_label}
                        <button type="button" onClick={() => addBatch(l)} className="block mt-1 text-xs font-semibold text-blue-600 hover:text-blue-700 hover:underline">+ Add batch</button>
                        <BatchTotals line={l} lines={lines} />
                        {canSetPrices && !l.is_extra_batch && (
                          <button type="button" onClick={() => setPricesOpen(pricesOpen === l.key ? null : l.key)} className="block mt-1 text-xs font-semibold text-blue-600 hover:text-blue-700 hover:underline">
                            {pricesOpen === l.key ? 'Hide selling prices' : `Selling prices${sellingPriceEntries(l).length ? ` (${sellingPriceEntries(l).length} new)` : ''}`}
                          </button>
                        )}
                      </td>
                      <td>
                        {l.uom_options.length > 1 ? (
                          <select value={l.uom_id} onChange={(e) => update(l.key, { uom_id: e.target.value })} className="ui-input h-7 w-auto text-xs">{l.uom_options.map((u) => (<option key={u.id} value={u.id}>{u.code}</option>))}</select>
                        ) : (
                          <span className="tabular text-xs font-bold text-slate-600">{l.uom_options[0]?.code ?? l.uom_id.slice(0, 8)}</span>
                        )}
                      </td>
                      <td className="text-right">{l.is_extra_batch ? <span className="text-xs text-slate-400">same line</span> : <QtyCell value={l.qty_ordered || null} />}</td>
                      <td><input value={l.qty_delivered} onChange={(e) => update(l.key, { qty_delivered: e.target.value.replace(/[^\d.]/g, '') })} className="ui-input h-7 w-16 tabular text-right font-bold" /></td>
                      <td><input value={l.qty_accepted} onChange={(e) => update(l.key, { qty_accepted: e.target.value.replace(/[^\d.]/g, '') })} className="ui-input h-7 w-16 tabular text-right font-bold text-emerald-600" /></td>
                      <td>
                        <input value={l.qty_rejected} onChange={(e) => update(l.key, { qty_rejected: e.target.value.replace(/[^\d.]/g, '') })} className="ui-input h-7 w-14 tabular text-right text-rose-600" />
                        {Number(l.qty_rejected) > 0 && <input value={l.rejection_reason} placeholder="Reason" onChange={(e) => update(l.key, { rejection_reason: e.target.value })} className="ui-input h-7 w-28 mt-1" />}
                      </td>
                      <td><input value={l.batch_number} onChange={(e) => update(l.key, { batch_number: e.target.value })} className="ui-input h-7 w-28 tabular font-semibold" placeholder="BATCH-001" /></td>
                      <td><input value={l.brand_name} onChange={(e) => update(l.key, { brand_name: e.target.value })} className="ui-input h-7 w-32" placeholder="Brand (optional)" maxLength={150} aria-label="Brand" /></td>
                      <td><input type="date" value={l.expiry_date} onChange={(e) => update(l.key, { expiry_date: e.target.value })} className="ui-input h-7 w-36" /></td>
                      <td><input type="date" value={l.manufacture_date} onChange={(e) => update(l.key, { manufacture_date: e.target.value })} className="ui-input h-7 w-36" /></td>
                      <td><input value={l.trade_price} placeholder="Optional" onChange={(e) => updateTerms(l, { trade_price: decimalInput(e.target.value) })} className="ui-input h-7 w-20 tabular text-right" /></td>
                      <td><input value={l.discount_pct} placeholder="0" onChange={(e) => updateTerms(l, { discount_pct: decimalInput(e.target.value) })} className="ui-input h-7 w-14 tabular text-right" /></td>
                      <td><input value={l.unit_cost} title={l.trade_price ? 'Filled from trade price less discount. Change it to match the invoice.' : undefined} onChange={(e) => update(l.key, { unit_cost: decimalInput(e.target.value) })} className="ui-input h-7 w-20 tabular text-right font-bold" /></td>
                      <td>
                        <select
                          value={l.vat}
                          onChange={(e) => update(l.key, { vat: e.target.value as GrnLine['vat'] })}
                          title="As charged on the supplier's invoice. This sets what the till charges the customer."
                          className={`ui-input h-7 w-28 text-xs ${l.vat ? '' : 'border-amber-400 bg-amber-50'}`}
                        >
                          <option value="">Choose…</option>
                          <option value="ZERO">No · zero-rated</option>
                          <option value="STANDARD">Yes · 16%</option>
                        </select>
                      </td>
                      <td><input value={l.temperature_on_arrival} placeholder="°C" onChange={(e) => update(l.key, { temperature_on_arrival: e.target.value.replace(/[^-\d.]/g, '') })} className="ui-input h-7 w-14 tabular text-right" /></td>
                      <td><input type="checkbox" checked={l.coa_received} onChange={(e) => update(l.key, { coa_received: e.target.checked })} /></td>
                      <td><Button size="sm" variant="ghost" onClick={() => setLines(lines.filter((x) => x.key !== l.key))} aria-label="Remove"><Trash2 size={13} /></Button></td>
                    </tr>
                    {canSetPrices && pricesOpen === l.key && (
                      <tr>
                        <td colSpan={16} className="bg-slate-50/70">
                          <SellingPricesPanel
                            productId={l.product_id}
                            uomId={l.uom_id}
                            uomCode={l.uom_options.find((u) => u.id === l.uom_id)?.code ?? ''}
                            buyingCost={l.unit_cost}
                            values={l.selling_prices}
                            onChange={(selling_prices) => update(l.key, { selling_prices })}
                          />
                        </td>
                      </tr>
                    )}
                    </Fragment>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className="text-xs text-slate-500 py-3 text-center">Select a purchase order above to load expected products and quantities.</p>
          )}
        </FormSection>

        {post.isError && <InlineError error={post.error} />}
      </div>
    </Drawer>
  )
}

/** The prices keyed on a line, ready to post. */
/** Under the last batch row of a line split into batches: how the batches add up against the order. */
function BatchTotals({ line, lines }: { line: GrnLine; lines: GrnLine[] }) {
  const group = lines.filter((x) => sameOrderedLine(x, line))
  if (group.length < 2 || group[group.length - 1].key !== line.key) return null
  const delivered = group.reduce((sum, x) => sum + (Number(x.qty_delivered) || 0), 0)
  const ordered = Number(group[0].qty_ordered) || 0
  const tone = ordered === 0 || delivered === ordered ? 'text-emerald-700' : delivered > ordered ? 'text-rose-600' : 'text-amber-700'
  return (
    <div className={`mt-1 text-xs font-medium ${tone}`}>
      {group.length} batches · {delivered} delivered{ordered ? ` of ${ordered} ordered` : ''}
    </div>
  )
}

function sellingPriceEntries(line: GrnLine): { price_list_id: string; unit_price: string }[] {
  return Object.entries(line.selling_prices)
    .filter(([, price]) => price !== '')
    .map(([price_list_id, unit_price]) => ({ price_list_id, unit_price }))
}

function ReceiptDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
  const receipt = useQuery({ queryKey: ['goods-receipts', id], queryFn: () => apiGet<GoodsReceipt>(`/api/goods-receipts/${id}`), enabled: !!id })
  const canCorrect = usePermission('grn.correct')
  const [correcting, setCorrecting] = useState(false)
  const g = receipt.data
  return (
    <Drawer open={!!id} onClose={onClose} title={g?.doc_number ?? 'Goods receipt'} subtitle={g ? `${g.purchase_order ? `PO ${g.purchase_order.doc_number}` : 'Emergency receipt'} · received ${formatDateTime(g.received_at)}` : undefined} width={900}>
      {receipt.isLoading && <LoadingSkeleton />}
      {receipt.isError && <InlineError error={receipt.error} />}
      {g && (
        <div className="space-y-4">
          <div className="flex items-center gap-2"><StatusBadge status={g.status} />{g.is_emergency && <StatusBadge status="EMERGENCY" tone="amber" label="Emergency" />}{g.purchase_order && <Link to={`/buy/purchase-orders?po=${g.purchase_order.id}`} className="text-xs text-blue-600 hover:text-blue-700 hover:underline font-semibold">Open purchase order</Link>}<span className="ml-auto inline-flex gap-1">{g.status === 'POSTED' && canCorrect && <Button size="sm" onClick={() => setCorrecting(true)}>Correct</Button>}<PdfDownloadButton url={`/api/goods-receipts/${g.id}/pdf`} filename={g.doc_number} label="Download GRN" /><GrnExcelButton id={g.id} docNumber={g.doc_number} /></span></div>
          <DescriptionList items={[{ label: 'Supplier', value: g.supplier?.name ?? (g.supplier_id ?? '').slice(0, 8) }, { label: 'Store', value: g.store?.code ?? (g.store_id ?? '').slice(0, 8) }]} />
          <table className="ui-table">
            <thead><tr><th>Batch</th><th>Brand</th><th>Expiry</th><th>Batch status</th><th className="text-right">Ordered</th><th className="text-right">Delivered</th><th className="text-right">Accepted</th><th className="text-right">Rejected</th><th className="text-right">Unit cost</th><th className="text-right">Landed cost</th></tr></thead>
            <tbody>
              {g.lines.map((l) => (
                <tr key={l.id}>
                  <td className="tabular font-mono font-semibold">{l.batch_number}{l.batch && <Link to={`/inventory/batches?batch=${l.batch.id}`} className="ml-1.5 text-xs text-blue-600 hover:text-blue-700 hover:underline font-medium">open</Link>}</td>
                  <td>{l.brand_name || '—'}</td>
                  <td className="tabular">{formatDate(l.expiry_date)}</td>
                  <td>{l.batch ? <StatusBadge status={l.batch.status} /> : '—'}</td>
                  <td className="text-right"><QtyCell unit={l.purchase_order_line?.uom?.code} value={l.qty_ordered} /></td>
                  <td className="text-right"><QtyCell unit={l.uom?.code} value={l.qty_delivered} /></td>
                  <td className="text-right"><QtyCell unit={l.uom?.code} value={l.qty_accepted} /></td>
                  <td className="text-right"><QtyCell unit={l.uom?.code} value={l.qty_rejected} />{l.rejection_reason && <div className="text-xs text-slate-500">{l.rejection_reason}</div>}</td>
                  <td className="text-right">
                    <MoneyCell value={l.unit_cost} />
                    {tradeTermsLabel(l.trade_price, l.discount_pct) && <div className="text-xs text-slate-500 tabular">{tradeTermsLabel(l.trade_price, l.discount_pct)}</div>}
                  </td>
                  <td className="text-right"><MoneyCell value={l.batch?.landed_unit_cost ?? l.landed_unit_cost} /></td>
                </tr>
              ))}
            </tbody>
          </table>
          <CorrectReceiptModal receipt={g} open={correcting} onClose={() => setCorrecting(false)} />
        </div>
      )}
    </Drawer>
  )
}
