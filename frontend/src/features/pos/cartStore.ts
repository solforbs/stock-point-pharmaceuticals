import { create } from 'zustand'
import { newIdempotencyKey } from '../../lib/api'
import type { NormalisedApiError } from '../../lib/apiError'
import { dAdd, dIsPos, dMul, dMulInt, isValidDecimal } from '../../lib/decimal'
import type { Customer, Product, ProductUom, Quote, QuoteLine, Sale, SaleMode, TenderLine } from '../../lib/types'
import { defaultSalesUom } from '../../components/ProductSearch'
import { useSessionMode } from '../../lib/sessionMode'

/**
 * Part 16.3 — the POS state model. Optimistic for display only (line added,
 * quantity changed, cached price shown); never optimistic for money that
 * posts. The server quote replaces every estimate before payment opens.
 */
export type CartLine = {
  lineRef: string
  productId: string
  productCode: string
  productName: string
  strength: string | null
  isDiscrete: boolean
  baseUomCode: string
  uoms: ProductUom[]
  uomId: string
  uomCode: string
  factorToBase: number
  qty: string
  qtyBase: string
  estimateUnitPrice: string | null
  localEstimate: string
  quoted?: QuoteLine
  requestedDiscountPct?: string
  discountReason?: string
  /**
   * The unit price agreed at the till for this sale only (per the line's
   * unit, before VAT). The server sells at it when it is above the landing
   * price and ignores it otherwise; the catalog price never changes.
   */
  sellingPrice?: string
}

/** What the add-to-cart dialog settled on. */
export type AddProductOptions = { qty?: string; sellingPrice?: string | null }

export type CartStatus = 'BUILDING' | 'AWAITING_APPROVAL' | 'PAYING' | 'POSTING' | 'POSTED'

export type PriceChange = {
  old_total: string
  new_total: string
  changed_lines: { line_ref: string; field: string; old: string; new: string | null }[]
  new_quote: Quote
}

export type HeldCart = {
  id: string
  name: string
  heldAt: string
  saleMode: SaleMode
  customer: Customer | null
  headerDiscount: string
  headerDiscountReason: string
  lines: CartLine[]
}

export type ModeSwitchNote = { from: SaleMode; to: SaleMode; beforeTotal: string | null }

/** Who the sale is to: the till works out the final price for that kind of buyer. */
export type BuyerType = 'WALK_IN' | 'CHEMIST' | 'CLINIC' | 'HOSPITAL' | 'GOVERNMENT' | 'NGO'
export const BUYER_TYPES: { value: BuyerType; label: string }[] = [
  { value: 'WALK_IN', label: 'Walk-in' },
  { value: 'CHEMIST', label: 'Chemist' },
  { value: 'CLINIC', label: 'Clinic' },
  { value: 'HOSPITAL', label: 'Hospital' },
  { value: 'GOVERNMENT', label: 'Government' },
  { value: 'NGO', label: 'NGO' },
]
export const buyerLabel = (t: BuyerType) => BUYER_TYPES.find((b) => b.value === t)?.label ?? t

/** A chosen customer's type sets the buyer; anything else counts as walk-in. */
function buyerTypeFor(customer: Customer | null): BuyerType {
  switch (customer?.customer_type) {
    case 'RETAIL_PHARMACY': return 'CHEMIST'
    case 'CLINIC': return 'CLINIC'
    case 'HOSPITAL': return 'HOSPITAL'
    case 'GOVERNMENT': return 'GOVERNMENT'
    case 'NGO': return 'NGO'
    default: return 'WALK_IN'
  }
}

type CartState = {
  saleMode: SaleMode
  storeId: string | null
  terminalId: string
  customer: Customer | null
  buyerType: BuyerType
  lines: CartLine[]
  headerDiscount: string
  headerDiscountReason: string
  quote: Quote | null
  quoteSignature: string | null
  quoteError: NormalisedApiError | null
  quoteErrorSignature: string | null
  quoteExpired: boolean
  payments: TenderLine[]
  status: CartStatus
  selectedLineRef: string | null
  checkoutKey: string | null
  checkoutError: NormalisedApiError | null
  priceChange: PriceChange | null
  approvalLines: string[]
  postedSale: Sale | null
  /** The posted sale went to the outbox, not the server (Part 16.7). */
  postedOffline: boolean
  /**
   * The key of an online checkout that got no answer, and the cart it was
   * for. It may have posted, so an offline sale of that same cart reuses the
   * key and the server links the two instead of posting twice.
   */
  unconfirmed: { key: string; signature: string } | null
  postedPayments: TenderLine[]
  cashTendered: string
  /** YYYY-MM-DD the sale really happened; '' means today. Needs sale.backdate. */
  saleDate: string
  backdateReason: string
  heldCarts: HeldCart[]
  modeSwitchNote: ModeSwitchNote | null
  lineCounter: number

  setSaleMode: (mode: SaleMode) => void
  setStore: (storeId: string) => void
  setTerminal: (terminalId: string) => void
  setCustomer: (customer: Customer | null) => void
  setBuyerType: (buyerType: BuyerType) => void
  addProduct: (product: Product, uomId?: string, options?: AddProductOptions) => string | null
  setQty: (lineRef: string, qty: string) => void
  setUom: (lineRef: string, uomId: string) => void
  setLineDiscount: (lineRef: string, pct: string, reason: string) => void
  setSellingPrice: (lineRef: string, price: string | null) => void
  removeLine: (lineRef: string) => void
  selectLine: (lineRef: string | null) => void
  setHeaderDiscount: (amount: string, reason: string) => void
  setQuote: (quote: Quote, signature: string) => void
  setQuoteError: (error: NormalisedApiError, signature: string) => void
  clearQuoteError: () => void
  clearQuote: () => void
  expireQuote: () => void
  setPayments: (payments: TenderLine[]) => void
  setCashTendered: (value: string) => void
  setSaleDate: (saleDate: string) => void
  setBackdateReason: (reason: string) => void
  setStatus: (status: CartStatus) => void
  setCheckoutError: (error: NormalisedApiError | null) => void
  setPriceChange: (change: PriceChange | null) => void
  acceptPriceChange: () => void
  setApprovalLines: (lines: string[]) => void
  setPostedSale: (sale: Sale, offline?: boolean) => void
  setUnconfirmed: (unconfirmed: { key: string; signature: string } | null) => void
  hold: (name: string) => void
  resume: (id: string) => void
  discardHeld: (id: string) => void
  dismissModeSwitchNote: () => void
  reset: () => void
}

const HELD_KEY = 'pos-held-carts'
const TERMINAL_KEY = 'pos-terminal-id'
const STORE_KEY = 'pos-store-id'

function readHeld(): HeldCart[] {
  try {
    const raw = localStorage.getItem(HELD_KEY)
    return raw ? (JSON.parse(raw) as HeldCart[]) : []
  } catch {
    return []
  }
}

function persistHeld(carts: HeldCart[]) {
  try {
    localStorage.setItem(HELD_KEY, JSON.stringify(carts))
  } catch {
    // per-terminal convenience only
  }
}

function readStore(): string | null {
  try {
    return localStorage.getItem(STORE_KEY)
  } catch {
    return null
  }
}

function readTerminal(): string {
  try {
    return localStorage.getItem(TERMINAL_KEY) || 'T-01'
  } catch {
    return 'T-01'
  }
}

function estimate(qty: string, unitPrice: string | null): string {
  if (!unitPrice || !isValidDecimal(qty)) return '0.0000'
  return dMul(qty, unitPrice)
}

function recompute(line: CartLine): CartLine {
  const qtyBase = isValidDecimal(line.qty) ? dMulInt(line.qty, line.factorToBase) : '0.0000'
  return { ...line, qtyBase, localEstimate: estimate(line.qty, line.estimateUnitPrice) }
}

/** The cart facts a quote depends on; a quote is fresh only while this matches. */
export function cartSignature(s: Pick<CartState, 'saleMode' | 'storeId' | 'customer' | 'buyerType' | 'headerDiscount' | 'headerDiscountReason' | 'lines'>): string {
  return JSON.stringify({
    m: s.saleMode,
    b: s.buyerType,
    st: s.storeId,
    c: s.customer?.id ?? null,
    hd: s.headerDiscount,
    hr: s.headerDiscountReason,
    l: s.lines.map((l) => [l.lineRef, l.productId, l.uomId, l.qty, l.requestedDiscountPct ?? '', l.discountReason ?? '', l.sellingPrice ?? '']),
  })
}

export function quotePayload(s: Pick<CartState, 'saleMode' | 'storeId' | 'customer' | 'buyerType' | 'headerDiscount' | 'headerDiscountReason' | 'lines'>) {
  return {
    sale_mode: s.saleMode,
    store_id: s.storeId,
    customer_id: s.customer?.id ?? null,
    buyer_type: s.buyerType,
    header_discount: s.headerDiscount && isValidDecimal(s.headerDiscount) && Number(s.headerDiscount) > 0 ? s.headerDiscount : null,
    header_discount_reason: s.headerDiscountReason || null,
    lines: s.lines.map((l) => ({
      line_ref: l.lineRef,
      product_id: l.productId,
      uom_id: l.uomId,
      quantity: l.qty,
      requested_discount_pct: l.requestedDiscountPct && Number(l.requestedDiscountPct) > 0 ? l.requestedDiscountPct : null,
      requested_discount_reason: l.discountReason || null,
      selling_price: l.sellingPrice && isValidDecimal(l.sellingPrice) && dIsPos(l.sellingPrice) ? l.sellingPrice : null,
    })),
  }
}

const emptyCart = {
  customer: null,
  buyerType: 'WALK_IN' as BuyerType,
  lines: [] as CartLine[],
  headerDiscount: '',
  headerDiscountReason: '',
  quote: null,
  quoteSignature: null,
  quoteError: null,
  quoteErrorSignature: null,
  quoteExpired: false,
  payments: [] as TenderLine[],
  status: 'BUILDING' as CartStatus,
  selectedLineRef: null,
  checkoutKey: null,
  checkoutError: null,
  priceChange: null,
  approvalLines: [] as string[],
  postedSale: null,
  postedOffline: false,
  unconfirmed: null,
  postedPayments: [] as TenderLine[],
  cashTendered: '',
  saleDate: '',
  backdateReason: '',
  modeSwitchNote: null,
}

export const useCartStore = create<CartState>((set, get) => ({
  // The mode chosen after sign-in carries the whole session.
  saleMode: useSessionMode.getState().mode ?? 'RETAIL',
  // Remembered so a till reloaded during an outage still knows its store.
  storeId: readStore(),
  terminalId: readTerminal(),
  heldCarts: readHeld(),
  lineCounter: 0,
  ...emptyCart,

  setSaleMode: (mode) =>
    set((s) => {
      if (s.saleMode === mode) return {}
      const note: ModeSwitchNote | null = s.lines.length > 0 ? { from: s.saleMode, to: mode, beforeTotal: s.quote?.totals.grand_total ?? null } : null
      return { saleMode: mode, modeSwitchNote: note, checkoutError: null, status: s.status === 'POSTED' ? s.status : 'BUILDING' }
    }),
  setStore: (storeId) => {
    try {
      localStorage.setItem(STORE_KEY, storeId)
    } catch {
      // per-terminal convenience only
    }
    set({ storeId })
  },
  setTerminal: (terminalId) => {
    try {
      localStorage.setItem(TERMINAL_KEY, terminalId)
    } catch {
      // ignore
    }
    set({ terminalId })
  },
  setCustomer: (customer) => set({ customer, buyerType: buyerTypeFor(customer), checkoutError: null }),
  setBuyerType: (buyerType) => set({ buyerType, checkoutError: null }),

  addProduct: (product, uomId, options) => {
    const uoms = (product.uoms ?? []).filter((u) => u.is_sales || u.is_base)
    const chosen = (uomId ? uoms.find((u) => u.uom_id === uomId) : undefined) ?? defaultSalesUom(product)
    if (!chosen) return null
    const state = get()
    const addQty = options?.qty && isValidDecimal(options.qty) && dIsPos(options.qty) ? options.qty : '1'
    // Only the add dialog decides the selling price; a plain add keeps the line's own.
    const priced = (l: CartLine): CartLine =>
      options && 'sellingPrice' in options
        ? { ...l, sellingPrice: options.sellingPrice ?? undefined, estimateUnitPrice: options.sellingPrice ?? l.estimateUnitPrice }
        : l
    const existing = state.lines.find((l) => l.productId === product.id && l.uomId === chosen.uom_id)
    if (existing) {
      const qty = isValidDecimal(existing.qty) ? dAdd(existing.qty, addQty) : addQty
      set({
        lines: state.lines.map((l) => (l.lineRef === existing.lineRef ? recompute(priced({ ...l, qty: qty.replace(/\.0000$/, '') })) : l)),
        selectedLineRef: existing.lineRef,
        status: 'BUILDING',
      })
      return existing.lineRef
    }
    const counter = state.lineCounter + 1
    const lineRef = `L${counter}`
    const line = recompute(priced({
      lineRef,
      productId: product.id,
      productCode: product.code,
      productName: product.name,
      strength: product.strength,
      isDiscrete: product.is_discrete,
      baseUomCode: product.base_uom?.code ?? uoms.find((u) => u.is_base)?.uom?.code ?? 'unit',
      uoms,
      uomId: chosen.uom_id,
      uomCode: chosen.uom?.code ?? '',
      factorToBase: chosen.factor_to_base,
      qty: addQty.replace(/\.0000$/, ''),
      qtyBase: '0',
      estimateUnitPrice: product.default_price ? dMulInt(product.default_price, chosen.factor_to_base) : null,
      localEstimate: '0.0000',
    }))
    set({ lines: [...state.lines, line], lineCounter: counter, selectedLineRef: lineRef, status: 'BUILDING', checkoutError: null })
    return lineRef
  },

  setQty: (lineRef, qty) =>
    set((s) => ({ lines: s.lines.map((l) => (l.lineRef === lineRef ? recompute({ ...l, qty }) : l)), status: s.status === 'POSTED' ? s.status : 'BUILDING' })),

  setUom: (lineRef, uomId) =>
    set((s) => ({
      lines: s.lines.map((l) => {
        if (l.lineRef !== lineRef) return l
        const uom = l.uoms.find((u) => u.uom_id === uomId)
        if (!uom) return l
        const perBase = l.estimateUnitPrice ? dMul(l.estimateUnitPrice, (1 / l.factorToBase).toFixed(6)) : null
        return recompute({
          ...l,
          uomId: uom.uom_id,
          uomCode: uom.uom?.code ?? '',
          factorToBase: uom.factor_to_base,
          estimateUnitPrice: perBase ? dMulInt(perBase, uom.factor_to_base) : null,
          // A price agreed per unit means nothing in another unit.
          sellingPrice: undefined,
        })
      }),
      status: s.status === 'POSTED' ? s.status : 'BUILDING',
    })),

  setLineDiscount: (lineRef, pct, reason) =>
    set((s) => ({
      lines: s.lines.map((l) => (l.lineRef === lineRef ? { ...l, requestedDiscountPct: pct, discountReason: reason } : l)),
      status: s.status === 'POSTED' ? s.status : 'BUILDING',
    })),

  setSellingPrice: (lineRef, price) =>
    set((s) => ({
      lines: s.lines.map((l) =>
        l.lineRef === lineRef
          ? recompute({ ...l, sellingPrice: price ?? undefined, estimateUnitPrice: price ?? l.quoted?.landing_price ?? l.estimateUnitPrice })
          : l,
      ),
      status: s.status === 'POSTED' ? s.status : 'BUILDING',
    })),

  removeLine: (lineRef) =>
    set((s) => {
      const lines = s.lines.filter((l) => l.lineRef !== lineRef)
      const selected = s.selectedLineRef === lineRef ? (lines[lines.length - 1]?.lineRef ?? null) : s.selectedLineRef
      return { lines, selectedLineRef: selected, status: lines.length ? 'BUILDING' : 'BUILDING', checkoutError: null }
    }),

  selectLine: (lineRef) => set({ selectedLineRef: lineRef }),
  setHeaderDiscount: (amount, reason) => set({ headerDiscount: amount, headerDiscountReason: reason }),

  setQuote: (quote, signature) =>
    set((s) => {
      const byRef = new Map(quote.lines.map((l) => [l.line_ref, l]))
      const lines = s.lines.map((l) => {
        const quoted = byRef.get(l.lineRef)
        return quoted ? recompute({ ...l, quoted, estimateUnitPrice: quoted.unit_price }) : l
      })
      const sameQuote = s.quote?.quote_id === quote.quote_id
      const note = s.modeSwitchNote && s.modeSwitchNote.beforeTotal !== null && quote.sale_mode === s.modeSwitchNote.to ? s.modeSwitchNote : s.modeSwitchNote?.beforeTotal === null ? null : s.modeSwitchNote
      return {
        lines,
        quote,
        quoteSignature: signature,
        quoteError: null,
        quoteErrorSignature: null,
        quoteExpired: false,
        checkoutKey: sameQuote && s.checkoutKey ? s.checkoutKey : newIdempotencyKey(),
        checkoutError: null,
        status: s.status === 'AWAITING_APPROVAL' && !quote.approval_required ? 'BUILDING' : s.status === 'POSTING' ? 'BUILDING' : s.status,
        modeSwitchNote: note,
      }
    }),

  setQuoteError: (error, signature) => set({ quoteError: error, quoteErrorSignature: signature, quote: null, quoteSignature: null }),
  clearQuoteError: () => set({ quoteError: null, quoteErrorSignature: null }),
  clearQuote: () => set({ quote: null, quoteSignature: null, quoteExpired: false }),
  expireQuote: () => set({ quoteExpired: true, quoteSignature: null }),

  setPayments: (payments) => set({ payments, checkoutError: null }),
  setCashTendered: (cashTendered) => set({ cashTendered }),
  setSaleDate: (saleDate) => set({ saleDate, checkoutError: null }),
  setBackdateReason: (backdateReason) => set({ backdateReason }),
  setStatus: (status) => set({ status }),
  setCheckoutError: (checkoutError) => set({ checkoutError }),
  setPriceChange: (priceChange) => set({ priceChange }),

  acceptPriceChange: () => {
    const s = get()
    if (!s.priceChange) return
    const signature = cartSignature(s)
    s.setQuote(s.priceChange.new_quote, signature)
    set({ priceChange: null, checkoutKey: newIdempotencyKey(), status: 'PAYING' })
  },

  setApprovalLines: (approvalLines) => set({ approvalLines }),

  setPostedSale: (sale, offline = false) => set((s) => ({ postedSale: sale, postedOffline: offline, postedPayments: s.payments, status: 'POSTED' })),
  setUnconfirmed: (unconfirmed) => set({ unconfirmed }),

  hold: (name) => {
    const s = get()
    if (s.lines.length === 0) return
    const held: HeldCart = {
      id: newIdempotencyKey(),
      name: name || `Held ${new Date().toLocaleTimeString()}`,
      heldAt: new Date().toISOString(),
      saleMode: s.saleMode,
      customer: s.customer,
      headerDiscount: s.headerDiscount,
      headerDiscountReason: s.headerDiscountReason,
      lines: s.lines.map((l) => ({ ...l, quoted: undefined })),
    }
    const heldCarts = [held, ...s.heldCarts]
    persistHeld(heldCarts)
    set({ ...emptyCart, heldCarts })
  },

  resume: (id) => {
    const s = get()
    const held = s.heldCarts.find((h) => h.id === id)
    if (!held) return
    const heldCarts = s.heldCarts.filter((h) => h.id !== id)
    persistHeld(heldCarts)
    set({
      ...emptyCart,
      heldCarts,
      saleMode: held.saleMode,
      customer: held.customer,
      headerDiscount: held.headerDiscount,
      headerDiscountReason: held.headerDiscountReason,
      lines: held.lines.map(recompute),
      selectedLineRef: held.lines[0]?.lineRef ?? null,
      lineCounter: Math.max(s.lineCounter, ...held.lines.map((l) => Number(l.lineRef.slice(1)) || 0)),
    })
  },

  discardHeld: (id) => {
    const heldCarts = get().heldCarts.filter((h) => h.id !== id)
    persistHeld(heldCarts)
    set({ heldCarts })
  },

  dismissModeSwitchNote: () => set({ modeSwitchNote: null }),

  reset: () => set({ ...emptyCart }),
}))

// The session mode and the till's mode follow each other: a switch at the
// till (or recalling a held cart) becomes the session's mode, and a mode
// chosen from the sidebar or the splash reaches an open till.
useCartStore.subscribe((s, prev) => {
  if (s.saleMode !== prev.saleMode && (s.saleMode === 'RETAIL' || s.saleMode === 'WHOLESALE') && useSessionMode.getState().mode !== s.saleMode) {
    useSessionMode.getState().choose(s.saleMode)
  }
})
useSessionMode.subscribe((s) => {
  if (s.mode && useCartStore.getState().saleMode !== s.mode) useCartStore.getState().setSaleMode(s.mode)
})
