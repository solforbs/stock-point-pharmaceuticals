import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { PdfDownloadButton } from '../../components/PdfDownloadButton'
import { PoExcelButton } from './PoExcelButton'
import { DataTable, type Column } from '../../components/ui/DataTable'
import { FilterBar, Page, PageHeader } from '../../components/ui/PageHeader'
import { Pagination } from '../../components/ui/Pagination'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { Field, PrimaryAction, Select } from '../../components/ui/primitives'
import { apiGet, apiPost } from '../../lib/api'
import { formatDate, formatDateTime } from '../../lib/format'
import { usePermission } from '../../lib/permissions'
import type { Paginated, PurchaseOrder } from '../../lib/types'
import { ImportPurchaseOrdersButton } from './PurchaseOrderImport'
import { PurchaseOrderDraftDrawer } from './PurchaseOrderDraftDrawer'
import { PurchaseOrderDrawer } from './PurchaseOrderDrawer'

const STATUSES = ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'SENT', 'PARTIALLY_RECEIVED', 'RECEIVED', 'CLOSED', 'CANCELLED']

export default function PurchaseOrdersPage() {
  const [params, setParams] = useSearchParams()
  const queryClient = useQueryClient()
  const canCreate = usePermission('po.create')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  // The draft open in the form. New drafts are opened straight away, so no work is ever held only in the window.
  const [draftId, setDraftId] = useState<string | null>(null)
  const selectedId = params.get('po')

  const list = useQuery({
    queryKey: ['purchase-orders', 'list', status, page],
    queryFn: () => apiGet<Paginated<PurchaseOrder>>('/api/purchase-orders', { status, page, per_page: 50 }),
    placeholderData: (prev) => prev,
  })

  /** Opens a new draft with the next document number. Nothing typed is ever lost: it is saved as it goes. */
  const startDraft = useMutation({
    meta: { silent: true },
    mutationFn: (supplierId: string | null) => apiPost<PurchaseOrder>('/api/purchase-orders/drafts', { supplier_id: supplierId }),
    onSuccess: (po) => {
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] })
      setDraftId(po.id)
    },
  })

  // A link from a supplier's page opens a draft already addressed to that supplier.
  const openedFromSupplier = useRef(false)
  useEffect(() => {
    const supplier = params.get('supplier')
    if (!supplier || openedFromSupplier.current) return
    openedFromSupplier.current = true
    startDraft.mutate(supplier)
    setParams({})
    // Runs once for the link that opened the page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const columns: Column<PurchaseOrder>[] = [
    {
      key: 'doc',
      header: 'Document',
      render: (po) => (
        <span className="inline-flex items-center gap-2">
          <span className="font-semibold tabular text-blue-600 font-mono">{po.doc_number}</span>
          {po.is_draft && <StatusBadge status="DRAFT" tone="amber" label="Draft" />}
        </span>
      ),
      sortValue: (po) => po.doc_number,
    },
    { key: 'supplier', header: 'Supplier', render: (po) => po.supplier?.name ?? '—', sortValue: (po) => po.supplier?.name ?? '' },
    { key: 'status', header: 'Status', render: (po) => (po.is_draft ? <span className="text-xs text-slate-500">Not posted yet</span> : <StatusBadge status={po.status} />) },
    {
      key: 'lines',
      header: 'Lines',
      align: 'right',
      render: (po) => <span className="tabular">{po.is_draft ? ((po.draft_payload?.lines as unknown[] | undefined)?.length ?? 0) : (po.lines_count ?? '—')}</span>,
    },
    { key: 'expected', header: 'Expected', render: (po) => formatDate(po.expected_date), sortValue: (po) => po.expected_date ?? '' },
    { key: 'created', header: 'Created', render: (po) => formatDateTime(po.created_at), sortValue: (po) => po.created_at ?? '' },
    {
      key: 'actions',
      header: 'Download',
      align: 'right',
      render: (po) =>
        po.is_draft ? null : (
          <span className="inline-flex gap-1 whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
            <PdfDownloadButton url={`/api/purchase-orders/${po.id}/pdf`} filename={po.doc_number} label="PDF" />
            <PoExcelButton id={po.id} docNumber={po.doc_number} />
          </span>
        ),
    },
  ]

  return (
    <Page>
      <PageHeader
        parent="Procurement"
        title="Purchase Orders"
        subtitle="DRAFT → APPROVED → SENT. Goods receipting completes procurement."
        actions={
          canCreate ? (
            <div id="tour-po-new" className="flex items-center gap-2">
              <ImportPurchaseOrdersButton />
              <PrimaryAction onClick={() => startDraft.mutate(null)} disabled={startDraft.isPending}>
                New Purchase Order
              </PrimaryAction>
            </div>
          ) : null
        }
      />
      <FilterBar>
        <div id="tour-po-status" className="w-full sm:w-60">
          <Field label="Status">
            <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
              <option value="">All</option>
              {STATUSES.map((s) => (
                <option key={s} value={s}>{s}</option>
              ))}
            </Select>
          </Field>
        </div>
      </FilterBar>
      <div id="tour-po-table" className="ui-card">
        <DataTable
          columns={columns}
          rows={list.data?.data}
          rowKey={(po) => po.id}
          isLoading={list.isLoading}
          error={list.error}
          onRetry={() => list.refetch()}
          onRowClick={(po) => (po.is_draft ? setDraftId(po.id) : setParams({ po: po.id }))}
          selectedKey={draftId ?? selectedId}
          emptyTitle="No purchase orders match"
        />
        <Pagination page={list.data} onPage={setPage} />
      </div>

      {draftId && (
        <PurchaseOrderDraftDrawer
          id={draftId}
          onClose={() => {
            setDraftId(null)
            queryClient.invalidateQueries({ queryKey: ['purchase-orders'] })
          }}
          onPosted={(po) => {
            setDraftId(null)
            setParams({ po: po.id })
          }}
        />
      )}

      <PurchaseOrderDrawer id={selectedId} onClose={() => setParams({})} />
    </Page>
  )
}
