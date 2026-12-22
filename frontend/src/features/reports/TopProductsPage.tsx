import { useMutation, useQuery } from '@tanstack/react-query'
import { Download, Package, Percent, TrendingUp, Wallet } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { BarChart, DonutChart } from '../../components/charts'
import { DataTable, type Column } from '../../components/ui/DataTable'
import { FilterBar, Page, PageHeader } from '../../components/ui/PageHeader'
import { StatCard } from '../../components/ui/StatCard'
import { EmptyState, ErrorState, LoadingSkeleton, NoAccess } from '../../components/ui/States'
import { Button, Field, Input, Select } from '../../components/ui/primitives'
import { api, apiGet, getApiError } from '../../lib/api'
import { addDaysIso, formatDate, todayIso } from '../../lib/format'
import { formatKes, formatPct } from '../../lib/money'
import { usePermission } from '../../lib/permissions'
import { toastApiError } from '../../lib/toast'
import type { ReportResult } from '../../lib/types'
import { formatCell } from './reportCells'

type Range = { from: string; to: string }
type Product = {
  rank: number; product_id: string; code: string; name: string; unit: string | null; category: string | null; abc_class: 'A' | 'B' | 'C'
  qty_sold: string; transactions: number; basket_pct: string | null
  net_sales: string; share_pct: string | null; cumulative_pct: string | null; previous_net_sales: string; change_pct: string | null
  trend: 'NEW' | 'RISING' | 'FALLING' | 'STEADY'
  gross_profit: string; margin_pct: string | null; profit_share_pct: string | null
  on_hand: string; sell_through_pct: string | null; days_of_stock: number | null
  retail_net: string; wholesale_net: string; dispensing_net: string
}
type Report = ReportResult & { previous_from: string; previous_to: string }
type Metric = 'net_sales' | 'gross_profit' | 'transactions'

const PRESETS = [7, 30, 90, 365]
const METRICS: { key: Metric; label: string }[] = [
  { key: 'net_sales', label: 'Net sales' },
  { key: 'gross_profit', label: 'Gross profit' },
  { key: 'transactions', label: 'Times sold' },
]
const LOW_STOCK_DAYS = 14

const num = (v: unknown) => {
  const n = Number(v ?? 0)
  return Number.isFinite(n) ? n : 0
}
const money = (v: unknown) => formatKes(num(v))
const pct = (part: number, whole: number) => (whole > 0 ? (part / whole) * 100 : 0)

/** Part 20 — best sellers in depth: share of sales, concentration, movement and stock cover. */
export default function TopProductsPage() {
  const canView = usePermission('report.view')
  const [draft, setDraft] = useState<Range>({ from: addDaysIso(-29), to: todayIso() })
  const [range, setRange] = useState<Range>(draft)
  const [limit, setLimit] = useState(10)
  const [metric, setMetric] = useState<Metric>('net_sales')
  const [search, setSearch] = useState('')
  const [abc, setAbc] = useState('')

  const query = useQuery({
    queryKey: ['reports', 'top-products', range],
    queryFn: () => apiGet<Report>('/api/reports/sales.top_products', range),
    enabled: canView,
    retry: (count, err) => getApiError(err).status !== 403 && count < 2,
    staleTime: 60_000,
  })

  const exportCsv = useMutation({
    mutationFn: async () => {
      const res = await api.get('/api/reports/sales.top_products', { params: { ...range, format: 'csv' }, responseType: 'blob' })
      const url = URL.createObjectURL(res.data as Blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `top-selling-products-${range.from}-${range.to}.csv`
      a.click()
      URL.revokeObjectURL(url)
    },
    onError: (e) => toastApiError(e, 'Export failed'),
  })

  if (!canView) return <NoAccess permission="report.view" />

  const report = query.data
  const rows = (report?.rows ?? []) as unknown as Product[]
  const totals = report?.totals ?? {}
  const netTotal = num(totals.net_sales)

  const ranked = [...rows].sort((a, b) => num(b[metric]) - num(a[metric]))
  const top = ranked.slice(0, limit)
  const metricFormat = (v: unknown) => (metric === 'transactions' ? num(v).toLocaleString('en-KE') : money(v))

  const slices = [
    ...rows.slice(0, 5).map((r) => ({ key: r.product_id, label: r.name, value: num(r.net_sales) })),
    ...(rows.length > 5 ? [{ key: 'others', label: `Other ${rows.length - 5} products`, value: rows.slice(5).reduce((s, r) => s + num(r.net_sales), 0), color: 'var(--viz-grid)' }] : []),
  ]

  const classes = (['A', 'B', 'C'] as const).map((c) => {
    const members = rows.filter((r) => r.abc_class === c)
    const net = members.reduce((s, r) => s + num(r.net_sales), 0)
    return { c, count: members.length, net, share: pct(net, netTotal) }
  })

  const movement = (r: Product) => num(r.net_sales) - num(r.previous_net_sales)
  const risers = rows.filter((r) => movement(r) > 0).sort((a, b) => movement(b) - movement(a)).slice(0, 5)
  const fallers = rows.filter((r) => movement(r) < 0).sort((a, b) => movement(a) - movement(b)).slice(0, 5)
  const lowStock = rows.filter((r) => r.abc_class === 'A' && r.days_of_stock !== null && r.days_of_stock <= LOW_STOCK_DAYS).sort((a, b) => num(a.days_of_stock) - num(b.days_of_stock))

  const needle = search.trim().toLowerCase()
  const filtered = rows.filter((r) => (!abc || r.abc_class === abc) && (!needle || `${r.code} ${r.name} ${r.category ?? ''}`.toLowerCase().includes(needle)))

  const change = totals.change_pct as string | null | undefined

  const columns: Column<Product>[] = [
    { key: 'rank', header: '#', render: (r) => <span className="tabular text-slate-500">{r.rank}</span>, sortValue: (r) => r.rank, align: 'right' },
    {
      key: 'name', header: 'Product', sortValue: (r) => r.name,
      render: (r) => (
        <div className="min-w-[180px]">
          <div className="font-medium text-slate-900">{r.name}</div>
          <div className="text-xs text-slate-500">{r.code} · {r.category ?? 'Uncategorised'}</div>
        </div>
      ),
    },
    { key: 'abc_class', header: 'ABC', sortValue: (r) => r.abc_class, align: 'center', render: (r) => <ClassTag value={r.abc_class} /> },
    { key: 'qty_sold', header: 'Qty sold', align: 'right', sortValue: (r) => num(r.qty_sold), render: (r) => <span className="whitespace-nowrap">{formatCell(r.qty_sold, { key: 'qty_sold', label: '', type: 'qty' })} <span className="text-xs text-slate-500">{r.unit}</span></span> },
    { key: 'net_sales', header: 'Net sales', align: 'right', sortValue: (r) => num(r.net_sales), render: (r) => <span className="tabular whitespace-nowrap">{money(r.net_sales)}</span> },
    {
      key: 'share_pct', header: 'Share of sales', sortValue: (r) => num(r.share_pct),
      render: (r) => (
        <div className="flex items-center gap-2 min-w-[120px]">
          <div className="h-1.5 flex-1 rounded-full bg-slate-100 overflow-hidden">
            <div className="h-full rounded-full bg-blue-600" style={{ width: `${Math.max(0, Math.min(100, pct(num(r.share_pct), num(rows[0]?.share_pct))))}%` }} />
          </div>
          <span className="tabular text-xs w-12 text-right">{formatPct(r.share_pct)}</span>
        </div>
      ),
    },
    { key: 'change_pct', header: 'Change', align: 'right', sortValue: (r) => (r.change_pct === null ? null : num(r.change_pct)), render: (r) => <Change trend={r.trend} value={r.change_pct} /> },
    { key: 'margin_pct', header: 'Margin', align: 'right', sortValue: (r) => num(r.margin_pct), render: (r) => <span className="tabular">{formatPct(r.margin_pct)}</span> },
    { key: 'sell_through_pct', header: 'Sell-through', align: 'right', sortValue: (r) => num(r.sell_through_pct), render: (r) => <span className="tabular">{formatPct(r.sell_through_pct)}</span> },
    { key: 'days_of_stock', header: 'Days of stock', align: 'right', sortValue: (r) => r.days_of_stock, render: (r) => <span className={`tabular ${r.days_of_stock !== null && r.days_of_stock <= LOW_STOCK_DAYS ? 'font-semibold text-rose-700' : ''}`}>{r.days_of_stock ?? '—'}</span> },
  ]

  const detail = (r: Product) => (
    <dl className="grid grid-cols-2 md:grid-cols-4 gap-3 px-6 py-3 text-xs">
      {[
        ['Gross profit', `${money(r.gross_profit)} (${formatPct(r.profit_share_pct)} of profit)`],
        ['Previous period', money(r.previous_net_sales)],
        ['Retail', money(r.retail_net)],
        ['Wholesale', money(r.wholesale_net)],
        ...(num(r.dispensing_net) > 0 ? [['Dispensing', money(r.dispensing_net)]] : []),
        ['Appears in', `${r.transactions} sales (${formatPct(r.basket_pct)})`],
        ['On hand now', `${num(r.on_hand).toLocaleString('en-KE')} ${r.unit ?? ''}`],
        ['Cumulative share', formatPct(r.cumulative_pct)],
      ].map(([label, value]) => (
        <div key={label}>
          <dt className="text-slate-500">{label}</dt>
          <dd className="font-medium text-slate-900 tabular">{value}</dd>
        </div>
      ))}
    </dl>
  )

  return (
    <Page>
      <PageHeader
        parent="Reports"
        title="Top selling products"
        subtitle="Posted sales for the active branch. Net sales exclude VAT. Stock figures are what is on hand now."
        actions={<Button onClick={() => exportCsv.mutate()} disabled={exportCsv.isPending || !rows.length}><Download size={14} /> Export CSV</Button>}
      />

      <FilterBar>
        <Field label="From"><Input type="date" value={draft.from} max={draft.to} onChange={(e) => setDraft({ ...draft, from: e.target.value })} /></Field>
        <Field label="To"><Input type="date" value={draft.to} min={draft.from} onChange={(e) => setDraft({ ...draft, to: e.target.value })} /></Field>
        <Button variant="primary" disabled={!draft.from || !draft.to || draft.from > draft.to} onClick={() => setRange(draft)}>Apply</Button>
        <div className="flex gap-1 pb-0.5">
          {PRESETS.map((days) => {
            const preset = { from: addDaysIso(-(days - 1)), to: todayIso() }
            const on = range.from === preset.from && range.to === preset.to
            return <Button key={days} size="sm" variant={on ? 'primary' : 'ghost'} onClick={() => { setDraft(preset); setRange(preset) }}>{days} days</Button>
          })}
        </div>
      </FilterBar>

      {query.isLoading ? (
        <LoadingSkeleton rows={8} />
      ) : query.isError ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : !rows.length ? (
        <EmptyState title="No product sales in this period" hint="Choose a longer date range." />
      ) : (
        <>
          <p className="text-xs text-slate-500">
            {formatDate(report!.from)} – {formatDate(report!.to)}, compared with {formatDate(report!.previous_from)} – {formatDate(report!.previous_to)}.
          </p>

          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard icon={Wallet} label="Net sales" value={money(netTotal)} hint={`${num(totals.sales_count).toLocaleString('en-KE')} sales`} trend={change == null ? undefined : { value: `${num(change) > 0 ? '+' : ''}${formatPct(change)}`, isPositive: num(change) >= 0 }} />
            <StatCard icon={Percent} label="Top 10 share" value={formatPct(pct(rows.slice(0, 10).reduce((s, r) => s + num(r.net_sales), 0), netTotal).toFixed(2))} hint="of net sales" />
            <StatCard icon={TrendingUp} label="Gross profit" value={money(totals.gross_profit)} hint={`${formatPct(totals.margin_pct as string | null)} margin`} />
            <StatCard icon={Package} label="Products sold" value={rows.length.toLocaleString('en-KE')} hint={`${num(totals.stopped_selling)} sold last period but not this one`} />
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <Card
              title={`Top ${top.length} products`}
              actions={
                <div className="flex gap-2">
                  <Select aria-label="Rank by" value={metric} onChange={(e) => setMetric(e.target.value as Metric)}>
                    {METRICS.map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
                  </Select>
                  <Select aria-label="How many" value={String(limit)} onChange={(e) => setLimit(Number(e.target.value))}>
                    {[5, 10, 20].map((n) => <option key={n} value={n}>Top {n}</option>)}
                  </Select>
                </div>
              }
            >
              <BarChart
                ariaLabel={`Top products by ${METRICS.find((m) => m.key === metric)!.label.toLowerCase()}`}
                tooltipFormat={metricFormat}
                labelWidth={220}
                data={top.map((r) => ({ key: r.product_id, label: r.name, value: num(r[metric]), detail: [{ label: 'Share of sales', value: formatPct(r.share_pct) }, { label: 'Margin', value: formatPct(r.margin_pct) }] }))}
              />
            </Card>

            <div className="space-y-4 min-w-0">
              <Card title="Selling percentage" subtitle="Share of net sales held by the five best sellers">
                <DonutChart ariaLabel="Share of net sales by product" data={slices} centerLabel="Net sales" />
              </Card>
              <Card title="Sales concentration (ABC)" subtitle="A: the first 80% of sales · B: the next 15% · C: the last 5%">
                <ul className="space-y-2">
                  {classes.map((k) => (
                    <li key={k.c} className="flex items-center gap-3 text-xs">
                      <ClassTag value={k.c} />
                      <span className="w-24 text-slate-600">{k.count} product{k.count === 1 ? '' : 's'}</span>
                      <div className="h-2 flex-1 rounded-full bg-slate-100 overflow-hidden"><div className="h-full rounded-full bg-blue-600" style={{ width: `${Math.max(0, k.share)}%` }} /></div>
                      <span className="w-28 text-right tabular">{money(k.net)}</span>
                      <span className="w-12 text-right tabular text-slate-500">{k.share.toFixed(1)}%</span>
                    </li>
                  ))}
                </ul>
              </Card>
            </div>
          </div>

          <div className="grid gap-4 lg:grid-cols-3">
            <Card title="Biggest gains" subtitle="Against the previous period">
              <ProductList items={risers} empty="Nothing sold more than before." value={(r) => `+${money(movement(r))}`} note={(r) => (r.change_pct === null ? 'New' : `+${formatPct(r.change_pct)}`)} />
            </Card>
            <Card title="Biggest drops" subtitle="Among products still selling">
              <ProductList items={fallers} empty="Nothing sold less than before." value={(r) => `−${money(-movement(r))}`} note={(r) => formatPct(r.change_pct)} />
            </Card>
            <Card title="Restock soon" subtitle={`Class A with ${LOW_STOCK_DAYS} days of stock or less`}>
              <ProductList items={lowStock.slice(0, 5)} empty="Every class A product has enough cover." value={(r) => `${r.days_of_stock} days`} note={(r) => `${num(r.on_hand).toLocaleString('en-KE')} ${r.unit ?? ''}`} />
            </Card>
          </div>

          <Card
            title="All products sold"
            subtitle="Expand a row for the retail and wholesale split"
            actions={
              <div className="flex gap-2">
                <Input aria-label="Search products" placeholder="Search name, code or category" value={search} onChange={(e) => setSearch(e.target.value)} />
                <Select aria-label="ABC class" value={abc} onChange={(e) => setAbc(e.target.value)}>
                  <option value="">All classes</option>
                  <option value="A">Class A</option>
                  <option value="B">Class B</option>
                  <option value="C">Class C</option>
                </Select>
              </div>
            }
          >
            <DataTable columns={columns} rows={filtered} rowKey={(r) => r.product_id} renderExpanded={detail} emptyTitle="No matching products" maxHeight="560px" />
          </Card>
        </>
      )}
    </Page>
  )
}

function Card({ title, subtitle, actions, children }: { title: string; subtitle?: string; actions?: ReactNode; children: ReactNode }) {
  return (
    <section className="ui-card min-w-0">
      <header className="flex flex-wrap items-start justify-between gap-3 px-4 pt-3 pb-2">
        <div className="min-w-0">
          <h2 className="text-sm font-semibold text-slate-900">{title}</h2>
          {subtitle && <div className="text-xs text-slate-500 mt-0.5">{subtitle}</div>}
        </div>
        {actions}
      </header>
      <div className="px-4 pb-4">{children}</div>
    </section>
  )
}

function ClassTag({ value }: { value: 'A' | 'B' | 'C' }) {
  const tone = { A: 'bg-emerald-50 text-emerald-800 border-emerald-200', B: 'bg-amber-50 text-amber-800 border-amber-200', C: 'bg-slate-50 text-slate-600 border-slate-200' }[value]
  return <span className={`inline-flex items-center justify-center w-6 h-5 rounded border text-xs font-semibold ${tone}`}>{value}</span>
}

function Change({ trend, value }: { trend: Product['trend']; value: string | null }) {
  if (trend === 'NEW' || value === null) return <span className="text-xs text-blue-700 font-medium">New</span>
  const tone = trend === 'RISING' ? 'text-emerald-700' : trend === 'FALLING' ? 'text-rose-700' : 'text-slate-500'
  return <span className={`tabular ${tone}`}>{num(value) > 0 ? '+' : ''}{formatPct(value)}</span>
}

function ProductList({ items, empty, value, note }: { items: Product[]; empty: string; value: (r: Product) => string; note: (r: Product) => string }) {
  if (!items.length) return <p className="text-xs text-slate-500">{empty}</p>
  return (
    <ul className="divide-y divide-slate-100">
      {items.map((r) => (
        <li key={r.product_id} className="flex items-center justify-between gap-3 py-1.5 text-xs">
          <span className="truncate text-slate-700" title={r.name}>{r.name}</span>
          <span className="shrink-0 text-right">
            <span className="block font-semibold tabular">{value(r)}</span>
            <span className="block text-slate-500 tabular">{note(r)}</span>
          </span>
        </li>
      ))}
    </ul>
  )
}
