# Multi-tenant pharmacy SaaS: design

> **Update (15 Dec 2026):** the platform is named **Pharnix**. The shared link is
> `pharnix.hivelabsbd.com` (POS) with its API at `pharnix-api.hivelabsbd.com`, instead of
> one `app.hivelabsbd.com` serving both. Read `app.hivelabsbd.com` below as that pair.

Date: 15 Dec 2026 · Status: draft for owner approval

## 1. Intent

Turn the single-shop pharmacy system (Laravel API, Nuxt POS, Vue website, Flutter customer and rider apps) into a
subscription product that any pharmacy can rent. Every pharmacy runs on **one deployment on one server** behind
**one link that never changes**: staff of every pharmacy open `app.hivelabsbd.com` and sign in; the system knows
which pharmacy they belong to from their login. Nothing is copied, moved or configured per customer. Only a
pharmacy's public website (on plans that include it) gets its own address, `<shop>.hivelabsbd.com`, created
automatically (see §4.1).

Above all pharmacies sits the **platform owner (superadmin)**, who has complete control: customers (pharmacies), plans,
subscriptions, billing, invoicing, SMS and email billing notices, and the platform's own settings (SMTP, SMS gateway,
logo, name, payment gateways and the rest).

What a pharmacy gets **depends on its plan**: the POS and back office always; online orders and the website, the
customer app, riders, HR and payroll, loyalty and others are switched on per plan.

There is no existing customer to carry over: every pharmacy, including the first, is a new SaaS customer created
from the console. All of them sign in at the same link, and each sees **only its own data**, never another
pharmacy's.

## 2. Goals, non-goals, anti-goals

**Goals**
- A new pharmacy can sign in at the one shared link minutes after the superadmin creates it, with no server or DNS work.
- Each pharmacy's data is fully isolated from every other pharmacy's.
- Plans decide modules and limits; the API enforces them, the POS hides what is off.
- Billing runs itself: invoices, reminders by SMS and email, grace period, suspension, reactivation on payment.
- The superadmin can see and do everything from one console, and everything they do is audited.
- Existing features, rules and tests keep working unchanged inside each pharmacy.

**Non-goals (v1)**
- Public self-service sign-up on a marketing site (the superadmin creates pharmacies; the data model allows adding it later).
- Resellers / agents, multi-currency (BDT only), external accounting sync.
- One shared customer app listing many pharmacies.
- Sharing products or customers between pharmacies.

**Anti-goals (failure even if it "works")**
- Any path where one pharmacy can read or change another's data: database, cache, files, queued jobs, tokens.
- Billing ever deleting a pharmacy's data automatically. Suspension is read-only; deletion is a manual superadmin action after export.
- Superadmin actions on a pharmacy (impersonation, plan change, suspension) that leave no audit trail.
- Rewriting the working stock, sales and money code to add tenancy.

## 3. Constraints

- Owner rules in `HANDOFF.md` §2 still apply: additive migrations, tests for anything that moves stock or money, no
  secrets in docs or commits, no DNS / production / live config change without explicit approval, no force-push.
- Stack stays: Laravel 13 + Sanctum + Spatie permission (`api/`), Nuxt 4 SPA (`pos/`), Vue/Vite SPA (`web/`), Flutter
  (`app/`, `rider-app/`). MySQL 8.
- Database-per-tenant needs a MySQL user allowed to create databases, so production must be a VPS (or similar), not
  shared hosting.
- Wildcard DNS `*.hivelabsbd.com` and a wildcard TLS certificate (Let's Encrypt DNS-01) on that server.
- The former single customer (Red Pharma) is gone: no data, domains or field apps to keep working. Its hard-coded
  hosts in `app/` and `rider-app/` are replaced (§10); `legacy:migrate` and the legacy-dump tooling are out of scope
  (kept in the code, unused).

## 4. Approaches considered

| | Approach | Trade-off | Decision |
|---|---|---|---|
| A | **Database per pharmacy + one central (platform) database.** The signed-in user (or the website's host) picks the pharmacy; the app switches its default connection to that pharmacy's database. | Existing 94 tables, services and tests barely change; strongest isolation; per-pharmacy backup/export/restore trivial. Costs: migrations run per pharmacy (automated), needs CREATE DATABASE rights (VPS), cross-pharmacy figures come from summaries in the central DB. | **Chosen by the owner** |
| B | One shared database, `tenant_id` on every row with global scopes. | One migration, cheap hosting, easy cross-tenant SQL. But `tenant_id` on 94 tables and every unique key (invoice numbers, SKUs, document sequences), and a single missed scope leaks financial/medical data. Rewrites tested code. | Rejected |
| C | Separate deployment per customer. | Ruled out by the owner: one link, one server. | Rejected |

### 4.1 How a pharmacy reaches the system (owner asked for the best call)

| | Option | Trade-off | Decision |
|---|---|---|---|
| 1 | **One shared link `app.hivelabsbd.com` for all staff; the login finds the pharmacy.** Public websites at `<shop>.hivelabsbd.com`. | One link to give every customer, one bookmark/home-screen icon, one rider app with nothing to configure, nothing changes when a pharmacy is added. Costs: the login must resolve the pharmacy (a central login directory), and the API must carry the pharmacy on every request (header, checked against the token). | **Chosen** |
| 2 | Every pharmacy's staff use their own subdomain `<shop>.hivelabsbd.com`. | Host alone picks the pharmacy (simplest code). But every customer gets a different link, staff must know it, the rider app must ask for a pharmacy code. Not what the owner asked for. | Rejected for staff; kept for public websites, because shoppers can't "log in" to choose a pharmacy |
| 3 | One link with the pharmacy in the path (`app.hivelabsbd.com/<shop>/…`). | Link still differs per pharmacy; the POS and website builds would need a dynamic base path. | Rejected |

Both 1 and the website subdomains are served by the same deployment; a one-time wildcard DNS record and wildcard
certificate for `*.hivelabsbd.com` mean no DNS or server change is ever needed per pharmacy.

## 5. Architecture

```
 *.hivelabsbd.com  (wildcard DNS + TLS set up once, one web server, one Laravel app)
   ├─ admin.hivelabsbd.com   → Platform console (new Nuxt SPA, console/) → /api/platform/v1 → CENTRAL DB
   ├─ app.hivelabsbd.com     → THE link for every pharmacy's staff:
   │      /                  Nuxt POS (pos/ build)
   │      /api/pos/v1, /api/rider/v1 → pharmacy picked from the login (X-Tenant header + token) → TENANT DB
   └─ <shop>.hivelabsbd.com  → that pharmacy's public website (web/ build) and customer API /api/v1, /api/…
                               (only if the plan has "website"/"online_orders"; host picks the pharmacy) → TENANT DB
   custom domains (e.g. shopname.com) → like a <shop> host, via the domains table
```

### 5.1 Central database (`platform`)

New, separate connection `central`. Tables (names indicative):

- `tenants`: id, name, subdomain (unique), status (`provisioning`, `trial`, `active`, `past_due`, `suspended`,
  `cancelled`, `provisioning_failed`), database name, owner name/phone/email, address, trade licence / drug licence no.,
  notes, trial_ends_at, created_at.
- `domains`: host (unique) → tenant_id, is_primary, verified_at. Website subdomains and custom domains both live here.
- `tenant_logins` (login directory): normalised login (email lower-cased, or phone in `8801XXXXXXXXX` form) →
  tenant_id, tenant user id, kind (`staff`, `rider`), active. **Unique across the whole platform.** Kept in step by
  an observer on the tenant's `users` and `riders` tables (create, change of email/phone, deactivate, delete).
  Holds no passwords: those stay in the tenant DB.
- `plans`: name, slug, description, monthly price, yearly price, trial days, is_public, is_active, sort.
- `plan_features`: plan_id, key (module or limit), value. Modules: `website`, `online_orders`, `customer_app`,
  `riders`, `loyalty`, `hr`, `accounting`, `multi_branch`, `custom_domain`, `api_feed`… Limits: `max_users`,
  `max_branches` (warehouses), `max_products`, `max_monthly_sales` (optional).
- `subscriptions`: tenant_id, plan_id, cycle (monthly/yearly), price snapshot, starts_at, current_period_end,
  status, cancel_at_period_end, overrides (per-tenant feature/limit overrides and custom price).
- `invoices` + `invoice_lines`: number (`INV-2026-00001`, gapless sequence), tenant_id, subscription_id, period,
  subtotal, discount, VAT, total, due_date, status (`draft`, `open`, `paid`, `void`, `overdue`), paid_at, PDF path.
- `payments`: invoice_id, amount, method (`cash`, `bank`, `bkash_manual`, `sslcommerz`, `bkash_online`), reference,
  received_by, received_at, gateway payload. Partial payments allowed.
- `platform_users` (own guard, own Sanctum tokens) + roles: `superadmin` (everything), `support` (customers,
  impersonate, no billing edits), `accounts` (billing, invoices, payments). Spatie permission on the central connection.
- `platform_settings`: same group/encrypted-secret pattern as `App\Services\Integrations` (§8).
- `notification_templates`, `notification_log` (channel, event, tenant, to, body, status, provider response).
- `platform_audit_log`: who, action, tenant, before/after, IP, at.
- `tenant_usage_snapshots`: nightly per tenant: users, branches, products, sales count and amount for the month,
  storage used. Feeds the dashboard and limit checks without querying tenant DBs live.

### 5.2 Tenant databases

One database per pharmacy, named `ph_<tenant id>` (prefix configurable). Schema = today's migrations, unchanged.
Today's `api/database/migrations` move to `database/migrations/tenant`; central tables go to
`database/migrations/central`.

### 5.3 Tenancy runtime (in `api/`)

**Owner's choice of how: built in-house, small and explicit** (my call: the needs are narrow and a third-party
package's Laravel 13 support is unproven; the builder may evaluate `stancl/tenancy` if it clearly fits).

- `IdentifyTenant` middleware, first in every tenant route group (before sessions and auth), finds the pharmacy:
  - on `app.hivelabsbd.com`: from the `X-Tenant` header (the pharmacy's code) the POS and rider app send after login.
    The token or session is then looked up **in that pharmacy's DB**, so a token from pharmacy A sent with pharmacy
    B's code simply fails. No header → only the login endpoints are reachable.
  - on any other host: host → `domains` (cached in the central cache, short TTL, busted on change).
  - Unknown pharmacy → 404. `cancelled`/`provisioning` → friendly status page/JSON.
- **Login on the shared link (owner's decision: phone or email only, no pharmacy code)**: staff and riders sign in
  with their phone number or email plus password. `POST /api/pos/v1/auth/login {login, password}` (and the rider
  equivalent) finds the login in `tenant_logins`, checks the password in that pharmacy's DB, and returns a token
  and the pharmacy code. Unknown login and wrong password give the same error and the same rate limit (no account
  enumeration).
  - Staff users get a `phone` column (additive migration); username stays as a display/legacy field but is no longer
    used to sign in. Each staff user needs at least one of phone or email.
  - **A phone or email can belong to only one pharmacy** (my call). Creating or editing a user or rider whose phone
    or email is already used at another pharmacy is refused with "This phone/email is already registered on the
    platform; use another one" (no hint which pharmacy). A chain with several shops is one pharmacy with several
    branches (warehouses), so it isn't affected. Linking one person to several pharmacies is a later feature.
- **POS auth moves to Sanctum bearer tokens** (my call, like the rider app) instead of cookie sessions: the token
  identifies the pharmacy together with `X-Tenant`, works with several tabs, makes impersonation a plain short-lived
  token, and removes the stateful-domain/CSRF setup on the shared link. The token is kept in memory plus
  `sessionStorage`, with a short idle expiry and revoke on sign-out.
- `TenantContext` service bootstraps the tenant: sets the `tenant` connection's database and makes it the default,
  purges the old connection, prefixes cache keys `t<id>:`, points the `local`/`public` disks at
  `storage/app/tenants/<id>/…` (public URL `/<storage>/…` served per host), sets mail/SMS to the tenant's own
  Integrations settings (already per DB), and exposes `tenant()` to the code.
- Queued jobs: a job middleware/trait records the tenant id when dispatched and re-initialises the context before
  handling. Jobs without a tenant run in central context.
- Scheduler: tenant tasks (`loyalty:expire`, `storefront:popularity`, …) run through `tenants:run <command>` which loops
  active/trial/past_due tenants, one at a time, logging failures per tenant without stopping the loop.
- Sanctum tokens, sessions and Spatie roles stay in the tenant DB; because the connection is switched before auth,
  a token from one pharmacy is meaningless for another. Cookies are host-only (no `.hivelabsbd.com` domain).
- Artisan: `tenants:create`, `tenants:migrate [--tenant=]`, `tenants:seed`, `tenants:run`, `tenants:backup`,
  `tenants:export`. Deploy = `migrate --database=central` + `tenants:migrate` (stops on first failure, reports which).
- Tests: the existing suite runs inside a test tenant context; new tests prove isolation (two tenants: DB, cache,
  storage, queued job, token all separate).

### 5.4 Provisioning a pharmacy

Superadmin fills: pharmacy name, pharmacy code (used as `X-Tenant`, the database suffix and the website subdomain),
owner name/phone/email, plan + cycle, trial or paid start.
A queued `ProvisionTenant` job then: creates the database → runs tenant migrations → runs the base `DatabaseSeeder`
(never `DemoSeeder`) → creates the owner as `Admin` with a temporary password → sets the shop name in
Integrations › Website → marks the tenant `trial`/`active` → sends the welcome email + SMS with the login link and
temporary password (forced change on first login, which the API already supports for temporary passwords).
Failure → `provisioning_failed` with the error; "Retry" in the console. Reserved subdomains (`admin`, `www`, `api`,
`app`, `mail`, `console`, `static`, …) are refused.

### 5.5 Plans, modules and limits inside a pharmacy

- `GET /api/pos/v1/tenant` returns plan name, status, modules, limits, usage, trial/period end, and a banner message.
- API: route middleware `module:<key>` on each module's route group (HR, loyalty, online orders, riders, customer API,
  website endpoints, feed…). Off → 403 `{code: "module_not_in_plan"}`. Limits checked at the create points (new user,
  new warehouse, new product): over → 422 `{code: "plan_limit"}` with the limit.
- `max_monthly_sales` **never blocks a sale** (my call: stopping a pharmacy mid-sale is worse than any overage). Going
  over shows a banner and upgrade prompt in the POS and flags the pharmacy on the console dashboard; the sales path
  gets no new check.
- POS: navigation and pages hide modules that are off; an upgrade prompt shows where a module would be.
- Website/customer API when `website`/`online_orders` is off: the site shows "coming soon" and checkout is refused.
- Downgrade that would exceed a limit: allowed only at renewal and shown as a warning; existing data is never
  deleted, only creating more is blocked.

## 6. Billing

**Lifecycle**
```
trial ──(trial ends, no payment)──▶ past_due ──(grace days)──▶ suspended ──(superadmin)──▶ cancelled
  │                                    ▲  │                        │
  └──(paid)──▶ active ──(period end, invoice unpaid)──┘  └──(paid)──▶ active ◀──(paid)──┘
```
- An invoice for the next period is generated `invoice_lead_days` (default 7) before `current_period_end`.
- Unpaid at period end → `past_due` (everything still works, banner shown). After `grace_days` (default 7) →
  `suspended`: **read-only**. Staff can sign in, view, print and export; every write is refused except the billing page;
  the website and apps show "temporarily unavailable" and refuse orders. Payment of the overdue invoice reactivates
  immediately.
- Plan change: upgrades take effect immediately with a prorated invoice for the rest of the period; downgrades take
  effect at the next renewal. Cycle change (monthly ↔ yearly) at renewal.
- The superadmin can: issue manual invoices (setup fee, custom work, SMS packs), apply discounts, void invoices,
  record payments (full or partial), extend a trial or a period, set a custom price per tenant, mark a tenant
  "billing exempt" (demos, the platform's own test pharmacy).
- Invoices: gapless numbering, PDF with platform logo/address/VAT number (PDF library: builder's call, e.g. dompdf),
  emailed on issue; VAT % from platform settings (0 allowed).
- Online payment: the pharmacy's **Administration › Subscription** page in the POS lists invoices and has "Pay now"
  through the platform's SSLCommerz and bKash credentials (reusing the existing `Payments/SslCommerz` and bKash code,
  fed from platform settings instead of tenant Integrations). Callback marks the invoice paid and reactivates.

## 7. Notifications (billing)

Channels: email (platform SMTP) and SMS (platform gateway). Both reuse today's code paths (`MailSettings`,
`SmsGateway` template engine) fed from platform settings.

Events, each with an editable email and SMS template (placeholders `{pharmacy}`, `{owner}`, `{amount}`,
`{due_date}`, `{invoice_no}`, `{pay_link}`, `{plan}`, `{login_link}`), each switchable on/off per channel:
welcome + credentials · trial ending (3 days, 1 day) · invoice issued · due reminder (3 days, 1 day before) ·
overdue (day 1, then every N days) · suspension warning (1 day before) · suspended · payment received (with receipt) ·
reactivated · plan changed.

Every send is written to `notification_log`; the console shows it with resend. The superadmin can also send a manual
email/SMS to one pharmacy or to all pharmacies on a plan / in a status (announcements), and post an in-app banner
that shows on every pharmacy's POS.

## 8. Platform settings (console › Settings)

Same storage pattern as `Integrations` (grouped rows, secrets encrypted, never returned to the browser):
- **Brand**: platform name, logo, favicon, primary colour, login page text, support phone/email/WhatsApp.
- **Email**: SMTP host/port/encryption/user/password, from name/address, "send test".
- **SMS**: any-provider HTTP template (same as the tenant SMS settings), sender id, "send test".
- **Payments**: SSLCommerz and bKash credentials for subscription payments, manual payment instructions text.
- **Billing**: company name/address/VAT number, VAT %, invoice prefix, invoice footer, invoice lead days, grace
  days, overdue reminder interval, default trial days, default plan.
- **Tenancy**: base domain (`hivelabsbd.com`), reserved subdomains, DB name prefix, custom-domain CNAME target.
- **Notifications**: templates (§7).
- **Defaults for new pharmacies**: default units, payment methods, roles (what the base seeder creates).

## 9. Platform console (admin.hivelabsbd.com)

New Nuxt 4 SPA `console/`, same look and component style as the POS (Tailwind 4, the POS table pattern with an
Actions column). Pages:

- **Dashboard**: active / trial / past-due / suspended counts, MRR and ARR, revenue this month, overdue amount,
  trials and periods ending in 7 days, new pharmacies per month chart, failed notifications.
- **Customers (pharmacies)**: list with search/filter by status and plan; detail page with profile, subdomain and
  custom domains, subscription, usage vs limits, invoices and payments, notification history, notes, audit trail.
  Actions: create, edit, change plan, extend trial/period, suspend / resume, cancel, **sign in as the pharmacy**
  (impersonation: one-time token, opens `app.hivelabsbd.com` in that pharmacy as the owner with a red "Signed in by platform support" bar, logged
  in both audit logs), reset owner password, export data (DB dump + files zip), backup now, delete (only when
  cancelled, after typing the subdomain; keeps the final export).
- **Plans**: create/edit plans, prices, trial days, modules on/off, limits, public/hidden, archive (existing
  subscribers keep their plan).
- **Subscriptions**: all subscriptions, renewals due, upcoming invoices.
- **Invoices**: list, filter, create manual invoice, view/download PDF, resend, void, record payment.
- **Payments**: list, filter by method/date, export.
- **Notifications**: templates, log, send announcement / banner.
- **Settings**: §8.
- **Team**: platform users and their roles (superadmin, support, accounts).
- **Audit log**: every platform action, filterable.

## 10. Clients

- **POS (`pos/`)**: built once, served at `app.hivelabsbd.com` for every pharmacy; `apiBase` becomes relative
  (`/api/pos/v1`). The login page is the platform's (platform logo); after sign-in the POS sends `X-Tenant` on every
  call and shows the pharmacy's own name and logo (already read from the API), its modules, the new
  Administration › Subscription page and the plan/status banner. Installable as a
  PWA, so every pharmacy has the same home-screen icon.
- **Website (`web/`)**: built once, served at `/` on `<shop>.hivelabsbd.com` (and custom domains) whose plan has
  `website`; already reads the shop name from the API and uses relative `/api`.
- **Rider app**: one shared Play Store build pointed at `app.hivelabsbd.com`. Riders sign in with phone and password;
  the login directory finds their pharmacy, nothing to configure. `--dart-define=API_BASE_URL` still overrides for
  development.
- **Customer app**: white-label build per pharmacy on plans with `customer_app`. A build script takes a per-pharmacy
  config (app name, package id, icon, colours, API host) and produces the APK/AAB; the platform owner builds and
  publishes it (store accounts are the pharmacy's or the platform's: decided per customer). No code differences
  between pharmacies.
- **Legacy customer paths**: the customer app still calls the old `/api/...` paths (categories, products, checkout);
  they stay, served per pharmacy host like `/api/v1`. The hard-coded `api.redpharmabd.com` in `app/` and
  `rider-app/` and in the POS config is removed.
- **Custom domains** (plan feature `custom_domain`): pharmacy points a CNAME at the platform; superadmin adds it in
  the console; TLS issued on demand (web server's on-demand ACME, e.g. Caddy, or certbot per domain: builder's call).

## 11. Security

- Central and tenant data never share a connection in one request; the console API refuses tenant hosts and tenant
  APIs refuse the console host.
- Platform users are a separate guard and table; a tenant Admin can never reach `/api/platform/*`.
- Impersonation tokens are single-use, expire in 60 seconds, carry the platform user id, and the resulting session
  is marked and time-limited.
- Tenant DB names are generated, never taken from input. DB credentials: one MySQL user with rights only on
  `ph\_%` databases plus the central DB.
- Suspended read-only mode is enforced in the API (middleware on non-GET), not only in the UI.
- Backups: nightly per-tenant dump + files, retained N days (setting), plus central DB.

## 12. Delivery phases

Each phase ends with passing tests and a commit; nothing touches production until phase 7 is approved.

1. **Tenancy core**: central connection and migrations, tenant migrations folder, `IdentifyTenant`, `TenantContext`
   (DB, cache, storage, queue, scheduler), artisan commands, isolation tests, existing suite green inside a tenant.
2. **Platform API + console skeleton**: platform users/roles/auth, console app shell, Customers with provisioning,
   Plans, modules and limits enforced in the tenant API and POS.
3. **Billing**: subscriptions, invoices (+PDF), payments, lifecycle job, suspension read-only mode, proration.
4. **Notifications and platform settings**: templates, log, scheduled reminders, announcements, banners, all §8.
5. **Pharmacy-side billing**: POS Administration › Subscription, online payment, plan/usage banner.
6. **Clients**: POS on the shared link (relative API, `X-Tenant`, shared login, PWA), website per
   host, rider app on the shared link, customer-app white-label build script, impersonation bar.
7. **Hosting and cutover** (needs owner approval at each step): VPS, wildcard DNS and TLS, web server routing,
   first real pharmacy created from the console, backups and monitoring.

## 13. Left to the builder

PDF library; whether to adopt `stancl/tenancy` or keep the in-house layer (§5.3); web server choice and config
(Nginx vs Caddy) for wildcard + on-demand TLS; exact table/column names; console component reuse from `pos/`
(copy vs shared package); cache TTLs; backup tooling.
