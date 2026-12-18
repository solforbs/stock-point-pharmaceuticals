import { AlertTriangle, CheckCircle2, CloudOff, Loader2 } from 'lucide-react'
import { Button } from '../../components/ui/primitives'
import type { DraftStatus } from './useDraftAutosave'

/** What the person needs to know about the draft's save state, in one line. */
export function DraftSaveStatus({
  status,
  savedAt,
  errorMessage,
  restoredFromDevice,
}: {
  status: DraftStatus
  savedAt: Date | null
  errorMessage: string | null
  restoredFromDevice: boolean
}) {
  const time = savedAt ? savedAt.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : null

  if (status === 'conflict') {
    return <span className="inline-flex items-center gap-1.5 text-amber-700"><AlertTriangle size={13} />Changed in another window</span>
  }
  if (status === 'offline') {
    return <span className="inline-flex items-center gap-1.5 text-amber-700"><CloudOff size={13} />Offline: kept on this device, saves when reconnected</span>
  }
  if (status === 'error') {
    return <span className="inline-flex items-center gap-1.5 text-rose-600"><AlertTriangle size={13} />Not saved: {errorMessage ?? 'the server refused the change'}</span>
  }
  if (status === 'saving') {
    return <span className="inline-flex items-center gap-1.5 text-slate-500"><Loader2 size={13} className="animate-spin" />Saving…</span>
  }
  if (status === 'pending') {
    return <span className="inline-flex items-center gap-1.5 text-slate-500">{restoredFromDevice ? 'Restored unsaved changes from this device · ' : ''}Unsaved changes</span>
  }
  return <span className="inline-flex items-center gap-1.5 text-emerald-700"><CheckCircle2 size={13} />{time ? `All changes saved at ${time}` : 'Draft saved'}</span>
}

/** Shown when a save conflicts: the person picks which version stands. */
export function DraftConflictBanner({ onKeepMine, onLoadSaved, busy }: { onKeepMine: () => void; onLoadSaved: () => void; busy: boolean }) {
  return (
    <div role="alert" className="flex flex-col sm:flex-row sm:items-center gap-3 p-3 rounded-xl border border-amber-300 bg-amber-50 text-sm text-amber-900">
      <div className="flex-1">
        <strong>This draft was changed in another window.</strong> Nothing has been overwritten. Choose which version to keep.
      </div>
      <div className="flex gap-2 shrink-0">
        <Button size="sm" variant="secondary" onClick={onLoadSaved} disabled={busy}>Load the saved version</Button>
        <Button size="sm" onClick={onKeepMine} disabled={busy}>Keep my version</Button>
      </div>
    </div>
  )
}
