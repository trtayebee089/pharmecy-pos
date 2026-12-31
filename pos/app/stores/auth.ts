import { defineStore } from 'pinia'

export interface AuthUser {
  id: number
  name: string
  username: string
  role: string
  permissions: string[] // '*' = all (Admin)
  warehouses: { id: number; name: string }[] // active branches this user may work in
  defaultWarehouseId?: number | null
  /** Set by an admin (temporary password): only the password page is usable until it is changed. */
  mustChangePassword?: boolean
}

export interface AuthTenant {
  code: string
  name: string
}

const STORAGE_KEY = 'pos-auth'
const WAREHOUSE_KEY = 'pos-warehouse'

function saved(): { token: string | null; tenant: AuthTenant | null } {
  if (import.meta.server) return { token: null, tenant: null }
  try {
    const raw = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? 'null')
    return { token: raw?.token ?? null, tenant: raw?.tenant ?? null }
  }
  catch { return { token: null, tenant: null } }
}

/** The branch to open on: the one chosen in this tab, else the user's default, else their first. Never one they are not assigned to. */
function startingWarehouse(user: AuthUser): number {
  const allowed = user.warehouses.map(w => w.id)
  const chosen = Number(sessionStorage.getItem(WAREHOUSE_KEY))
  return [chosen, user.defaultWarehouseId].find(id => !!id && allowed.includes(id)) ?? allowed[0] ?? 1
}

/**
 * Staff sign in at the shared link with phone or email; the API answers with a
 * bearer token and the pharmacy (sent back as `X-Tenant`). Both live in
 * sessionStorage; the `/me` payload drives UI decisions only. Hiding UI is not
 * authorization: the API re-checks every permission.
 */
export const useAuthStore = defineStore('auth', {
  state: () => ({
    ...saved(),
    user: null as AuthUser | null,
    warehouseId: 1,
    loaded: false,
  }),
  getters: {
    isAuthenticated: s => !!s.user,
    can: s => (permission?: string) => {
      if (!permission) return true
      const p = s.user?.permissions ?? []
      return p.includes('*') || p.includes(permission)
    },
    warehouse: s => s.user?.warehouses.find(w => w.id === s.warehouseId) ?? null,
  },
  actions: {
    async fetchMe() {
      const api = useApi('auth')
      try {
        if (api.useMocks) {
          const raw = sessionStorage.getItem('rp-mock-session')
          this.user = raw ? JSON.parse(raw) : null
        }
        else {
          this.user = this.token ? await api.get<AuthUser>('/me') : null
        }
        if (this.user) this.warehouseId = startingWarehouse(this.user)
      }
      catch { this.user = null }
      this.loaded = true
    },
    async login(username: string, password: string) { // username: phone or email
      const api = useApi('auth')
      if (api.useMocks) {
        await mockDelay(600)
        if (!username || password.length < 4) throw new ApiError('These credentials do not match our records.', 422, { username: ['Invalid username or password'] })
        this.user = {
          id: 1, name: 'Fahim Rahman', username, role: 'Admin', permissions: ['*'],
          warehouses: [{ id: 1, name: 'Red Pharma · Dhanmondi' }, { id: 2, name: 'Red Pharma · Uttara' }],
        }
        sessionStorage.setItem('rp-mock-session', JSON.stringify(this.user))
        return
      }
      const res = await api.post<{ token: string; tenant: AuthTenant; user: AuthUser }>('/auth/login', { login: username, password, device_name: 'pos-web' })
      this.token = res.token
      this.tenant = res.tenant
      this.user = res.user
      sessionStorage.removeItem(WAREHOUSE_KEY)
      this.warehouseId = startingWarehouse(res.user)
      this.loaded = true
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ token: res.token, tenant: res.tenant }))
      useBrand().refreshBrand()
    },
    /** Switches the branch worked in; kept for this tab across page reloads. */
    selectWarehouse(id: number) {
      this.warehouseId = id
      sessionStorage.setItem(WAREHOUSE_KEY, String(id))
    },
    async logout() {
      const api = useApi('auth')
      if (!api.useMocks) await api.post('/auth/logout').catch(() => {})
      this.clear()
      await navigateTo('/login')
    },
    clear() {
      this.user = null
      this.token = null
      this.tenant = null
      sessionStorage.removeItem('rp-mock-session')
      sessionStorage.removeItem(STORAGE_KEY)
      sessionStorage.removeItem(WAREHOUSE_KEY)
      useBrand().refreshBrand()
    },
  },
})
