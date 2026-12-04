import { TrendingUp } from 'lucide-react'
import { useState } from 'react'
import { Area, AreaChart, Bar, BarChart, ResponsiveContainer, Tooltip, XAxis } from 'recharts'
import { formatKes } from '../../../lib/money'
import type { DashboardSummary, Sale, SaleMode } from '../../../lib/types'

export interface HeroSalesChartCardProps {
  salesToday?: DashboardSummary['sales_today']
  sales7d?: DashboardSummary['sales_7d']
  salesList: Sale[]
}

const CHANNEL_CONFIG: Record<SaleMode, { label: string; color: string; border: string; bg: string }> = {
  WHOLESALE: { label: 'Wholesale B2B', color: '#2563eb', border: 'border-blue-600', bg: 'bg-blue-600' },
  RETAIL: { label: 'Retail Walk-in', color: '#059669', border: 'border-emerald-600', bg: 'bg-emerald-600' },
  DISPENSING: { label: 'Prescriptions', color: '#7c3aed', border: 'border-purple-600', bg: 'bg-purple-600' },
}

/**
 * The cumulative revenue curve, from the server's hourly totals so it always
 * ends at the day's full takings (a list of sales is only one page of them).
 * Falls back to the loaded sales when the summary has no hourly figures.
 */
function buildCumulativeSalesPoints(byHour: { hour: number; total: string }[] | undefined, sales: Sale[]): { time: string; amount: number }[] {
  const hourly = byHour ?? Object.values(
    sales.filter((s) => s.posted_at ?? s.created_at).reduce<Record<number, { hour: number; total: string }>>((acc, s) => {
      const hour = new Date(s.posted_at ?? s.created_at!).getHours()
      acc[hour] = { hour, total: String(Number(acc[hour]?.total ?? 0) + Number(s.grand_total ?? 0)) }
      return acc
    }, {}),
  ).sort((a, b) => a.hour - b.hour)
  if (!hourly.length) return []

  const label = (hour: number) => `${String(hour).padStart(2, '0')}:00`
  let running = 0
  // Each point is the running total at the end of its hour (24:00 for the last).
  const points = [{ time: label(hourly[0].hour), amount: 0 }]
  for (const h of hourly) {
    running += Number(h.total)
    points.push({ time: label(h.hour + 1), amount: Math.round(running * 100) / 100 })
  }
  return points
}

const dayLabel = (iso: string) => new Date(`${iso}T00:00:00`).toLocaleDateString('en-KE', { weekday: 'short', day: 'numeric' })

export function HeroSalesChartCard({ salesToday, sales7d, salesList }: HeroSalesChartCardProps) {
  const [period, setPeriod] = useState<'week' | 'today'>('week')
  const week = period === 'week' && !!sales7d
  const view = week ? sales7d : salesToday
  const chartData = buildCumulativeSalesPoints(salesToday?.by_hour, salesList)
  const dailyData = (sales7d?.by_day ?? []).map((d) => ({ day: dayLabel(d.date), amount: Number(d.total), count: d.count }))
  const totalNumber = Number(view?.total ?? 0)
  const hasSales = totalNumber > 0 && (week ? dailyData.length > 0 : chartData.length > 0)
  const voided = week ? sales7d?.voided : salesToday?.voided_today
  const periodWord = week ? 'in the last 7 days' : 'today'
  const channels: SaleMode[] = ['WHOLESALE', 'RETAIL', 'DISPENSING']

  return (
    <section className="bg-white rounded-xl p-5 sm:p-6 border border-slate-200 shadow-xs flex flex-col justify-between">
      <div>
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 pb-2">
          <div>
            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">
              Total Revenue {week ? '· Last 7 Days' : 'Today'}
            </span>
            <div className="flex items-baseline gap-2.5 mt-1">
              <span className="text-2xl sm:text-3xl font-bold tabular tracking-tight text-slate-900">
                {formatKes(view?.total ?? '0')}
              </span>
              <span className="text-xs text-slate-500 font-normal tabular">
                {view?.count ?? salesList.length} transaction{(view?.count ?? salesList.length) === 1 ? '' : 's'} posted
              </span>
            </div>
          </div>
          <div className="flex flex-col items-start sm:items-end gap-2">
            {sales7d && (
              <div className="inline-flex rounded-lg border border-slate-200 p-0.5 text-xs font-semibold" role="tablist" aria-label="Period">
                {(['week', 'today'] as const).map((p) => (
                  <button key={p} type="button" role="tab" aria-selected={period === p} onClick={() => setPeriod(p)} className={`px-2.5 py-1 rounded-md ${period === p ? 'bg-blue-600 text-white' : 'text-slate-600 hover:bg-slate-50'}`}>
                    {p === 'week' ? 'Last 7 days' : 'Today'}
                  </button>
                ))}
              </div>
            )}
            {voided ? (
              <div className="text-xs font-medium text-rose-700 bg-rose-50 border border-rose-200/70 px-2.5 py-1 rounded-md w-fit">
                {voided} sale{voided === 1 ? '' : 's'} voided {periodWord}
              </div>
            ) : null}
          </div>
        </div>

        {hasSales ? (
          <div className="h-52 sm:h-56 w-full my-2">
            <ResponsiveContainer width="100%" height="100%">
              {week ? (
                <BarChart data={dailyData} margin={{ top: 10, right: 10, left: 10, bottom: 0 }}>
                  <XAxis dataKey="day" stroke="#94a3b8" fontSize={11} tickLine={false} axisLine={false} />
                  <Tooltip
                    formatter={(val: any, _n: any, item: any) => [`${formatKes(String(val ?? 0))} · ${item?.payload?.count ?? 0} sales`, 'Revenue']}
                    contentStyle={{ backgroundColor: '#ffffff', borderRadius: '8px', border: '1px solid #e2e8f0', boxShadow: '0 4px 12px rgba(0,0,0,0.06)', fontSize: '12px', fontWeight: 600 }}
                  />
                  <Bar dataKey="amount" fill="#2563eb" radius={[4, 4, 0, 0]} />
                </BarChart>
              ) : (
              <AreaChart data={chartData} margin={{ top: 10, right: 10, left: 10, bottom: 0 }}>
                <defs>
                  <linearGradient id="salesGrad" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="5%" stopColor="#2563eb" stopOpacity={0.15} />
                    <stop offset="95%" stopColor="#2563eb" stopOpacity={0} />
                  </linearGradient>
                </defs>
                <XAxis dataKey="time" stroke="#94a3b8" fontSize={11} tickLine={false} axisLine={false} />
                <Tooltip
                  formatter={(val: any) => [formatKes(String(val ?? 0)), 'Cumulative Revenue']}
                  contentStyle={{
                    backgroundColor: '#ffffff',
                    borderRadius: '8px',
                    border: '1px solid #e2e8f0',
                    boxShadow: '0 4px 12px rgba(0,0,0,0.06)',
                    fontSize: '12px',
                    fontWeight: 600,
                  }}
                />
                <Area type="monotone" dataKey="amount" stroke="#2563eb" strokeWidth={2.5} fillOpacity={1} fill="url(#salesGrad)" />
              </AreaChart>
              )}
            </ResponsiveContainer>
          </div>
        ) : (
          <div className="h-52 sm:h-56 w-full my-2 flex flex-col items-center justify-center rounded-lg bg-slate-50 border border-slate-100 p-6 text-center">
            <div className="w-9 h-9 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center mb-2">
              <TrendingUp size={16} />
            </div>
            <span className="text-sm font-semibold text-slate-700">No Sales Posted {week ? 'In The Last 7 Days' : 'Today'}</span>
            <p className="text-xs text-slate-500 mt-0.5 max-w-sm">
              Real-time revenue curve will plot automatically as transactions are posted at counter desks and wholesale.
            </p>
          </div>
        )}
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-4 mt-2 border-t border-slate-100">
        {channels.map((mode) => {
          const cfg = CHANNEL_CONFIG[mode]
          const data = view?.by_mode?.[mode]
          const total = data?.total ?? '0'
          const count = data?.count ?? 0

          return (
            <div
              key={mode}
              className="p-3 rounded-lg bg-slate-50 border border-slate-200/60 flex flex-col justify-between"
            >
              <div className="flex items-center justify-between text-xs text-slate-500 mb-1">
                <span className="flex items-center gap-1.5 font-medium">
                  <span className={`w-1.5 h-1.5 rounded-full ${cfg.bg}`} />
                  {cfg.label}
                </span>
                <span className="tabular text-slate-400">{count} sales</span>
              </div>
              <div className="text-base font-bold text-slate-900 tabular tracking-tight">
                {formatKes(total)}
              </div>
            </div>
          )
        })}
      </div>
    </section>
  )
}
