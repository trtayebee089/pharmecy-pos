# Tenancy Core and Shared Login Implementation Plan (plan 1 of 7)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One deployment serves many pharmacies: each pharmacy has its own database, every staff member and rider
signs in at the one shared link with phone or email + password, and each sees only their own pharmacy's data.

**Architecture:** A new `central` connection holds `tenants`, `domains` and `tenant_logins`. A `TenantContext`
service points the default `tenant` connection, the cache prefix and the storage disks at one pharmacy per request,
job or command. `IdentifyTenant` picks the pharmacy from the `X-Tenant` header on the shared app host, or from the
host on any other domain. Login looks the phone/email up in `tenant_logins`, then authenticates inside that pharmacy
and returns a Sanctum bearer token plus the pharmacy code. The POS and rider app send both on every call.

**Tech Stack:** Laravel 13, Sanctum 4, Spatie permission 8, Pest 4 (SQLite in-memory; MySQL via
`phpunit.mysql.xml`), Nuxt 4 POS, Flutter rider app.

**Spec:** `docs/superpowers/specs/2026-12-15-multi-tenant-saas-design.md` (§4.1, §5.1–5.4, §10, §11)

**Later plans (each written when the previous one ships):** 2 platform API + console + plans/modules + `tenants:backup`/`tenants:export` ·
3 billing · 4 notifications + platform settings · 5 pharmacy billing page · 6 website/customer-app clients +
impersonation · 7 hosting and go-live.

## Global Constraints

- Migrations are additive; never edit or delete an existing migration's contents (moving files between folders is allowed, their names stay).
- Write tests for every rule that moves stock or money; run `php vendor/bin/pest` and `php vendor/bin/pint` before every commit (in `api/`).
- Never commit `.env`, SQLite databases, `vendor/`, `node_modules/` or build output; never print secrets.
- Commit titles are short and lower-case (`add tenant context`), ending with the `Co-Authored-By` line used in the history.
- Tenant database names are generated (`<prefix><id>`), never taken from input. Default prefix `ph_`.
- A phone or email belongs to one pharmacy on the whole platform. Clash message, exactly: `This phone/email is already registered on the platform; use another one.`
- Unknown login and wrong password: same message `These credentials do not match our records.`, same throttle.
- Phones are normalised with the existing `CustomerController::normalizePhone()` (11-digit `01XXXXXXXXX`); emails are trimmed and lower-cased. (The spec says `8801` form; the codebase's existing normaliser wins, so both sides agree.)
- Reserved codes (never a pharmacy code): `admin, www, api, app, mail, console, static, assets, cdn, help, support, status, billing`.
- Tenant statuses: `provisioning, trial, active, past_due, suspended, cancelled, provisioning_failed`.

## Review Focus

1. **A request with no tenant reaching tenant code**: any `/api/pos/v1`, `/api/rider/v1` or `/api/v1` route without a resolvable pharmacy must answer 404 `tenant_not_found`, never query a database. Test in Task 6.
2. **A token from pharmacy A sent with `X-Tenant: B`**: must be 401, never B's data and never A's. Test in Task 7.
3. **Cache or rate-limit keys colliding across pharmacies** (e.g. `storefront` caches, `settings` caches): pharmacy B must not read A's cached value. Test in Task 3.
4. **Editing a user's email/phone to one used elsewhere, or deleting/deactivating a user**: directory must refuse the clash and free the login on delete; a deactivated user can't sign in. Test in Task 5.
5. **`tenants:run` when one pharmacy's command throws**: the loop continues with the next pharmacy and exits non-zero at the end, naming the failed code. Test in Task 4.

---

### Task 1: Central connection, migration split and tenant models

**Files:**
- Create: `api/config/tenancy.php`
- Modify: `api/config/database.php` (add `central` and `tenant` connections), `api/config/cache.php`, `api/config/queue.php` (cache, jobs, failed jobs on `central`), `api/.env.example`, `api/phpunit.xml`, `api/phpunit.mysql.xml`
- Move (git mv, names unchanged): every file in `api/database/migrations/` → `api/database/migrations/tenant/`, except `0001_01_01_000001_create_cache_table.php` and `0001_01_01_000002_create_jobs_table.php` → `api/database/migrations/central/`
- Create: `api/database/migrations/central/2026_12_15_000100_create_tenancy_tables.php`
- Create: `api/app/Models/Central/Tenant.php`, `Domain.php`, `TenantLogin.php`
- Modify: `api/tests/TestCase.php`
- Test: `api/tests/Feature/Tenancy/CentralSchemaTest.php`

**Interfaces:**
- Produces: `config('tenancy.app_host')` (env `TENANCY_APP_HOST`, default `app.hivelabsbd.com`), `tenancy.admin_host` (`admin.hivelabsbd.com`), `tenancy.base_domain` (`hivelabsbd.com`), `tenancy.db_prefix` (`ph_`), `tenancy.reserved` (list above).
- Produces: connections `central` (env `CENTRAL_DB_*`, falls back to `DB_*`) and `tenant` (driver from `TENANT_DB_DRIVER`, default `mysql`; `database` filled at runtime). `DB_CONNECTION=tenant`.
- Produces: `Tenant` (`$connection = 'central'`; columns `id, code (unique), name, status, database, owner_name, owner_email, owner_phone, trial_ends_at, timestamps`; `scopeRunnable()` = status in `trial, active, past_due`), `Domain` (`host unique, tenant_id, is_primary`), `TenantLogin` (`login unique, tenant_id, kind ('staff'|'rider'), subject_id, active`). `Tenant::domains()`, `Tenant::logins()`.
- Produces: `TestCase::setUp()` migrates `central`, creates tenant `code='test'`, `database=':memory:'`, initialises it (Task 3 provides the context; until then set the default connection directly), and adds default header `X-Tenant: test`. `TestCase::migrateFreshUsing()` adds `--path=database/migrations/tenant`.

- [ ] **Step 1: Write `CentralSchemaTest`**: `it('keeps tenancy tables on central and pharmacy tables on tenant')` asserts `Schema::connection('central')->hasTable('tenants')`, `'domains'`, `'tenant_logins'`, `'cache'`, `'jobs'` are true and `Schema::connection('central')->hasTable('sales')` is false, while `Schema::hasTable('sales')` (default connection) is true; `it('refuses a duplicate tenant code')` expects `QueryException` on a second `Tenant::create(['code' => 'test', ...])`.
- [ ] **Step 2:** Run `php vendor/bin/pest tests/Feature/Tenancy/CentralSchemaTest.php` → FAIL (no `central` connection).
- [ ] **Step 3:** Add config, connections, move migrations, create the central migration and models, update `TestCase` and both phpunit files (`TENANT_DB_DRIVER=sqlite`, `CENTRAL_DB_CONNECTION=sqlite`, `CENTRAL_DB_DATABASE=:memory:`, `DB_CONNECTION=tenant`, `TENANCY_APP_HOST=localhost`; MySQL file: central `redpharma_pos_test_central`).
- [ ] **Step 4:** Run `php vendor/bin/pest` → all existing tests and the new ones PASS (the suite count before this task + 2).
- [ ] **Step 5:** Commit `add central database and tenant models`.

### Task 2: Tenant database drivers

**Files:**
- Create: `api/app/Tenancy/TenantDatabases.php` (interface), `api/app/Tenancy/MysqlTenantDatabases.php`, `api/app/Tenancy/SqliteTenantDatabases.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (bind by `config('database.connections.tenant.driver')`)
- Test: `api/tests/Feature/Tenancy/TenantDatabasesTest.php`

**Interfaces:**
- Produces: `TenantDatabases::create(string $name): void`, `drop(string $name): void`, `exists(string $name): bool`, `connectionName(string $name): string` (value to put in the `tenant` connection's `database`). MySQL: `CREATE DATABASE \`$name\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci` on `central`; names must match `/^[a-z0-9_]+$/` or throw `InvalidArgumentException`. SQLite: file `storage_path("tenants/{$name}.sqlite")`.

- [ ] **Step 1: Write tests** (driver from the running config): create → `exists` true; drop → false; `create('ph_1; DROP')` throws `InvalidArgumentException`; creating an existing name throws `RuntimeException('Tenant database already exists: ph_x')`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run on SQLite and `-c phpunit.mysql.xml` → PASS (test cleans up its databases in `afterEach`).
- [ ] **Step 5:** Commit `add tenant database drivers`.

### Task 3: TenantContext (database, cache, storage)

**Files:**
- Create: `api/app/Tenancy/TenantContext.php`, `api/app/helpers.php` (function `tenant(): ?Tenant`; autoload in `composer.json` `files`)
- Test: `api/tests/Feature/Tenancy/IsolationTest.php`

**Interfaces:**
- Consumes: `Tenant`, `TenantDatabases::connectionName()`.
- Produces (singleton): `initialize(Tenant $t): void`, `end(): void`, `current(): ?Tenant`, `run(Tenant $t, callable $fn): mixed` (initialises, runs, restores the previous tenant even on exception).
  - DB: sets `database.connections.tenant.database`, `DB::purge('tenant')` unless the value is unchanged (keeps the test `:memory:` DB), `DB::setDefaultConnection('tenant')`.
  - Cache: `cache.prefix` = `"t{$id}_"`, `Cache::forgetDriver()` + `Cache::clearResolvedInstances()`.
  - Storage: `local` root `storage_path("app/tenants/{$id}/private")`, `public` root `storage_path("app/public/tenants/{$id}")`, url `.../storage/tenants/{$id}`; `Storage::forgetDisk(['local','public'])`.
  - `end()` restores central prefix `central_`, sets `tenant` database to `null` and purges it, so a query with no tenant fails.

- [ ] **Step 1: Write `IsolationTest`** (in its own `uses(TestCase::class)` without `RefreshDatabase`; two tenants `a`, `b` provisioned on real driver databases via `TenantDatabases` + `migrate --database=tenant --path=database/migrations/tenant`):
  - `it('keeps rows apart')`: create `Product` named `Only-A` in `a`; in `b` `Product::where('name','Only-A')->exists()` is false.
  - `it('keeps cache apart')` with `cache.default = database` on central: `Cache::put('k','A')` in `a`; in `b` `Cache::get('k')` is null.
  - `it('keeps files apart')`: `Storage::disk('public')->put('x.txt','A')` in `a`; in `b` `Storage::disk('public')->exists('x.txt')` is false.
  - `it('fails loudly with no tenant')`: after `end()`, `Product::count()` throws `QueryException` or `InvalidArgumentException`.
  - `it('restores the previous tenant after run() throws')`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement; switch `TestCase` to `TenantContext::initialize`. **Step 4:** Full suite → PASS. **Step 5:** Commit `add tenant context`.

### Task 4: Queue awareness, provisioning and tenant commands

**Files:**
- Create: `api/app/Tenancy/TenantProvisioner.php`, `api/app/Console/Commands/TenantsCreate.php`, `TenantsMigrate.php`, `TenantsRun.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (queue hooks), `api/routes/console.php` (schedule through `tenants:run`)
- Test: `api/tests/Feature/Tenancy/ProvisioningTest.php`, `api/tests/Feature/Tenancy/TenantCommandsTest.php`

**Interfaces:**
- Produces: `Queue::createPayloadUsing` adds `tenant_id` when a tenant is current; `Queue::before` initialises that tenant (or `end()` when absent); `Queue::after`/`failing` call `end()`.
- Produces: `TenantProvisioner::provision(Tenant $t, array $owner): string` where `$owner = ['name','email'?,'phone'?]` (at least one of email/phone); returns the temporary password (12 chars). Steps: status `provisioning` → `database = prefix.id` → create DB → migrate tenant path → `DatabaseSeeder` → `User` with role `Admin`, `must_change_password = true`, username = code → `Integrations::save('storefront', ['siteName' => $t->name])` → status `active` (or `trial` when `trial_ends_at` set). Any exception: status `provisioning_failed`, rethrow; database left in place for inspection.
- Produces commands: `tenants:create {code} {name} {--owner-name=} {--owner-email=} {--owner-phone=} {--trial-days=}` (validates code `/^[a-z][a-z0-9-]{2,30}$/`, not reserved, unique; prints the temporary password once); `tenants:migrate {--tenant=*}` (each runnable or chosen tenant; stops at first failure, names it, exit 1); `tenants:run {cmd} {--tenant=*}` (runs an artisan command inside each runnable tenant; continues after failures; exit 1 listing failed codes).
- Schedule: `tenants:run loyalty:expire` daily 00:15, `tenants:run storefront:popularity` hourly (replacing the direct entries).

- [ ] **Step 1: Write tests:** provisioning creates a DB where `User::where('username','acme')->first()->hasRole('Admin')` and `must_change_password` is true; a failing seeder leaves status `provisioning_failed`; `tenants:create admin X` fails with `reserved`; a job dispatched inside tenant `a` and processed after `end()` runs in `a` (use `database` queue on central, run `queue:work --once`); `tenants:run` with a command that throws for tenant `a` still runs `b` and exits 1 with `a` in the output.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Full suite → PASS. **Step 5:** Commit `add tenant provisioning and commands`.

### Task 5: Login directory

**Files:**
- Create: `api/database/migrations/tenant/2026_12_15_000200_add_phone_to_users.php` (`phone` string(20) nullable unique)
- Create: `api/app/Tenancy/LoginDirectory.php`, `api/app/Observers/DirectoryObserver.php`
- Modify: `api/app/Models/User.php`, `api/app/Models/Rider.php` (observer), `api/app/Http/Controllers/Pos/AdminController.php` (accept `phone`; require email or phone), `api/app/Http/Controllers/Pos/OnlineOrderController.php` (rider save), POS user form `pos/app/pages/admin/` users page (phone field)
- Test: `api/tests/Feature/Tenancy/LoginDirectoryTest.php`

**Interfaces:**
- Produces: `LoginDirectory::normalize(string $login): ?string` (email → lower-case; else `normalizePhone`; else null); `assertAvailable(array $logins, string $kind, ?int $subjectId): void` throws `ValidationException` on field `login` with the exact clash message; `sync(User|Rider $m): void` (staff: email and phone; rider: phone, only when it has a password); `forget(User|Rider $m): void`; `find(string $login): ?TenantLogin`.
- Observer: `saving` → `assertAvailable` (field errors mapped to `email`/`phone`), `saved` → `sync`, `deleted` → `forget`; `is_active=false`/rider `status != active` → directory row `active=false`.

- [ ] **Step 1: Write tests:** user in tenant `a` with email `X@Shop.test` → `find('x@shop.test')` points at `a`; creating a user in `b` with that email → 422 with the exact clash message via `POST /api/pos/v1/admin/users`; same for phone `+8801712345678` vs `01712345678`; changing a's email frees the old one (b can now use it); deleting frees it; a rider without password isn't registered, with password is. `TenantProvisioner::provision()` puts the owner's email in the directory.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** Full suite → PASS. **Step 5:** Commit `add platform login directory`.

### Task 6: IdentifyTenant middleware

**Files:**
- Create: `api/app/Http/Middleware/IdentifyTenant.php`
- Modify: `api/bootstrap/app.php` (prepend to the `api` group; remove `statefulApi()`), `api/config/cors.php` (allow `X-Tenant`, `Authorization`)
- Test: `api/tests/Feature/Tenancy/IdentifyTenantTest.php`

**Interfaces:**
- Consumes: `Domain`, `Tenant`, `TenantContext`.
- Behaviour: host = `config('tenancy.app_host')` → tenant from `X-Tenant` (code); absent header → only `POST pos/v1/auth/login` and `POST rider/v1/login` pass through with no tenant; anything else 404 `{"message":"Pharmacy not found.","code":"tenant_not_found"}`. Any other host → `domains.host` (cached on central 60 s under `domain:{host}`); `X-Tenant` ignored there. Status `provisioning`/`provisioning_failed` → 503 `tenant_not_ready`; `cancelled` → 403 `tenant_cancelled`. (`suspended` read-only arrives in plan 3.) Calls `TenantContext::end()` in `terminate`.

- [ ] **Step 1: Write tests:** no header on app host → 404 `tenant_not_found` for `GET /api/pos/v1/me` and `GET /api/v1/products`; unknown code → 404; `cancelled` → 403; host `acme.hivelabsbd.com` with a `domains` row serves acme's catalogue even when sent `X-Tenant: test`; login route with no header does not 404.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** Full suite → PASS (TestCase already sends `X-Tenant: test`). **Step 5:** Commit `add tenant identification`.

### Task 7: Shared staff and rider login (API)

**Files:**
- Modify: `api/app/Http/Controllers/Pos/AuthController.php`, `api/app/Http/Controllers/Rider/RiderAppController.php`, `api/app/Services/RiderTracking.php`, `api/app/Http/Middleware/EnsureStaff.php` (require token ability `staff`)
- Modify tests: `api/tests/Feature/AuthTest.php`, `api/tests/Feature/RiderAppTest.php`
- Test: `api/tests/Feature/Tenancy/SharedLoginTest.php`

**Interfaces:**
- Consumes: `LoginDirectory::find()`, `TenantContext::initialize()`.
- Produces: `POST /api/pos/v1/auth/login {login, password, device_name?}` → `200 {token, tenant: {code, name}, user: <Present::me>}`; Sanctum token, ability `staff`, name `device_name ?? 'pos'`, expires after `config('sanctum.expiration')` = 720 minutes for staff tokens. Directory kind must be `staff`, directory and tenant DB user must be active. When a tenant is already resolved from the host, the directory's tenant must match, else the generic error. Throttle key `login|{normalized}|{ip}`, 5 per minute, on the central cache. `POST auth/logout` deletes the current token. `GET me` unchanged.
- Produces: `POST /api/rider/v1/login {phone, password, device_name?}` → existing envelope with `data.tenant = {code, name}` added; kind `rider`.

- [ ] **Step 1: Write `SharedLoginTest`:** staff of `a` signs in with email (no `X-Tenant`) → token + `tenant.code == 'a'`; the same with phone in `+880` form; then `GET /me` with token + `X-Tenant: a` → 200; with `X-Tenant: b` → 401; wrong password and unknown login give identical 422 bodies; 6th attempt → 429; disabled user → generic 422; a rider token can't call `/api/pos/v1/me` (403); rider login returns `tenant.code`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement; update `AuthTest`/`RiderAppTest` to the new login. **Step 4:** Full suite + MySQL suite → PASS. **Step 5:** Commit `sign staff and riders in through the platform directory`.

### Task 8: POS on the shared link

**Files:**
- Modify: `pos/nuxt.config.ts` (`apiBase: '/api/pos/v1'`), `pos/app/composables/useApi.ts` (drop CSRF cookie and `credentials`; send `Authorization: Bearer` and `X-Tenant` from the auth store; 401 → clear and go to `/login`), `pos/app/stores/auth.ts` (`login(login: string, password: string)` stores `token` and `tenant` in `sessionStorage` key `pos-auth`; `clear()` removes it; mock path unchanged), `pos/app/pages/login.vue` (one field labelled `Phone or email`, platform name instead of shop name before sign-in)
- Test: build + browser check (the POS has no unit tests)

**Interfaces:**
- Consumes: Task 7 login response.
- Produces: `useAuthStore().tenant: { code: string; name: string } | null`, `token: string | null`.

- [ ] **Step 1:** Implement. **Step 2:** Run `npm run build` in `pos/` → exits 0.
- [ ] **Step 3:** With the API on `:8000` (a local tenant provisioned by `tenants:create`, `TENANCY_APP_HOST=localhost`), open the POS with the preview tools, sign in with the owner's email, confirm the dashboard loads and requests carry `X-Tenant`; sign in in a second tab as another pharmacy and confirm each tab shows only its own products.
- [ ] **Step 4:** Commit `move the pos to the shared sign-in`.

### Task 9: Rider app on the shared link

**Files:**
- Modify: `rider-app/lib/config/api_config.dart` (default `https://app.hivelabsbd.com/api`), `rider-app/lib/api/api_client.dart` (send `X-Tenant` when set), `rider-app/lib/providers/auth_provider.dart` (store `tenant.code` with the token in secure storage; clear on logout), `rider-app/test/models_test.dart`
- Modify: `app/lib/constants/api_endpoints.dart` (remove the `api.redpharmabd.com` default; read `--dart-define=API_BASE_URL`, no default host: the white-label build script in plan 6 supplies it)

**Interfaces:**
- Consumes: rider login `data.tenant.code`.

- [ ] **Step 1: Write test:** `ApiClient` with tenant `acme` adds header `X-Tenant: acme` to a request (inject `MockClient` from `package:http/testing.dart`; add an optional `http.Client` constructor parameter if `ApiClient` has none).
- [ ] **Step 2:** `flutter test` → FAIL. **Step 3:** Implement. **Step 4:** `flutter test` → PASS (if Flutter isn't installed on this machine, say so in the hand-off and leave the step open).
- [ ] **Step 5:** Commit `send the pharmacy code from the rider app`.

### Task 10: Docs and hand-off

**Files:**
- Modify: `api/README.md` (new "Tenancy" section: env keys, `migrate --database=central --path=database/migrations/central`, `tenants:create`, `tenants:migrate`, `tenants:run`, local dev with `TENANCY_APP_HOST=localhost`), `HANDOFF.md` (§0: plan 1 done, how to run, next = plan 2; remove the Red Pharma cutover as the next task)

- [ ] **Step 1:** Write the docs. **Step 2:** `php vendor/bin/pest` and `-c phpunit.mysql.xml` → PASS; record the counts in `HANDOFF.md`. **Step 3:** Commit `document tenancy`.
