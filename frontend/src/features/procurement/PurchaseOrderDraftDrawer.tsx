import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Drawer } from '../../components/ui/Drawer'
import { InlineError, LoadingSkeleton } from '../../components/ui/States'
import { apiDelete, apiGet, apiPost, apiPut } from '../../lib/api'
import { useSuppliers } from '../../lib/hooks'
import { toast } from '../../lib/toast'
import type { PurchaseOrder } from '../../lib/types'
import { DraftConflictBanner, DraftSaveStatus } from './DraftSaveStatus'
import { NewPurchaseOrderDrawer, type PoLine } from './NewPurchaseOrderDrawer'
import { asDraftConflict, useDraftAutosave } from './useDraftAutosave'

/** What the purchase order form holds while it is a draft. */
export interface PoDraftForm {
  supplier_id: string
  expected_date: string
  transport_cost: string
  lines: PoLine[]
}

type SavedLine = Partial<Omit<PoLine, 'product'>> & { product?: PoLine['product'] | null; product_id?: string | null }

/** The form as the server's draft holds it; a draft that has never been filled in reads as empty. */
export function readPoForm(order: PurchaseOrder): PoDraftForm {
  const payload = (order.draft_payload ?? {}) as { supplier_id?: string | null; expected_date?: string | null; transport_cost?: string | null; lines?: SavedLine[] }
  return {
    supplier_id: payload.supplier_id ?? order.supplier_id ?? '',
    expected_date: payload.expected_date ?? order.expected_date ?? '',
    transport_cost: payload.transport_cost ?? '',
    lines: (payload.lines ?? [])
      .filter((line): line is SavedLine & { product: PoLine['product'] } => !!line.product)
      .map((line, index) => ({
        key: line.key ?? `${line.product.id}-${index}`,
        product: line.product,
        uom_id: line.uom_id ?? '',
        qty_ordered: line.qty_ordered ?? '',
        unit_price: line.unit_price ?? '',
        trade_price: line.trade_price ?? '',
        discount_pct: line.discount_pct ?? '',
      })),
  }
}

/** The body an autosave sends: everything typed so far, partial numbers included. */
function poDraftBody(form: PoDraftForm, baseRevision: number) {
  return {
    base_revision: baseRevision,
    supplier_id: form.supplier_id || null,
    expected_date: form.expected_date || null,
    transport_cost: form.transport_cost || null,
    lines: form.lines.map((line) => ({
      key: line.key,
      product: line.product,
      product_id: line.product.id,
      uom_id: line.uom_id || null,
      qty_ordered: line.qty_ordered || null,
      unit_price: line.unit_price || null,
      trade_price: line.trade_price || null,
      discount_pct: line.discount_pct || null,
    })),
  }
}

/** The body that posts the draft: the same rules as creating an order, applied in full. */
function poPostBody(form: PoDraftForm, baseRevision: number) {
  return {
    base_revision: baseRevision,
    supplier_id: form.supplier_id,
    expected_date: form.expected_date || null,
    transport_cost: form.transport_cost || '0',
    lines: form.lines.map((line) => ({
      product_id: line.product.id,
      uom_id: line.uom_id,
      qty_ordered: line.qty_ordered,
      unit_price: line.unit_price,
      trade_price: line.trade_price || null,
      discount_pct: line.trade_price ? line.discount_pct || '0' : null,
    })),
  }
}

export interface PurchaseOrderDraftDrawerProps {
  id: string
  onClose: () => void
  onPosted: (order: PurchaseOrder) => void
}

/** A purchase order that is still being written. It is saved as it is typed, so closing the form loses nothing. */
export function PurchaseOrderDraftDrawer({ id, onClose, onPosted }: PurchaseOrderDraftDrawerProps) {
  const draft = useQuery({
    queryKey: ['purchase-orders', 'draft', id],
    queryFn: () => apiGet<PurchaseOrder>(`/api/purchase-orders/${id}`),
    staleTime: Infinity,
    refetchOnWindowFocus: false,
  })

  if (draft.isPending) {
    return (
      <Drawer open onClose={onClose} title="Opening draft…" width={920}>
        <LoadingSkeleton rows={4} />
      </Drawer>
    )
  }
  if (draft.isError || !draft.data.is_draft) {
    return (
      <Drawer open onClose={onClose} title="Purchase order draft" width={920}>
        <InlineError error={draft.error ?? new Error('This purchase order has already been posted, so it is no longer a draft.')} />
      </Drawer>
    )
  }
  return <PurchaseOrderDraftForm key={draft.data.id} draft={draft.data} onClose={onClose} onPosted={onPosted} />
}

function PurchaseOrderDraftForm({ draft, onClose, onPosted }: { draft: PurchaseOrder } & Omit<PurchaseOrderDraftDrawerProps, 'id'>) {
  const queryClient = useQueryClient()
  const suppliers = useSuppliers()

  const autosave = useDraftAutosave<PoDraftForm>({
    storageKey: `purchase-order:${draft.id}`,
    saved: readPoForm(draft),
    revision: draft.draft_revision ?? 0,
    save: async (form, baseRevision) => {
      try {
        const saved = await apiPut<PurchaseOrder>(`/api/purchase-orders/${draft.id}/draft`, poDraftBody(form, baseRevision))
        return saved.draft_revision ?? baseRevision + 1
      } catch (error) {
        throw asDraftConflict(error)
      }
    },
  })

  const reloadSaved = useMutation({
    mutationFn: () => apiGet<PurchaseOrder>(`/api/purchase-orders/${draft.id}`),
    onSuccess: (fresh) => autosave.reload(readPoForm(fresh), fresh.draft_revision ?? 0),
  })

  const post = useMutation({
    mutationFn: async () => {
      if (!(await autosave.flush())) {
        throw new Error('Not every change is saved yet. Resolve the save status above, then post again.')
      }
      const current = autosave.snapshot()
      return apiPost<PurchaseOrder>(`/api/purchase-orders/${draft.id}/post`, poPostBody(current.value, current.revision))
    },
    onSuccess: (order) => {
      autosave.finish()
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] })
      toast.success(`${order.doc_number} posted`, 'Approve it to send it to the supplier.')
      onPosted(order)
    },
  })

  const discard = useMutation({
    mutationFn: () => apiDelete(`/api/purchase-orders/${draft.id}/draft`),
    onSuccess: () => {
      autosave.finish()
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] })
      toast.success(`${draft.doc_number} discarded`)
      onClose()
    },
  })

  const form = autosave.value
  const setForm = (patch: Partial<PoDraftForm>) => autosave.setValue((current) => ({ ...current, ...patch }))
  const conflict = autosave.status === 'conflict'

  return (
    <NewPurchaseOrderDrawer
      open
      onClose={onClose}
      suppliers={suppliers.data?.data ?? []}
      supplierId={form.supplier_id}
      setSupplierId={(supplier_id) => setForm({ supplier_id })}
      expectedDate={form.expected_date}
      setExpectedDate={(expected_date) => setForm({ expected_date })}
      transportCost={form.transport_cost}
      setTransportCost={(transport_cost) => setForm({ transport_cost })}
      lines={form.lines}
      setLines={(lines) => setForm({ lines })}
      onSubmit={() => post.mutate()}
      isSubmitting={post.isPending}
      error={post.error ?? discard.error}
      title={`Purchase order ${draft.doc_number}`}
      subtitle="Draft: saved as you type. Post it once it is complete; then approve it to send it to the supplier."
      submitLabel="Post purchase order"
      status={<DraftSaveStatus status={autosave.status} savedAt={autosave.savedAt} errorMessage={autosave.errorMessage} restoredFromDevice={autosave.restoredFromDevice} />}
      notice={
        conflict ? (
          <DraftConflictBanner
            busy={reloadSaved.isPending}
            onLoadSaved={() => reloadSaved.mutate()}
            onKeepMine={() => autosave.keepMine()}
          />
        ) : null
      }
      onDiscard={() => {
        if (window.confirm(`Discard ${draft.doc_number}? Nothing has been posted from it, so it is removed for good.`)) discard.mutate()
      }}
    />
  )
}
