import type { FetchOptions } from 'ofetch'

/** Normalised API error: every UI error state reads this shape. */
export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public errors: Record<string, string[]> = {},
  ) {
    super(message)
  }
}

/**
 * Central client for the Laravel API at the shared link.
 * - Bearer token from the sign-in, plus `X-Tenant` (the pharmacy code) on every call
 * - 401 → back to login; 422 → field errors
 * The token lives in sessionStorage (cleared when the tab closes or on sign-out).
 */
/**
 * API domains already served by the Laravel API. While the mock layer is on,
 * listing a domain in NUXT_PUBLIC_LIVE_DOMAINS (comma separated) sends just
 * that domain to the real API, so finished endpoints can be used while the
 * rest of the UI still runs on mocks. With mocks off, everything is live.
 */
export type ApiDomain = 'auth' | 'catalog' | 'customers' | 'sales' | 'dashboard' | 'purchases' | 'registers' | 'loyalty' | 'orders' | 'hr' | 'admin' | 'inventory' | 'finance' | 'reports'

export function useApi(domain?: ApiDomain) {
  const config = useRuntimeConfig()
  const base = config.public.apiBase as string

  async function request<T>(path: string, opts: FetchOptions<'json'> = {}): Promise<T> {
    const auth = useAuthStore()
    try {
      return await $fetch<T>(path, {
        baseURL: base,
        ...opts,
        headers: {
          Accept: 'application/json',
          ...(auth.token ? { Authorization: `Bearer ${auth.token}` } : {}),
          ...(auth.tenant ? { 'X-Tenant': auth.tenant.code } : {}),
          ...(opts.headers as Record<string, string> | undefined),
        },
      } as any) as T
    }
    catch (e: any) {
      const status = e?.response?.status ?? 0
      const body = e?.data ?? {}
      if (status === 401) {
        auth.clear()
        await navigateTo('/login')
      }
      // Temporary password: the API only allows the account pages until it is changed.
      if (status === 403 && body.code === 'password_change_required') {
        if (auth.user) auth.user.mustChangePassword = true
        await navigateTo('/account/password')
      }
      throw new ApiError(body.message ?? (status ? `Request failed (${status})` : 'Network error, check the connection'), status, body.errors ?? {})
    }
  }

  return {
    get: <T>(path: string, query?: Record<string, any>, signal?: AbortSignal) => request<T>(path, { query, signal }),
    post: <T>(path: string, body?: any, idempotencyKey?: string) =>
      request<T>(path, { method: 'POST', body, headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {} }),
    put: <T>(path: string, body?: any) => request<T>(path, { method: 'PUT', body }),
    del: <T>(path: string) => request<T>(path, { method: 'DELETE' }),
    useMocks: Boolean(config.public.useMocks) && !(domain && String(config.public.liveDomains ?? '').split(',').map(s => s.trim()).includes(domain)),
  }
}

/** Simulated latency for the dev mock layer so loading states are exercised. */
export const mockDelay = (ms = 350) => new Promise(r => setTimeout(r, ms + Math.random() * 250))
