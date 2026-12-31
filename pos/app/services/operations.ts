/**
 * Domain API modules for catalog writes, receiving, sale detail/returns,
 * cash registers, adjustments and administration (/api/pos/v1).
 * With useMocks on (development only) they resolve from app/mocks.
 */
import type {
  AdjustmentSummary, CatalogLookups, ListQuery, Paginated, PermissionGroup, PosSettings, Product, ProductInput,
  CashRegister, RegisterSession, Role, SaleDetail, StaffUser, Supplier,
} from '~/types/domain'

const seed = () => import('~/mocks/seed')
const extra = () => import('~/mocks/extra')

export function useCatalogApi() {
  const api = useApi('catalog')
  return {
    async lookups(): Promise<CatalogLookups> {
      if (api.useMocks) { await mockDelay(150); return (await extra()).lookups }
      return api.get('/catalog/lookups')
    },
    /** includeExpired lists every batch on hand (for write-offs, returns and counts), not only sellable ones. */
    async product(id: number, opts: { warehouseId?: number; includeExpired?: boolean } = {}): Promise<Product | null> {
      const live = api
      if (live.useMocks) { await mockDelay(250); return (await seed()).products.find(p => p.id === id) ?? null }
      return live.get(`/catalog/products/${id}`, { ...(opts.warehouseId ? { warehouse_id: opts.warehouseId } : {}), ...(opts.includeExpired ? { includeExpired: 1 } : {}) })
    },
    /** The edit form's shape (all units with retail and wholesale prices and barcodes); null in mock mode. */
    async productForm(id: number): Promise<ProductInput | null> {
      if (api.useMocks) return null
      return api.get(`/catalog/products/${id}/form`)
    },
    /** The API validates unique SKU and barcodes, exactly one base unit, factors > 0 and price rules. */
    async save(input: ProductInput): Promise<{ id: number }> {
      if (api.useMocks) {
        await mockDelay(600)
        const barcodes = input.units.map(u => u.barcode).filter(Boolean)
        if (new Set(barcodes).size !== barcodes.length) throw new ApiError('The given data was invalid.', 422, { units: ['Each barcode must be unique.'] })
        return { id: input.id ?? 999 }
      }
      return input.id ? api.put(`/catalog/products/${input.id}`, input) : api.post('/catalog/products', input)
    },
  }
}

export function useSuppliersApi() {
  const api = useApi('purchases')
  return {
    async lookup(term = ''): Promise<Supplier[]> {
      if (api.useMocks) {
        await mockDelay(100)
        const s = term.toLowerCase()
        return (await extra()).suppliers.filter(x => x.name.toLowerCase().includes(s))
      }
      return api.get('/suppliers/lookup', { q: term })
    },
  }
}

export interface ReceivePayload {
  /** Open purchase order this receipt fulfils (closed by the API). */
  orderId?: number | null
  /** received: post stock now; ordered: create a purchase order to receive later */
  status: 'received' | 'ordered'
  warehouseId: number
  supplierId: number
  supplierInvoiceNo: string
  invoiceDate: string
  otherCharges: number
  paidAmount: number
  paymentMethod: string
  note: string
  lines: { productId: number; unitId: number; qty: number; freeQty: number; batchNo: string; expiryDate: string; unitCost: number; discountPct: number; updateRetailPrice: number | null }[]
}

export function useReceivingApi() {
  const api = useApi('purchases')
  return {
    /** Posts a received purchase: batches are found or created, stock movements and supplier ledger posted. */
    async receive(payload: ReceivePayload, idempotencyKey: string): Promise<{ number: string }> {
      if (api.useMocks) {
        await mockDelay(800)
        return { number: `P-DHK1-2026-${String(8601 + Math.floor(Math.random() * 90)).padStart(5, '0')}` }
      }
      return api.post('/purchases', payload, idempotencyKey)
    },
  }
}

export function useSaleDetailApi() {
  const api = useApi('sales')
  return {
    async get(id: number): Promise<SaleDetail | null> {
      if (api.useMocks) { await mockDelay(300); return (await extra()).saleDetail(id) }
      return api.get(`/sales/${id}`)
    },
    /** Return quantities are re-validated by the API against sold minus already returned, per batch, under lock. */
    async createReturn(saleId: number, payload: { items: { saleItemBatchId: number; qtyBase: number; restock: boolean }[]; refundMethod: string; reason: string }, idempotencyKey: string): Promise<{ number: string; total?: number }> {
      if (api.useMocks) { await mockDelay(700); return { number: `R-DHK1-2026-${String(2081 + Math.floor(Math.random() * 50)).padStart(5, '0')}` } }
      return api.post(`/sales/${saleId}/returns`, payload, idempotencyKey)
    },
    async void(saleId: number, reason: string): Promise<void> {
      if (api.useMocks) { await mockDelay(500); return }
      return api.post(`/sales/${saleId}/void`, { reason })
    },
  }
}

export function useRegisterApi() {
  const api = useApi('registers')
  return {
    /** Active registers the user can open, in all their branches. */
    async registers(): Promise<CashRegister[]> {
      if (api.useMocks) { await mockDelay(); return structuredClone((await extra()).registers) }
      return api.get('/cash-registers')
    },
    async createRegister(warehouseId: number, name: string): Promise<CashRegister> {
      if (api.useMocks) { await mockDelay(400); return { id: Date.now(), name, warehouseId, openSessionId: null } }
      return api.post('/cash-registers', { warehouseId, name })
    },
    /** Open and recent sessions of one branch, open ones first. */
    async sessions(warehouseId: number): Promise<RegisterSession[]> {
      if (api.useMocks) { await mockDelay(); return structuredClone((await extra()).sessions.filter(s => s.warehouseId === warehouseId)) }
      return api.get('/cash-registers/sessions', { warehouse_id: warehouseId })
    },
    async open(register: CashRegister, openingFloat: number): Promise<RegisterSession> {
      if (api.useMocks) {
        await mockDelay(500)
        return { id: 313, registerId: register.id, warehouseId: register.warehouseId, mine: true, register: register.name, status: 'open', openedBy: 'You', openedAt: new Date().toISOString(), openingFloat, cashSales: 0, cashRefunds: 0, cashIn: 0, cashOut: 0, expectedCash: openingFloat, countedCash: null, difference: null, closedAt: null, nonCash: [] }
      }
      return api.post('/cash-registers/sessions', { register_id: register.id, opening_float: openingFloat })
    },
    /** Petty cash in/out at the till; recorded against the open session and the cash account. */
    async cashMovement(sessionId: number, type: 'cash_in' | 'cash_out', amount: number, reason: string, idempotencyKey: string): Promise<void> {
      if (api.useMocks) { await mockDelay(400); return }
      return api.post(`/cash-registers/sessions/${sessionId}/movements`, { type, amount, reason }, idempotencyKey)
    },
    /** Live: returns the closed session with the server's expected cash and difference. */
    async close(sessionId: number, countedCash: number, note: string): Promise<RegisterSession | null> {
      if (api.useMocks) { await mockDelay(600); return null }
      return api.post(`/cash-registers/sessions/${sessionId}/close`, { counted_cash: countedCash, note })
    },
  }
}

export function useAdjustmentsApi() {
  const api = useApi('inventory')
  return {
    async list(q: ListQuery): Promise<Paginated<AdjustmentSummary>> {
      if (api.useMocks) {
        await mockDelay()
        let rows = (await extra()).adjustments
        if (q.filters?.reason) rows = rows.filter(a => a.reason === q.filters!.reason)
        return paginate(rows, q, (a, s) => `${a.number} ${a.reason} ${a.createdBy}`.toLowerCase().includes(s))
      }
      return api.get('/inventory/adjustments', { ...q, ...q.filters })
    },
    async post(payload: { warehouseId: number; reason: string; note: string; items: { productId: number; batchId: number; qtyBase: number }[] }, idempotencyKey: string): Promise<{ number: string }> {
      if (api.useMocks) { await mockDelay(700); return { number: 'ADJ-DHK1-2026-00091' } }
      return api.post('/inventory/adjustments', payload, idempotencyKey)
    },
  }
}

export function useAdminApi() {
  const api = useApi('admin')
  return {
    async users(): Promise<StaffUser[]> {
      if (api.useMocks) { await mockDelay(); return (await extra()).users }
      return api.get('/admin/users')
    },
    async roles(): Promise<{ roles: Role[]; groups: PermissionGroup[] }> {
      if (api.useMocks) { await mockDelay(); const m = await extra(); return { roles: structuredClone(m.roles), groups: m.permissionGroups } }
      return api.get('/admin/roles')
    },
    async saveRole(role: Role): Promise<void> {
      if (api.useMocks) { await mockDelay(500); return }
      return api.put(`/admin/roles/${role.id}`, role)
    },
    async settings(): Promise<PosSettings> {
      if (api.useMocks) { await mockDelay(); return structuredClone((await extra()).settings) }
      return api.get('/admin/settings/pos')
    },
    async saveSettings(s: PosSettings): Promise<void> {
      if (api.useMocks) { await mockDelay(500); return }
      return api.put('/admin/settings/pos', s)
    },
  }
}

/**
 * Row-level document actions used by list tables (void, SMS, deactivate, duplicate).
 * Voids keep the record and reverse its stock/ledger effects server-side.
 */
export function useRowActionsApi() {
  const api = useApi()
  // Actions whose domain is already served live follow that domain's switch.
  const salesApi = useApi('sales')
  const purchasesApi = useApi('purchases')
  const inventoryApi = useApi('inventory')
  const catalogApi = useApi('catalog')
  const customersApi = useApi('customers')
  const key = () => crypto.randomUUID()
  async function mockWrite<T>(fn?: () => T | Promise<T>): Promise<T | undefined> {
    await mockDelay(450)
    return fn ? await fn() : undefined
  }
  return {
    async voidSale(id: number, reason: string) {
      if (salesApi.useMocks) { await mockWrite(async () => { const s = (await seed()).sales.find(x => x.id === id); if (s) { s.status = 'void'; s.paidTotal = 0; s.dueTotal = 0 } }); return }
      return salesApi.post(`/sales/${id}/void`, { reason }, key())
    },
    async smsReceipt(id: number) {
      if (api.useMocks) { await mockWrite(); return }
      return api.post(`/sales/${id}/sms-receipt`, {}, key())
    },
    async voidPurchase(id: number, reason: string) {
      if (purchasesApi.useMocks) { await mockWrite(async () => { const p = (await seed()).purchases.find(x => x.id === id); if (p) p.status = 'void' }); return }
      return purchasesApi.post(`/purchases/${id}/void`, { reason }, key())
    },
    async duplicatePurchase(id: number): Promise<{ id: number; number: string }> {
      if (purchasesApi.useMocks) {
        return (await mockWrite(async () => {
          const { purchases } = await seed()
          const p = purchases.find(x => x.id === id)!
          const copy = { ...p, id: Math.max(...purchases.map(x => x.id)) + 1, status: 'draft' as const, paidTotal: 0, dueTotal: p.grandTotal, date: new Date().toISOString().slice(0, 10) }
          copy.number = `P-DHK1-2026-${String(copy.id).padStart(5, '0')}`
          purchases.unshift(copy)
          return { id: copy.id, number: copy.number }
        }))!
      }
      return purchasesApi.post(`/purchases/${id}/duplicate`, {}, key())
    },
    async voidDocument(kind: 'sale-returns' | 'purchase-returns' | 'adjustments' | 'transfers', id: number, reason: string) {
      const target = {
        'sale-returns': { client: api, path: `/sale-returns/${id}/void` },
        'purchase-returns': { client: purchasesApi, path: `/purchase-returns/${id}/void` },
        'adjustments': { client: inventoryApi, path: `/inventory/adjustments/${id}/void` },
        'transfers': { client: inventoryApi, path: `/inventory/transfers/${id}/void` },
      }[kind]
      if (target.client.useMocks) {
        await mockWrite(async () => {
          if (kind === 'adjustments') { const a = (await extra()).adjustments.find(x => x.id === id); if (a) a.status = 'void' }
        })
        return
      }
      return target.client.post(target.path, { reason }, key())
    },
    /** Products and customers are deactivated, never hard-deleted (history keeps referencing them). */
    async deactivateProduct(id: number) {
      if (catalogApi.useMocks) { await mockWrite(async () => { const p = (await seed()).products.find(x => x.id === id); if (p) p.isActive = false }); return }
      return catalogApi.post(`/catalog/products/${id}/deactivate`, {}, key())
    },
    async duplicateProduct(id: number): Promise<{ id: number }> {
      if (catalogApi.useMocks) {
        return (await mockWrite(async () => {
          const { products } = await seed()
          const p = products.find(x => x.id === id)!
          const copy = { ...structuredClone(p), id: Math.max(...products.map(x => x.id)) + 1, sku: `${p.sku}-C`, name: `${p.name} (copy)`, batches: [], stockBase: 0 }
          products.push(copy)
          return { id: copy.id }
        }))!
      }
      return catalogApi.post(`/catalog/products/${id}/duplicate`, {}, key())
    },
    /** Profile fields only; balances, points and membership come from ledgers and cannot be edited here. */
    async updateCustomer(id: number, input: { name: string; phone: string | null; group: string | null }) {
      if (customersApi.useMocks) {
        await mockWrite(async () => {
          const { customers } = await seed()
          if (input.phone && customers.some(x => x.id !== id && x.phone === input.phone)) throw new ApiError('The given data was invalid.', 422, { phone: ['Another customer already uses this phone.'] })
          const c = customers.find(x => x.id === id)
          if (c) Object.assign(c, input)
        })
        return
      }
      return customersApi.put(`/customers/${id}`, input)
    },
    async deactivateCustomer(id: number) {
      if (customersApi.useMocks) {
        await mockWrite(async () => { const { customers } = await seed(); const i = customers.findIndex(x => x.id === id); if (i >= 0) customers.splice(i, 1) })
        return
      }
      return customersApi.post(`/customers/${id}/deactivate`, {}, key())
    },
  }
}
