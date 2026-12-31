<script setup lang="ts">
import { gsap } from 'gsap'
import { Banknote, Lock, LockOpen, Clock, ArrowDownLeft, ArrowUpRight, Smartphone, CheckCircle2, AlertTriangle, Printer, Plus, Store } from 'lucide-vue-next'
import type { CashRegister, RegisterSession } from '~/types/domain'
const { brand } = useBrand()

definePageMeta({ title: 'Cash registers' })
const api = useRegisterApi()
const toast = useToast()
const auth = useAuthStore()

// ---- Session history actions (closed sessions are read-only) ----
const viewingSession = ref<RegisterSession | null>(null)
const sessionOpen = ref(false)
function viewSession(s: RegisterSession) { viewingSession.value = s; sessionOpen.value = true }
function sessionRows(s: RegisterSession): [string, string][] {
  return [
    ['Register', s.register], ['Opened', `${dateTime(s.openedAt)} by ${s.openedBy}`], ['Closed', dateTime(s.closedAt)],
    ['Opening float', money(s.openingFloat)], ['Cash sales', money(s.cashSales)], ['Cash refunds', money(-s.cashRefunds)],
    ['Cash in / out', `${money(s.cashIn)} / ${money(-s.cashOut)}`], ['Expected cash', money(s.expectedCash)], ['Counted cash', money(s.countedCash)],
    ['Difference', s.difference ? money(s.difference) : 'Exact'],
    ...s.nonCash.map(n => [n.method, money(n.amount)] as [string, string]),
  ]
}
function printZReport(s: RegisterSession) {
  const w = window.open('', '_blank', 'width=420,height=640')
  if (!w) { toast.warning('Allow pop-ups to print the report'); return }
  w.document.write(`<html><head><title>Z report ${s.id}</title><style>body{font:12px ui-monospace,monospace;width:72mm;padding:8px}.r{display:flex;justify-content:space-between;margin:3px 0}h3{text-align:center;margin:4px 0}hr{border:0;border-top:1px dashed #000}</style></head><body><h3>${brand.value.toUpperCase()} · Z REPORT</h3><div style="text-align:center">Session #${s.id}</div><hr>${sessionRows(s).map(([k, v]) => `<div class="r"><span>${k}</span><span>${v}</span></div>`).join('')}<hr><div style="text-align:center">Printed ${new Date().toLocaleString()}</div></body></html>`)
  w.document.close()
  w.print()
}
const sessions = ref<RegisterSession[]>([])
const registers = ref<CashRegister[]>([]) // of the branch being worked in
const selectedId = ref<number | null>(null)
const loading = ref(true)
const root = ref<HTMLElement | null>(null)

async function load() {
  const branch = auth.warehouseId
  loading.value = true
  try {
    const [s, r] = await Promise.all([api.sessions(branch), api.registers()])
    if (branch !== auth.warehouseId) return // switched branch meanwhile; a newer load is running
    sessions.value = s
    registers.value = r.filter(x => x.warehouseId === branch)
    // Start on my own open register, else on the first one nobody is using.
    selectedId.value = (mine.value?.registerId ?? registers.value.find(x => !openOn(x.id))?.id ?? registers.value[0]?.id) ?? null
  }
  catch (e: any) { toast.error('Could not load the registers', e?.message) }
  finally { if (branch === auth.warehouseId) loading.value = false }
  await nextTick()
  revealStagger(root.value?.querySelectorAll('[data-reveal]') ?? [], { stagger: 0.07 })
  const pulse = root.value?.querySelector('[data-pulse]')
  if (pulse && !prefersReducedMotion()) gsap.to(pulse, { scale: 1.6, opacity: 0, duration: 1.4, repeat: -1, ease: 'power1.out' })
}
onMounted(load)
watch(() => auth.warehouseId, load)
const openOn = (registerId: number) => sessions.value.find(s => s.status === 'open' && s.registerId === registerId) ?? null
const mine = computed(() => sessions.value.find(s => s.status === 'open' && s.mine) ?? null)
const selected = computed(() => registers.value.find(r => r.id === selectedId.value) ?? null)
const current = computed(() => selected.value ? openOn(selected.value.id) : null)
// Same rule as the API: the cashier who opened it, or a manager.
const canUse = computed(() => !!current.value && (current.value.mine || auth.can('sales.void')))
const history = computed(() => sessions.value.filter(s => s.status === 'closed'))

// ---- Open ----
const openFloat = ref(5000)
const opening = ref(false)
async function openRegister() {
  if (!selected.value) return
  opening.value = true
  try {
    const s = await api.open(selected.value, Number(openFloat.value) || 0)
    sessions.value.unshift(s)
    toast.success(`${s.register} opened`, `Float ${money(s.openingFloat)}`)
  }
  catch (e: any) { toast.error('Register not opened', e?.message) }
  finally { opening.value = false }
}

// ---- Add a register to this branch ----
const addOpen = ref(false)
const newName = ref('')
const adding = ref(false)
function startAdd() { newName.value = `Counter ${registers.value.length + 1}`; addOpen.value = true }
async function addRegister() {
  if (!newName.value.trim()) return
  adding.value = true
  try {
    const r = await api.createRegister(auth.warehouseId, newName.value.trim())
    registers.value.push(r)
    selectedId.value = r.id
    addOpen.value = false
    toast.success('Register added', r.name)
  }
  catch (e: any) { toast.error('Register not added', e?.message) }
  finally { adding.value = false }
}

// ---- Close with denomination count ----
const closeOpen = ref(false)
const notes = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1]
const counts = ref<Record<number, number>>({})
const closeNote = ref('')
const closing = ref(false)
const countedEl = ref<HTMLElement | null>(null)
const counted = computed(() => notes.reduce((s, n) => s + n * (counts.value[n] || 0), 0))
const diff = computed(() => current.value ? Math.round((counted.value - current.value.expectedCash) * 100) / 100 : 0)
watch(counted, () => pop(countedEl.value))

function startClose() {
  counts.value = Object.fromEntries(notes.map(n => [n, 0]))
  closeNote.value = ''
  closeOpen.value = true
}
async function closeRegister() {
  if (!current.value) return
  if (diff.value !== 0 && !closeNote.value.trim()) { toast.warning('Explain the difference', 'A note is required when counted cash does not match.'); return }
  closing.value = true
  const session = current.value
  const finalDiff = diff.value // capture before the session leaves `current`
  const finalCount = counted.value
  try {
    // The API recomputes expected cash at close (sales may have happened since this page loaded).
    const closed = await api.close(session.id, finalCount, closeNote.value)
    Object.assign(session, closed ?? { status: 'closed', countedCash: finalCount, difference: finalDiff, closedAt: new Date().toISOString() })
    closeOpen.value = false
    const d = closed?.difference ?? finalDiff
    toast.success('Register closed', d === 0 ? 'Cash matches exactly.' : `Difference ${money(d)} recorded.`)
  }
  catch (e: any) { toast.error('Register not closed', e?.message) }
  finally { closing.value = false }
}

// ---- Cash in / out ----
const moveOpen = ref(false)
const move = reactive({ type: 'cash_in' as 'cash_in' | 'cash_out', amount: 0, reason: '' })
const moving = ref(false)
let moveKey = ''
function startMove(type: 'cash_in' | 'cash_out') { Object.assign(move, { type, amount: 0, reason: '' }); moveKey = crypto.randomUUID(); moveOpen.value = true }
const moveError = computed(() => {
  if (!(move.amount > 0)) return 'Enter an amount'
  if (move.type === 'cash_out' && current.value && move.amount > current.value.expectedCash) return 'More than the cash in the drawer'
  if (!move.reason.trim()) return 'A reason is required'
  return ''
})
async function submitMove() {
  if (!current.value || moveError.value) return
  moving.value = true
  try {
    await api.cashMovement(current.value.id, move.type, move.amount, move.reason, moveKey)
    if (move.type === 'cash_in') { current.value.cashIn += move.amount; current.value.expectedCash += move.amount }
    else { current.value.cashOut += move.amount; current.value.expectedCash -= move.amount }
    toast.success(move.type === 'cash_in' ? 'Cash in recorded' : 'Cash out recorded', `${money(move.amount)} · ${move.reason}`)
    moveOpen.value = false
  }
  catch (e: any) { toast.error('Not recorded', e?.message) }
  finally { moving.value = false }
}

const elapsed = (iso: string) => {
  const m = Math.round((Date.now() - new Date(iso).getTime()) / 60000)
  return `${Math.floor(m / 60)}h ${m % 60}m`
}
</script>

<template>
  <div ref="root">
    <UiPageHeader title="Cash registers" description="Open with a float, sell, then close by counting the drawer. Differences are recorded, never edited away.">
      <UiButton v-if="auth.can('warehouses.manage')" :icon="Plus" :disabled="loading" @click="startAdd">Add register</UiButton>
    </UiPageHeader>

    <!-- Registers of this branch -->
    <div v-if="!loading && registers.length" class="mb-5 flex flex-wrap gap-2" role="group" aria-label="Registers in this branch">
      <button
        v-for="r in registers" :key="r.id" type="button" :aria-pressed="r.id === selectedId"
        class="flex items-center gap-2.5 rounded-xl border bg-white px-4 py-2.5 text-left transition"
        :class="r.id === selectedId ? 'border-brand-500 ring-2 ring-brand-100' : 'border-slate-200 hover:border-slate-300'"
        @click="selectedId = r.id"
      >
        <Store class="size-4 shrink-0" :class="openOn(r.id) ? 'text-emerald-600' : 'text-slate-400'" />
        <span>
          <span class="block text-sm font-semibold text-ink">{{ r.name }}</span>
          <span class="block text-xs text-slate-500">{{ openOn(r.id) ? (openOn(r.id)!.mine ? 'Open · you' : `Open · ${openOn(r.id)!.openedBy}`) : 'Free' }}</span>
        </span>
      </button>
    </div>

    <div v-if="loading" class="grid grid-cols-[minmax(0,1fr)] gap-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]"><div class="skeleton h-80" /><div class="skeleton h-80" /></div>

    <div v-else class="grid grid-cols-[minmax(0,1fr)] gap-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
      <!-- Current session -->
      <div v-if="current" class="card overflow-hidden" data-reveal>
        <div class="relative overflow-hidden bg-gradient-to-br from-brand-800 to-brand-950 p-6 text-white">
          <div class="pointer-events-none absolute -top-16 -right-10 size-56 rounded-full bg-brand-400/20 blur-3xl" />
          <div class="relative flex items-start justify-between">
            <div>
              <p class="flex items-center gap-2 text-xs font-semibold tracking-wider text-brand-200/80 uppercase">
                <span class="relative flex size-2"><span data-pulse class="absolute inline-flex size-full rounded-full bg-emerald-400" /><span class="relative inline-flex size-2 rounded-full bg-emerald-400" /></span>
                {{ current.register }} · open
              </p>
              <p class="mt-2 text-sm text-brand-100/70">Expected cash in drawer</p>
              <p class="font-display text-4xl font-extrabold whitespace-nowrap tabular">{{ money(current.expectedCash) }}</p>
            </div>
            <div class="text-right text-sm text-brand-100/70">
              <p class="flex items-center justify-end gap-1.5"><Clock class="size-4" />{{ elapsed(current.openedAt) }}</p>
              <p class="mt-1">by {{ current.openedBy }}</p>
            </div>
          </div>
        </div>
        <div class="grid gap-px bg-slate-100 sm:grid-cols-2">
          <div class="bg-white p-5">
            <p class="label mb-3">Cash movement</p>
            <dl class="space-y-2 text-sm">
              <div class="flex justify-between"><dt class="text-slate-500">Opening float</dt><dd class="tabular">{{ money(current.openingFloat) }}</dd></div>
              <div class="flex justify-between"><dt class="flex items-center gap-1 text-slate-500"><ArrowDownLeft class="size-3.5 text-emerald-600" />Cash sales</dt><dd class="tabular">+{{ money(current.cashSales) }}</dd></div>
              <div class="flex justify-between"><dt class="flex items-center gap-1 text-slate-500"><ArrowUpRight class="size-3.5 text-rose-500" />Cash refunds</dt><dd class="tabular">−{{ money(current.cashRefunds) }}</dd></div>
              <div class="flex justify-between"><dt class="text-slate-500">Cash in / out</dt><dd class="tabular">+{{ money(current.cashIn) }} / −{{ money(current.cashOut) }}</dd></div>
              <div class="flex justify-between border-t border-slate-100 pt-2 font-semibold"><dt>Expected</dt><dd class="tabular">{{ money(current.expectedCash) }}</dd></div>
            </dl>
          </div>
          <div class="bg-white p-5">
            <p class="label mb-3">Non-cash (not in drawer)</p>
            <ul class="space-y-2 text-sm">
              <li v-for="n in current.nonCash" :key="n.method" class="flex justify-between"><span class="flex items-center gap-1.5 text-slate-500"><Smartphone class="size-3.5" />{{ n.method }}</span><span class="tabular">{{ money(n.amount) }}</span></li>
              <li v-if="!current.nonCash.length" class="text-slate-400">None yet</li>
            </ul>
          </div>
        </div>
        <p v-if="!canUse" class="border-t border-slate-100 p-4 text-center text-sm text-slate-500">Only {{ current.openedBy }} or a manager can use this register.</p>
        <div v-else class="flex flex-wrap justify-end gap-2 border-t border-slate-100 p-4">
          <UiButton :icon="ArrowDownLeft" @click="startMove('cash_in')">Cash in</UiButton>
          <UiButton :icon="ArrowUpRight" @click="startMove('cash_out')">Cash out</UiButton>
          <UiButton variant="primary" :icon="Lock" magnetic @click="startClose">Close & count</UiButton>
        </div>
      </div>

      <!-- Branch without registers -->
      <div v-else-if="!selected" class="card" data-reveal>
        <UiEmptyState :icon="Store" title="No registers in this branch" :description="auth.can('warehouses.manage') ? 'Add one to start selling at the counter.' : 'Ask a manager to add one.'" />
      </div>

      <!-- No open session -->
      <div v-else class="card p-8 text-center" data-reveal>
        <div class="mx-auto grid size-16 place-items-center rounded-2xl bg-brand-50 text-brand-700"><LockOpen class="size-7" /></div>
        <h2 class="mt-4 font-display text-xl font-extrabold">{{ selected.name }} is free</h2>
        <p v-if="mine" class="mt-1 text-sm text-slate-500">You already have {{ mine.register }} open. Close it before opening another.</p>
        <p v-else class="mt-1 text-sm text-slate-500">Open a session to start selling at the counter.</p>
        <div v-if="!mine" class="mx-auto mt-6 flex max-w-xs items-end gap-2">
          <div class="flex-1"><UiInput v-model.number="openFloat" type="number" label="Opening float (৳)" :icon="Banknote" /></div>
          <UiButton variant="primary" :loading="opening" @click="openRegister">Open</UiButton>
        </div>
      </div>

      <!-- History -->
      <div class="card overflow-hidden" data-reveal>
        <div class="border-b border-slate-100 px-5 py-4"><p class="font-display text-[15px] font-bold">Recent sessions</p></div>
        <ul class="divide-y divide-slate-100">
          <li v-for="s in history" :key="s.id" class="flex items-center gap-3 px-5 py-3">
            <span class="grid size-9 place-items-center rounded-xl" :class="s.difference ? 'bg-amber-50 text-amber-600' : 'bg-emerald-50 text-emerald-600'">
              <component :is="s.difference ? AlertTriangle : CheckCircle2" class="size-4" />
            </span>
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold">{{ s.register }} · {{ s.openedBy }}</p>
              <p class="text-xs text-slate-500">{{ date(s.openedAt) }} · counted {{ money(s.countedCash) }}</p>
            </div>
            <span class="text-sm font-semibold tabular" :class="!s.difference ? 'text-slate-400' : s.difference > 0 ? 'text-emerald-600' : 'text-rose-600'">
              {{ s.difference ? (s.difference > 0 ? '+' : '') + money(s.difference) : 'exact' }}
            </span>
            <UiRowActions :label="`session ${s.id}`" :view="() => viewSession(s)" :items="[{ label: 'Print Z report', icon: Printer, onClick: () => printZReport(s) }]" />
          </li>
        </ul>
      </div>
    </div>

    <UiDrawer v-model="sessionOpen" :title="viewingSession ? `${viewingSession.register} · session #${viewingSession.id}` : ''" description="Closed register session (read-only)" width="md">
      <dl v-if="viewingSession" class="divide-y divide-slate-100 text-sm">
        <div v-for="[k, v] in sessionRows(viewingSession)" :key="k" data-stagger class="flex justify-between gap-6 py-2.5"><dt class="text-slate-500">{{ k }}</dt><dd class="text-right font-medium tabular">{{ v }}</dd></div>
      </dl>
      <template #footer>
        <UiButton :icon="Printer" @click="viewingSession && printZReport(viewingSession)">Print Z report</UiButton>
        <UiButton variant="ghost" @click="sessionOpen = false">Close</UiButton>
      </template>
    </UiDrawer>

    <UiModal v-model="addOpen" title="Add register" :description="`A new counter in ${auth.warehouse?.name ?? 'this branch'}.`" size="sm" :dismissible="!adding">
      <UiInput v-model="newName" label="Name" placeholder="e.g. Counter 2" @keyup.enter="addRegister" />
      <template #footer>
        <UiButton variant="ghost" @click="addOpen = false">Cancel</UiButton>
        <UiButton variant="primary" :loading="adding" :disabled="newName.trim().length < 2" @click="addRegister">Add</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="moveOpen" :title="move.type === 'cash_in' ? 'Cash in' : 'Cash out'" :description="move.type === 'cash_in' ? 'Money added to the drawer, e.g. change float top-up.' : 'Money taken from the drawer, e.g. petty expense or bank deposit.'" size="sm" :dismissible="!moving">
      <div class="space-y-4">
        <UiInput v-model.number="move.amount" type="number" label="Amount (৳)" :icon="Banknote" />
        <UiInput v-model="move.reason" label="Reason" placeholder="e.g. bank deposit, tea & snacks" />
        <p v-if="moveError && move.amount" class="text-xs font-medium text-rose-600">{{ moveError }}</p>
      </div>
      <template #footer>
        <UiButton variant="ghost" @click="moveOpen = false">Cancel</UiButton>
        <UiButton variant="primary" :loading="moving" :disabled="!!moveError" @click="submitMove">Record</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="closeOpen" title="Close register" description="Count the notes and coins in the drawer." size="lg" :dismissible="!closing">
      <div class="grid gap-6 md:grid-cols-[1fr_.8fr]">
        <div class="grid grid-cols-2 gap-2">
          <label v-for="n in notes" :key="n" class="flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 focus-within:border-brand-400">
            <span class="w-14 font-display text-sm font-bold text-slate-600 tabular">৳{{ n }}</span>
            <span class="text-slate-300">×</span>
            <input v-model.number="counts[n]" type="number" min="0" class="h-8 w-full bg-transparent text-right font-semibold tabular focus:outline-none" :aria-label="`Count of ${n} taka`">
          </label>
        </div>
        <div class="space-y-3">
          <div class="rounded-2xl bg-slate-50 p-4"><p class="label">Expected</p><p class="mt-1 font-display text-xl font-extrabold tabular">{{ money(current?.expectedCash) }}</p></div>
          <div class="rounded-2xl bg-brand-50 p-4"><p class="label text-brand-700">Counted</p><p ref="countedEl" class="mt-1 font-display text-xl font-extrabold text-brand-800 tabular">{{ money(counted) }}</p></div>
          <div class="rounded-2xl p-4" :class="diff === 0 ? 'bg-emerald-50 text-emerald-700' : diff > 0 ? 'bg-sky-50 text-sky-700' : 'bg-rose-50 text-rose-700'">
            <p class="label" :class="diff === 0 ? 'text-emerald-700' : diff > 0 ? 'text-sky-700' : 'text-rose-700'">{{ diff === 0 ? 'Exact' : diff > 0 ? 'Over' : 'Short' }}</p>
            <p class="mt-1 font-display text-xl font-extrabold tabular">{{ money(diff) }}</p>
          </div>
          <UiTextarea v-if="diff !== 0" v-model="closeNote" placeholder="Explain the difference (required)" :rows="2" />
        </div>
      </div>
      <template #footer>
        <UiButton variant="ghost" @click="closeOpen = false">Cancel</UiButton>
        <UiButton variant="primary" :icon="Lock" :loading="closing" @click="closeRegister">Close register</UiButton>
      </template>
    </UiModal>
  </div>
</template>
