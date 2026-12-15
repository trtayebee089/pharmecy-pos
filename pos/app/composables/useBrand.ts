/** Shown until the shop sets its own name (Administration › Integrations › Website › Site name). */
export const DEFAULT_BRAND = 'Your Brand'

let pending: Promise<void> | null = null

/**
 * The pharmacy's name for the sidebar, receipts and printouts, read from its site
 * settings once signed in. Before sign-in (the shared link serves every pharmacy)
 * it is the platform's name. Call `refreshBrand()` after the Website settings are
 * saved and after sign-in or sign-out.
 */
export function useBrand() {
  const brand = useState<string>('brand', () => DEFAULT_BRAND)
  const loaded = useState<boolean>('brand-loaded', () => false)

  function refreshBrand(): Promise<void> {
    if (import.meta.server) return Promise.resolve()
    const config = useRuntimeConfig()
    if (config.public.useMocks) {
      loaded.value = true
      return Promise.resolve()
    }
    const tenant = useAuthStore().tenant
    if (!tenant) {
      brand.value = String(config.public.platformName || DEFAULT_BRAND)
      loaded.value = true
      return Promise.resolve()
    }
    brand.value = tenant.name
    // /api/pos/v1 -> /api/v1/site-config (same host)
    const url = String(config.public.apiBase).replace(/\/pos\/v1\/?$/, '/v1/site-config')
    pending ??= $fetch<{ data?: { shop?: { siteName?: string } } }>(url, { headers: { 'Accept': 'application/json', 'X-Tenant': tenant.code } })
      .then((res) => { brand.value = String(res?.data?.shop?.siteName ?? '').trim() || DEFAULT_BRAND })
      .catch(() => { /* keep the current name */ })
      .finally(() => { loaded.value = true; pending = null })
    return pending
  }

  if (!loaded.value && !pending) refreshBrand()

  return { brand, refreshBrand }
}
