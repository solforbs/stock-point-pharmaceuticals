import { useCallback, useEffect, useRef, useState } from 'react'
import { getApiError } from '../../lib/apiError'
import { isUnreachableError } from '../../lib/offline/connectivity'

/**
 * Where a draft stands with the server:
 * - saved: everything typed is on the server.
 * - pending: edits are waiting for the next save.
 * - saving: a save is in flight.
 * - offline: the server could not be reached; edits are kept on this device and retried.
 * - error: the server refused the save; the next edit tries again.
 * - conflict: the draft was changed elsewhere since this form loaded it; nothing is overwritten
 *   until the person chooses between their version and the saved one.
 */
export type DraftStatus = 'saved' | 'pending' | 'saving' | 'offline' | 'error' | 'conflict'

/** A save refused because the server holds a newer revision than the one being edited. */
export class DraftConflictError extends Error {
  readonly currentRevision: number

  constructor(currentRevision: number) {
    super('This draft was changed in another window.')
    this.currentRevision = currentRevision
  }
}

type Journal<T> = { base: number; payload: T; at: number }

const journalKey = (storageKey: string) => `draft-journal:${storageKey}`

function readJournal<T>(storageKey: string): Journal<T> | null {
  try {
    const raw = window.localStorage.getItem(journalKey(storageKey))
    return raw ? (JSON.parse(raw) as Journal<T>) : null
  } catch {
    return null
  }
}

/** Storage can be full or disabled; the server copy then holds the last successful save. */
function writeJournal<T>(storageKey: string, base: number, payload: T) {
  try {
    window.localStorage.setItem(journalKey(storageKey), JSON.stringify({ base, payload, at: Date.now() } satisfies Journal<T>))
  } catch {
    /* not kept on this device */
  }
}

function clearJournal(storageKey: string) {
  try {
    window.localStorage.removeItem(journalKey(storageKey))
  } catch {
    /* nothing to clear */
  }
}

export interface UseDraftAutosaveOptions<T> {
  /** Identifies the draft on this device, e.g. "purchase-order:<id>". */
  storageKey: string
  /** The draft as the server holds it, and that copy's revision. */
  saved: T
  revision: number
  /** Writes the draft against the revision the edits were made on; resolves with the new revision. */
  save: (payload: T, baseRevision: number) => Promise<number>
  debounceMs?: number
}

/**
 * Autosave for a server-side draft. Every edit is written to this device at
 * once and sent to the server shortly after; saves run one at a time, in
 * order, and each carries the revision it was made against so a second window
 * cannot silently overwrite it. Closing the form sends whatever is unsaved.
 */
export function useDraftAutosave<T>({ storageKey, saved, revision, save, debounceMs = 800 }: UseDraftAutosaveOptions<T>) {
  // Read once, when the draft is first shown. A journal written against this
  // revision holds edits the server has not received yet; one written against an
  // older revision is superseded by the saved copy.
  const [initial] = useState(() => {
    const journal = readJournal<T>(storageKey)
    if (journal && journal.base === revision && JSON.stringify(journal.payload) !== JSON.stringify(saved)) {
      return { payload: journal.payload, restored: true }
    }
    if (journal) clearJournal(storageKey)
    return { payload: saved, restored: false }
  })

  const [value, setValueState] = useState<T>(initial.payload)
  const [revisionState, setRevisionState] = useState(revision)
  const [status, setStatusState] = useState<DraftStatus>(initial.restored ? 'pending' : 'saved')
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [savedAt, setSavedAt] = useState<Date | null>(null)

  const valueRef = useRef(initial.payload)
  const revisionRef = useRef(revision)
  const statusRef = useRef<DraftStatus>(initial.restored ? 'pending' : 'saved')
  const editRef = useRef(0)
  const savedEditRef = useRef(0)
  const conflictRevisionRef = useRef<number | null>(null)
  const attemptsRef = useRef(0)
  const timerRef = useRef<number | undefined>(undefined)
  const retryRef = useRef<number | undefined>(undefined)
  const runRef = useRef<Promise<void> | null>(null)
  const saveRef = useRef(save)
  const drainRef = useRef<() => Promise<void>>(async () => {})

  const setStatus = useCallback((next: DraftStatus) => {
    statusRef.current = next
    setStatusState(next)
  }, [])

  /** Sends edits until the server holds the latest one; a second call while one runs joins it. */
  const drain = useCallback((): Promise<void> => {
    if (runRef.current) return runRef.current

    const run = (async () => {
      while (editRef.current !== savedEditRef.current && statusRef.current !== 'conflict') {
        const edit = editRef.current
        const payload = valueRef.current
        setStatus('saving')
        try {
          const next = await saveRef.current(payload, revisionRef.current)
          revisionRef.current = next
          setRevisionState(next)
          savedEditRef.current = edit
          attemptsRef.current = 0
          setErrorMessage(null)
          setSavedAt(new Date())
          if (editRef.current === edit) {
            clearJournal(storageKey)
          } else {
            writeJournal(storageKey, next, valueRef.current)
          }
        } catch (error) {
          if (error instanceof DraftConflictError) {
            conflictRevisionRef.current = error.currentRevision
            setStatus('conflict')
            return
          }
          if (isUnreachableError(error)) {
            setStatus('offline')
            const delay = Math.min(30_000, 2_000 * 2 ** attemptsRef.current)
            attemptsRef.current += 1
            window.clearTimeout(retryRef.current)
            retryRef.current = window.setTimeout(() => void drainRef.current(), delay)
            return
          }
          setErrorMessage(getApiError(error).message)
          setStatus('error')
          return
        }
      }
      if (statusRef.current === 'saving') setStatus('saved')
    })().finally(() => {
      runRef.current = null
    })

    runRef.current = run
    return run
  }, [setStatus, storageKey])

  useEffect(() => {
    saveRef.current = save
    drainRef.current = drain
  })

  useEffect(() => {
    if (initial.restored) void drain()

    const onOnline = () => {
      if (statusRef.current === 'offline') void drain()
    }
    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      if (editRef.current !== savedEditRef.current) {
        event.preventDefault()
        event.returnValue = ''
      }
    }
    window.addEventListener('online', onOnline)
    window.addEventListener('beforeunload', onBeforeUnload)
    return () => {
      window.removeEventListener('online', onOnline)
      window.removeEventListener('beforeunload', onBeforeUnload)
      window.clearTimeout(timerRef.current)
      window.clearTimeout(retryRef.current)
      // Closing the form never drops an edit: whatever has not reached the server is sent now.
      if (editRef.current !== savedEditRef.current && statusRef.current !== 'conflict') void drain()
    }
    // Mount and unmount only; `drain` is stable.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  /** Applies an edit; `update` gets the latest value, so rapid edits never lose each other. */
  const setValue = useCallback(
    (update: T | ((previous: T) => T)) => {
      const next = typeof update === 'function' ? (update as (previous: T) => T)(valueRef.current) : update
      valueRef.current = next
      editRef.current += 1
      writeJournal(storageKey, revisionRef.current, next)
      setValueState(next)
      if (statusRef.current !== 'conflict') setStatus('pending')
      window.clearTimeout(timerRef.current)
      timerRef.current = window.setTimeout(() => void drain(), debounceMs)
    },
    [debounceMs, drain, setStatus, storageKey],
  )

  /**
   * Waits until every edit is on the server. False when that cannot happen now
   * (offline, refused, or in conflict); the status says why.
   */
  const flush = useCallback(async (): Promise<boolean> => {
    window.clearTimeout(timerRef.current)
    for (;;) {
      if (runRef.current) await runRef.current
      if (editRef.current === savedEditRef.current) return true
      if (statusRef.current === 'conflict') return false
      await drain()
      if (editRef.current !== savedEditRef.current) return false
    }
  }, [drain])

  /** The latest value and the revision it was saved at, for posting. */
  const snapshot = useCallback(() => ({ value: valueRef.current, revision: revisionRef.current }), [])

  /** The draft has been posted or discarded: nothing is left to save. */
  const finish = useCallback(() => {
    window.clearTimeout(timerRef.current)
    window.clearTimeout(retryRef.current)
    savedEditRef.current = editRef.current
    clearJournal(storageKey)
    setStatus('saved')
  }, [setStatus, storageKey])

  /** Replaces the form with the server's copy, discarding this window's unsaved edits. */
  const reload = useCallback(
    (payload: T, serverRevision: number) => {
      window.clearTimeout(timerRef.current)
      valueRef.current = payload
      revisionRef.current = serverRevision
      setValueState(payload)
      setRevisionState(serverRevision)
      savedEditRef.current = editRef.current
      clearJournal(storageKey)
      setErrorMessage(null)
      setStatus('saved')
    },
    [setStatus, storageKey],
  )

  /** Keeps this window's version: it is saved over the newer one. */
  const keepMine = useCallback(() => {
    if (conflictRevisionRef.current === null) return
    revisionRef.current = conflictRevisionRef.current
    conflictRevisionRef.current = null
    setRevisionState(revisionRef.current)
    setStatus('pending')
    void drain()
  }, [drain, setStatus])

  return {
    value,
    setValue,
    status,
    errorMessage,
    savedAt,
    revision: revisionState,
    restoredFromDevice: initial.restored,
    flush,
    snapshot,
    finish,
    reload,
    keepMine,
  }
}

/** Maps a save's HTTP failure to the hook's conflict signal; anything else passes through. */
export function asDraftConflict(error: unknown): unknown {
  const normalised = getApiError(error)
  if (normalised.code === 'DRAFT_CONFLICT') {
    return new DraftConflictError(Number(normalised.details.current_revision ?? 0))
  }
  return error
}
