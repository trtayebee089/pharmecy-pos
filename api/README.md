# Red Pharma API

Centralized Laravel 13 API for the rebuilt Red Pharma system. The Nuxt POS (`../pos`)
talks to `/api/pos/v1` with Sanctum SPA cookie auth. The design is in
`../docs/rebuild/` (architecture, database design, data migration plan).

## What is implemented

| Area | Endpoints | Notes |
|---|---|---|
| Auth | `POST auth/login`, `POST auth/logout`, `GET me`, `PUT me/password` | Username login, 5 attempts/min lockout, audit log, session cookie only (no tokens in the browser) |
| Catalog | `GET catalog/products/search`, `GET catalog/products`, `GET catalog/products/{id}` | Units with current retail price, sellable batches in FEFO order, sellable stock; `includeExpired=1` on search and show lists every batch on hand (expired too) for users who return, adjust, count or transfer stock |
| Products (writes) | `POST catalog/products`, `PUT catalog/products/{id}`, `GET catalog/products/{id}/form`, `POST catalog/products/{id}/deactivate`, `/duplicate`, `POST catalog/products/import` (Idempotency-Key on the last three) | Unique SKU (deactivated products keep theirs); exactly one base unit, one unit per code and per factor, prices > 0; barcodes unique across products; one sale and one purchase default; units used on sales or purchases keep their factor and cannot be removed; retail and wholesale prices are versioned, changing an existing price needs `products.price`; never deleted, only deactivated; duplicate = inactive copy (`SKU-C`, no barcodes); CSV import is all or nothing, new SKUs only, generic/manufacturer/dosage form matched by name or created |
| Catalog masters | `GET catalog/lookups`, `GET/POST catalog/{generics,manufacturers,dosage-forms,categories}`, `GET/PUT/DELETE catalog/{type}/{id}` | Unique names; writes need `catalog.manage`; a master used by products cannot be deleted (deactivate it: hidden from product forms, kept on products); categories nest with a path (`Medicine › Antibiotics`) and refuse cycles; lookups list active masters only |
| Customers | `GET customers`, `GET customers/lookup`, `POST customers` | Unique normalised BD mobile number, due balance from the ledger |
| Customer accounts | `GET/PUT customers/{id}`, `POST customers/{id}/deactivate` (Idempotency-Key) | Profile with visits, spend, purchases and running ledger; edit keeps a unique normalised phone and an existing group; the walk-in customer cannot be edited or deactivated; a customer who owes cannot be deactivated |
| Due collection | `GET customers/due`, `GET customers/{id}/open-invoices`, `POST customers/{id}/payments` (Idempotency-Key), `POST customers/{id}/due-reminders` | Amount at most the ledger due; allocations only to the customer's open invoices, each at most its due; unallocated money only for debt not on an invoice (opening balance); incoming payment `PAY-` with account transaction and ledger credit, attached to the collector's open register; a sale with a later collection can no longer be voided. Reminders answer 503 until an SMS gateway exists |
| Customer groups | `GET/POST customer-groups`, `GET/PUT/DELETE customer-groups/{id}` | Unique name, discount 0–100 %, notes; writes need `customer_groups.manage` (not given to cashiers); a group with customers cannot be deleted |
| Sales | `POST sales` (Idempotency-Key), `GET sales`, `GET sales/{id}` | Server pricing, customer group discount (the larger of group and manual line discount; only a manual discount above the group one is checked against the role limit; not on custom items; recorded on the sale), role discount limits, FEFO allocation under lock, expired stock never sold, payments, account and customer ledgers |
| Held sales | `GET sales/held`, `POST sales/held` (Idempotency-Key), `POST sales/held/{number}/resume` (Idempotency-Key), `DELETE sales/held/{number}` | Cart parked on the server (`H-DHK1-2026-00001`), any counter of the warehouse can resume it; no stock reserved, no money, prices never stored (list totals and resumed lines use current prices and sellable batches; inactive products are dropped and reported); resumed or discarded once under a row lock; kept on record |
| Voids | `POST sales/{id}/void` | Whole sale, reason required, only while its register session is open (or same day without a session) and before any return; stock, payments and ledger reversed, invoice kept as void |
| Returns | `POST sales/{id}/returns` (Idempotency-Key), `GET sales/returns` | Per sold batch, never more than sold minus returned; refund includes the order-discount share; restock to the same batch or write off; refund as cash, bKash or customer credit |
| Cash register | `GET cash-registers`, `GET/POST cash-registers/sessions`, `POST sessions/{id}/movements` (Idempotency-Key), `POST sessions/{id}/close` | One open session per register and per cashier; sales, payments and refunds attach to the cashier's open session; expected cash = float + cash sales − cash refunds + cash in − cash out |
| Purchases | `GET purchases`, `GET purchases/{id}`, `POST purchases`, `POST purchases/{id}/payments`, `/void`, `/duplicate` (POSTs take an Idempotency-Key) | `received`: batches + stock movements at landed cost, supplier ledger, optional payment and retail price update; `ordered`: purchase order (shown as draft), no stock or money; receiving with `orderId` closes the order; void only while the received stock is unsold, unpaid and not returned (otherwise a purchase return); duplicate copies as a new order; `due = total − paid − returned` |
| Purchase orders (planning) | `GET purchase-orders/companies`, `GET purchase-orders/report`, `POST purchase-orders/forecast`, `GET/POST purchase-orders/drafts`, `GET/PUT/DELETE purchase-orders/drafts/{id}`, `POST drafts/{id}/purchase` (Idempotency-Key), `POST purchase-orders/ai-runs`, `POST ai-runs/{id}/process` | Per company (manufacturer) and warehouse: pieces sold net of returns, sellable stock, unit ladder, last landed cost per piece. Forecast is statistical, not an external AI: 28-day daily rate × 7-day trend (±50 %), 21 days of cover, confidence from days with sales. One open draft per company/date/warehouse (`POD-`), no stock or money; converting creates an ordered purchase (`PO-`) in the largest unit that fits, once. Batch runs draft every company that needs an order, 3 per request. Needs `reorder.manage` (+ `purchases.create` to convert) |
| Purchase returns | `GET purchase-returns`, `POST purchase-returns`, `POST purchase-returns/{id}/void` (POSTs take an Idempotency-Key) | Per batch, expired stock included, never more than the batch holds in the warehouse; priced at the batch cost (client cost ignored); a batch bought from other suppliers only is refused (opening stock may go to any supplier); supplier ledger debited; settlement `reduce_due` lowers the source invoice, then the oldest open invoices, the rest stays as supplier credit; `refund` records an incoming payment so the balance is unchanged; void restocks the batches and reverses the ledger, invoice reductions or refund. Number `PR-DHK1-2026-00001`; permission `purchase_returns.create` |
| Suppliers | `GET/POST suppliers`, `GET/PUT/DELETE suppliers/{id}`, `GET suppliers/lookup`, `GET suppliers/{id}/ledger`, `POST suppliers/{id}/payments` (Idempotency-Key) | Balance from the supplier ledger; account payments are allocated to the oldest open invoices; suppliers with purchases are deactivated instead of deleted |
| Inventory views | `GET inventory/stock`, `GET inventory/stock/summary`, `GET inventory/batches` | Per warehouse (`warehouse_id`, default the user's): sellable and expired pieces, value of sellable stock at batch cost, low/out/expiring status and filters; batch list by expiry (`within=expired|30|90|0`) |
| Adjustments | `GET/POST inventory/adjustments`, `POST inventory/adjustments/{id}/void` (POSTs take an Idempotency-Key) | Per batch with a reason and note: damage/lost out, found in, correction either way, expiry write-off only from expired batches; out never exceeds the batch; in at batch cost; void reverses (refused if added stock was since used). Number `ADJ-` |
| Stock counts | `GET/POST inventory/counts`, `GET inventory/counts/{id}`, `PUT counts/{id}/lines`, `POST counts/{id}/post` (Idempotency-Key), `POST counts/{id}/cancel` | Scope all / dosage form / manufacturer / category (by name); lists batches on hand; posting compares each counted line with the system quantity at posting time and posts `count` movements; uncounted lines unchanged. Number `SC-` |
| Transfers | `GET/POST inventory/transfers`, `POST transfers/{id}/receive`, `/void` (POSTs take an Idempotency-Key) | Sellable batches only; send = `transfer_out` (in transit), receive at the destination at the same cost (destination staff only), void only in transit (back to source). Number `TR-` |
| Finance | `GET/POST finance/accounts`, `PUT accounts/{id}`, `POST accounts/{id}/activate|deactivate|default`, `GET accounts/{id}/statement`, `GET/POST finance/money-transfers`, `POST money-transfers/{id}/void`, `GET/POST finance/expenses|incomes`, `POST {id}/void`, `POST/GET {id}/attachment`, `finance/expense-categories|income-categories` (CRUD), `GET finance/balance-sheet` | Balances are derived (opening + Σ in − Σ out of account transactions). Opening balance locked once used; deactivate only at zero balance, not the default, no active payment method on it. Transfers and expenses never overdraw the source (checked against the current balance); voids reverse and never pull money an account no longer holds. Attachments are private files (PDF/image ≤ 5 MB) served by a 5-minute signed link. Balance sheet: account balances by type, inventory at cost from the stock history (expired excluded), customer receivables/credit, supplier payables/advances, opening capital + balancing retained earnings; P&L month to date (sales, returns, COGS net of restocked returns, expenses, income). Numbers `MT-`, `EXP-`, `INC-` |
| Reports | `GET reports/{sales,profit,billers,custom-products,stock,expiry,purchases,customers,customer,suppliers,payments,cashiers}`, `GET reports/monthly-summary`, `GET reports/options`, `GET billers` | `ReportResult` (kpis, series, columns, rows, totals) for the selected `warehouse_id` or every warehouse the user can access; `from`/`to` inclusive; empty filter = all. Revenue = completed sales (voids excluded), COGS = batch cost recorded on the sale, expenses/income = posted finance entries, balances from the ledgers. A biller is the branch (warehouse). Each report keeps its menu permission (`reports.sales`, `reports.profit`, …) |
| Loyalty | `GET loyalty/wallets`, `GET loyalty/wallets/{customer}/ledger`, `POST loyalty/wallets/{customer}/adjustments` (Idempotency-Key), `GET/POST/PUT/DELETE loyalty/campaigns`, `GET loyalty/membership-plans`, `PUT/DELETE loyalty/membership-plans/{plan}`, `GET loyalty/members`, `POST loyalty/customers/{customer}/membership`, `POST loyalty/members/{member}/{renew,plan,cancel}`, `GET/PUT settings/reward-points` | Points earn on sales and pay as the `points` payment method (rules in `LoyaltySettings`, see HANDOFF §3); voids and returns reverse them; tiers upgrade automatically by annual spend; `loyalty:expire` runs daily. `loyalty.view` / `loyalty.manage`; changing the rules needs `settings.manage` |
| Online orders & delivery | `GET/POST orders`, `GET orders/{id}`, `POST orders/{id}/status`, `POST orders/{id}/rider` (POSTs take an Idempotency-Key), `GET/PUT orders/settings`, `GET/POST/PUT/DELETE delivery/riders`, `POST delivery/riders/{id}/handover`, `GET delivery/riders/{id}/cash`, `GET/POST/PUT/DELETE delivery/zones` | Phone orders priced on the server with zone shipping; stock taken once at confirm (FEFO from the online branch) and put back on cancel; COD held by the rider until handover into Cash in hand (see HANDOFF §3). `orders.view` / `orders.fulfil`, `riders.manage`, `zones.manage` |
| HR & payroll | `GET/POST/PUT hr/employees`, `hr/departments`, `hr/designations`, `hr/holidays` (+ DELETE for the last three), `GET/POST hr/attendance`, `GET hr/attendance/month`, `GET/PUT hr/settings`, `GET/POST hr/payroll-runs`, `GET/DELETE hr/payroll-runs/{id}`, `POST hr/payroll-runs/{id}/{approve,pay}`, `PUT hr/payroll-runs/{id}/payslips/{payslip}`, `GET/POST hr/salary-advances`, `POST hr/salary-advances/{id}/{recoveries,void}`, `GET finance/accounts/payout` | Absence = basic ÷ 30 per absent day; weekly off days, late rule and advance recovery are admin settings; paying posts the net per payslip, one salary expense for what was earned and the advance recoveries (see HANDOFF §3). `hr.view`, `hr.manage`, `hr.attendance`, `hr.payroll` |
| Administration | `GET/POST admin/users`, `PUT admin/users/{id}`, `POST admin/users/{id}/{enable,disable,password-reset}`, `GET/POST admin/roles`, `PUT admin/roles/{id}`, `PUT admin/roles/{id}/details`, `DELETE admin/roles/{id}`, `GET/POST/PUT/DELETE admin/warehouses`, `GET/PUT admin/settings/pos` (general), `GET/PUT settings/pos`, `POST settings/printers/{id}/test`, `GET/PUT me/profile` | Admins only (`roles.manage`) for users and roles; temporary passwords are emailed and must be changed (`password.fresh` middleware); general settings drive rounding and the expired/negative stock switches (see HANDOFF §3). `users.view`, `warehouses.manage`, `settings.manage` |
| Dashboard | `GET dashboard/summary` | Live figures from sales, ledgers and stock |

Not yet built (the POS still uses its mock layer for these):
the inventory reorder suggestions screen (`/reorder/*`) and voiding a sale return.

## Customer API (website and Android app)

Routes: `routes/customer.php`. Bearer tokens (Sanctum, ability `customer`, 30 days); the staff `pos/v1` group
refuses customer tokens (`staff` middleware) and customer routes refuse staff sessions (`customer` middleware).
Every customer route answers JSON even without an `Accept` header (`ForceJson`), and money stays a JSON float
(`60.0`, `JSON_PRESERVE_ZERO_FRACTION`) because the app assigns some values straight into a Dart `double`.

| Area | `/api/v1` endpoints | Notes |
|---|---|---|
| Account | `POST customer/{register,login,forgot-password,reset-password}`, `GET/PUT customer/profile`, `PUT customer/password`, `POST customer/{logout,logout-all,account-removal-request}` | Sign in with phone or email + password (min 8, letters and numbers). Registering an existing phone or email is refused (no account takeover). Reset: 6-digit code to the account's email, 15 min, 5 tries, 60 s between codes, same answer for unknown accounts; a reset signs out every device. Changing the password needs the current one. The phone cannot be changed online. Throttled per IP and per account |
| Catalogue | `GET categories`, `GET categories/{slug}` (`data` + top-level `products` paginator), `GET products` (`category`, `search`, `sort`, `price=a-b`, `in_stock`, `prescription_required`, `page`, `per_page` ≤ 60), `GET products/{featured,best-selling}`, `GET products/suggestions?query=`, `GET products/{slug or id}`, `GET shipping-zones` | Active products with a retail price for one piece; `price`, `stock` and order quantities are **per piece** (`unit` = the piece label, `pack` = how it is usually sold); stock = sellable (active, not expired) batches at the online branch |
| Orders | `POST checkout` (optional bearer, `Idempotency-Key`), `GET orders`, `GET orders/{number}`, `POST orders/{number}/reorder`, `GET tracking/{code}` | Through `OnlineOrders::place`: server prices, zone shipping, stock check, cash on delivery. A signed-in customer gets the customer discount (group / membership per the reward settings) and may redeem `reward_points`; a guest gets neither, even with an existing customer's phone (the order is linked to that customer, nothing else). A new guest may leave an email to set a password later. Orders are addressed by number and only the owner sees them; tracking by the random `RP…` code shows status only (no name, phone or address). Same key + same phone returns the first order |
| Rewards & membership | `GET customer/rewards`, `GET customer/rewards/transactions`, `POST customer/rewards/quote`, `GET customer/membership` (+ `/progress`), `GET customer/membership/history`, `POST customer/membership/renew` | Quote only checks the rules; points leave the wallet when the order is placed and come back if it is cancelled. Renewal answers 422: the fee is paid at a branch |

**Legacy paths for the installed Android app** (`LegacyAppController`, remove when old installs have aged out):
`customer/{login,register,profile,profile/update,profile/update-password,forget-password,verify-otp,logout,orders,orders/{id}}`,
`orders/{id}/reorder`, `categories(/{slug})`, `products/{featured,best-selling,suggestions,{slug}}`, `search/{q}`,
`shipping-zones`, `checkout`, `reward/{profile,transactions,redeem}`. Same services and rules, old response shapes
(see `tests/Feature/LegacyAppApiTest.php`). Differences: the old checkout sends no delivery area, so the zone is
matched by the shipping rate (preferring the district named in the address); client prices, discount and `user_id`
in the old body are ignored; a guest no longer gets the 5 % the old app shows (the confirmation shows the real
total); the old password change sends no current password, so it is accepted on that path only and signs out every
other device.

## Rider app and live tracking

Routes: `routes/rider.php` (`/api/rider/v1`, Sanctum bearer, ability `rider`; `EnsureRider`). Riders sign in with
phone + password set in Delivery › Riders, report positions while on duty, and mark orders picked up / delivered
(same COD booking as staff). Customers send a map pin at checkout and poll `v1/orders/{number}/live` or
`v1/tracking/{code}/live` for the rider position and arrival time (`RiderTracking`: Google Routes API with the Maps
server key, else a distance estimate). Staff: `delivery/live`, `orders/{id}/route`, branch latitude/longitude,
Integrations › Maps. Full contract: `../docs/rider-app-and-live-tracking.md`.

## Integrations (email, SMS, tracking, payments, couriers, website)

Administration › Integrations in the POS (`settings.manage`), API `GET admin/integrations`, `PUT admin/integrations/{group}`
(`App\Services\Integrations`). One `settings` row per group (`integration.<group>`). **Secrets are encrypted with
APP_KEY and write-only**: the API answers `<name>Set: true` instead of the value; send a value to replace it, nothing
to keep it, or list it in `clear` to remove it. Changing APP_KEY means entering the secrets again.

| Group | What it does |
|---|---|
| `mail` | SMTP server applied when Laravel first sends mail (`MailSettings`); off = the `.env` mailer. `POST admin/integrations/mail/test` |
| `sms` | Any HTTP gateway (`SmsGateway`): method, URL, form / JSON / query body, parameters and headers with `{to} {message} {sender} {api_key} {api_secret} {basic_auth}`, success text. Presets: BulkSMSBD, sms.net.bd, REVE, Twilio. Every attempt in `sms_messages`. Used by due reminders and (switch) order-update SMS (`OrderNotifier`). `POST admin/integrations/sms/test` |
| `tracking` | Public ids for the website (GTM, Meta Pixel, GA4, Google Ads + purchase label) via `GET v1/site-config`; server-side Purchase to the Facebook Conversions API and GA4 Measurement Protocol after the checkout response (`ConversionTracker`), same event id as the browser |
| `feed` | `GET /api/feeds/products.xml` (RSS + `g:` for Facebook / Google Merchant Center) and `.csv`; per-piece price, online stock; prescription medicines only when included; optional `?token=`; cached 30 min |
| `sslcommerz`, `bkash` | Online payment (`OnlinePayments`, `Payments\SslCommerz`, `Payments\Bkash`), sandbox switch |
| `steadfast`, `pathao` | "Send to courier" (`CourierBookings`, `Couriers\*`), webhooks `POST /api/webhooks/{steadfast,pathao}` |
| `storefront` | Shop name, website address (payment returns), contacts, social links, search title/description, top bar text, cash on delivery on/off |

**Website banners** (`admin/banners`, multipart, `StorefrontBanners`): `hero` banners (wide, 1600 × 533, optional phone
image 800 × 800; several rotate) and `tile` banners (800 × 500; the first three show under the hero), with link,
optional text, schedule and order. Public in `v1/site-config` → `banners.{hero,tiles}`. Needs `php artisan storage:link`.

**Online payment flow**: checkout with `payment_method` `sslcommerz` / `bkash` places the order with
`payment_status = pending` and returns `payment.redirect_url`. SSLCommerz returns to `v1/payments/sslcommerz/{success|fail|cancel}`
and calls `v1/payments/sslcommerz/ipn`; bKash returns to `v1/payments/bkash/callback`. A payment counts only after the
gateway's own check (SSLCommerz validation API / bKash execute) for the exact amount; then the browser goes to the
website's `/order-confirmation/{number}?payment=paid|failed|cancelled`. Staff cannot confirm a pending order; at confirm
the online payment is posted to the sale (methods `sslcommerz` → account SSLCZ, `bkash` → BKASH) and the rider collects
nothing. Customers retry with `v1/payments/start` or switch to cash with `v1/payments/cod` (by tracking code). A paid order
that is cancelled shows `refund_due` (refund in the gateway panel).

**Couriers**: `POST orders/{id}/courier` (`courier`, Pathao `city_id`/`zone_id`/`area_id`, `note`) on a confirmed or
packed order books the parcel for the COD amount and moves the order to in transit (no rider). Pathao's places
(`GET orders/couriers/pathao/places`) are remembered on the delivery zone. Status by webhook (Steadfast: `Authorization:
Bearer <webhook token>`; Pathao: `X-PATHAO-Signature: <webhook secret>`, answered 202 with Pathao's integration header)
or `POST orders/{id}/courier/refresh`; "delivered" closes the order and books the cash to "Courier COD receivable"
(method `courier_cod`); returns and cancellations are noted for staff.

**Rate limits** are named limiters (`AppServiceProvider`): `customer-api` 180/min, `customer-auth` 20, `checkout` 10,
`order-tracking` 30, `feeds` 30, `staff-login` 20, `integration-tests` 10, each counted separately.

## Tenancy (one database per pharmacy)

Every pharmacy is a tenant with its own database. The platform's own tables live
in the **central** database: `tenants`, `domains`, `tenant_logins` (the sign-in
directory), plus cache, jobs and failed jobs. Migrations are split the same way:
`database/migrations/central` and `database/migrations/tenant`.

**How a request finds its pharmacy** (`App\Http\Middleware\IdentifyTenant`):

- On the shared API host (`TENANCY_APP_HOST`, `pharnix-api.hivelabsbd.com`), the POS
  (served at `TENANCY_POS_HOST`, `pharnix.hivelabsbd.com`) and the rider app send the
  pharmacy code as the `X-Tenant` header. Before sign-in
  only `POST api/pos/v1/auth/login` and `POST api/rider/v1/login` pass without one.
- On any other host (`<code>.hivelabsbd.com` or a pharmacy's own domain), the
  host is looked up in `domains`.
- Unknown pharmacy → 404 `tenant_not_found`; cancelled → 403 `tenant_cancelled`;
  still provisioning or failed → 503 `tenant_not_ready`.

**Sign-in.** Staff and riders sign in with phone or email only. The login must be
unique on the whole platform (`tenant_logins`, kept in step by an observer on
`User` and `Rider`). The answer carries a bearer token (`staff` ability, 12 hours)
and `tenant: {code, name}`. A token from one pharmacy is refused (401) by every
other pharmacy.

**Isolation inside a request.** `TenantContext` switches the `tenant` connection,
prefixes cache keys (`t{id}_`) and rate-limit keys (`t{id}:`), points the `local`
and `public` disks at `storage/app/tenants/{id}`, and sets the URL origin to the
pharmacy's primary domain. Queued jobs carry `tenant_id` and run inside their
pharmacy.

Env keys (see `.env.example`): `DB_CONNECTION=tenant`, `TENANT_DB_DRIVER`,
`CENTRAL_DB_CONNECTION`, `CENTRAL_DB_DATABASE`, `TENANCY_APP_HOST`,
`TENANCY_POS_HOST`, `TENANCY_ADMIN_HOST`, `TENANCY_BASE_DOMAIN`, `TENANCY_DB_PREFIX`
(default `ph_`). The POS origin (`https://pharnix.hivelabsbd.com`) goes in
`CORS_ALLOWED_ORIGINS`. Pharmacy codes never take a platform host's name (`pharnix`,
`pharnix-api`, `admin`…), since each pharmacy's site is `<code>.hivelabsbd.com`.
On MySQL the API's database user needs `CREATE` and `DROP` on `ph_%` databases to
provision pharmacies.

```bash
# Central tables. ALWAYS pass --path: without it the tenant migrations would run into the central database.
php artisan migrate --database=central --path=database/migrations/central

# New pharmacy: domain <code>.<base domain>, database ph_<id>, migrations, seed, MAIN branch, owner account.
# Prints the owner's temporary password once (they must change it at first sign-in).
php artisan tenants:create acme "Acme Pharmacy" --owner-name="Owner" --owner-email=owner@acme.test --trial-days=14

php artisan tenants:migrate                       # tenant migrations in every pharmacy (stops at the first failure)
php artisan tenants:run loyalty:expire            # any command in every runnable pharmacy (keeps going, lists failures)
php artisan tenants:run storefront:popularity --tenant=acme
```

The scheduler already runs `loyalty:expire` (daily 00:15) and
`storefront:popularity` (hourly) through `tenants:run`.

**Local development.** Set `TENANCY_APP_HOST=localhost` so `http://localhost:8000`
acts as the shared link, create one or two pharmacies with `tenants:create`, and
sign in to the POS with the owner's email. On SQLite, pharmacy databases are files
in `storage/tenants/` (ignored by git).

**Tests.** `tests/Feature` runs in one in-memory pharmacy (`test`, header
`X-Tenant: test`). `tests/Tenancy` provisions real per-pharmacy SQLite files to
prove isolation (`php vendor/bin/pest --testsuite=Tenancy`). The MySQL suite
(`-c phpunit.mysql.xml`) also needs a `redpharma_pos_test_central` database the
test user can use.

## Local development (Windows)

Herd's PHP 8.4 is used with a cleaned php.ini kept outside the repo
(`../../.php84/`): Herd's own ini loads a missing `dump-loader.php`, which breaks
Composer and artisan.

```bash
export PATH="/d/01 REDPHARMA/00 CODEBASE/.php84:$PATH"   # php + composer wrappers
cp .env.example .env && php artisan key:generate           # first time only
php artisan migrate:fresh --seed --seeder=DemoSeeder       # demo catalogue, stock and users
php vendor/bin/pest                                        # test suite (in-memory SQLite, fast)
php vendor/bin/pest -c phpunit.mysql.xml                   # same suite on MySQL/MariaDB
```

### Database (MySQL / MariaDB)

The app database is MySQL 8 or MariaDB 10.11+ (utf8mb4, `utf8mb4_unicode_ci`).
Create the app and test databases and a local user once, then put the password
in `.env` (`DB_PASSWORD`):

```sql
CREATE DATABASE redpharma_pos      CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE redpharma_pos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'redpharma'@'localhost' IDENTIFIED BY '<password>';
CREATE USER 'redpharma'@'127.0.0.1' IDENTIFIED BY '<password>';
GRANT ALL PRIVILEGES ON redpharma_pos.*      TO 'redpharma'@'localhost', 'redpharma'@'127.0.0.1';
GRANT ALL PRIVILEGES ON redpharma_pos_test.* TO 'redpharma'@'localhost', 'redpharma'@'127.0.0.1';
```

`phpunit.mysql.xml` always targets `redpharma_pos_test` (tests wipe it), never the
app database. MySQL notes for new code:

- Identifiers are limited to 64 characters: give composite indexes an explicit
  name when `table_col1_col2_..._index` would be longer.
- `SUM()` of an integer column comes back as a DECIMAL string: cast aggregates
  (`(int)`, `(float)`, `SaleService::paisa()`) before using or returning them.

The API dev server runs from the launch config `redpharma-api`
(`../../.php84/serve-api.cmd`, http://localhost:8000). Demo logins are listed in
`database/seeders/DemoSeeder.php`; in production `DemoSeeder` refuses every pharmacy except the one coded `demo`, where it adds no sign-ins or real phone numbers.
`DatabaseSeeder` only creates reference data (roles, permissions, payment
methods, price lists, the walk-in customer).

In the POS `.env`, `NUXT_PUBLIC_LIVE_DOMAINS=auth,catalog,customers,sales,dashboard,registers,purchases`
sends those domains to this API while the rest of the UI stays on mocks.

## Legacy data migration (`legacy:migrate`)

Imports the legacy POS database into this schema: full history as read-only
legacy documents plus opening balances at cutover. Plan and mapping:
`../docs/rebuild/data-migration-plan.md` (§7 is the implementation);
code: `app/Etl/Legacy` (one class per step).

1. Load the legacy dump into its own database (never the app database) and give
   the app user SELECT on it only:

   ```sql
   CREATE DATABASE redpharma_legacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   -- mysql -u root redpharma_legacy < siteunkp_redpharmabd_pos_db.sql
   GRANT SELECT ON redpharma_legacy.* TO 'redpharma'@'localhost', 'redpharma'@'127.0.0.1';
   ```

   The `legacy` connection reads `LEGACY_DB_HOST/PORT/DATABASE/USERNAME/PASSWORD`
   (defaults: the app's host and user, database `redpharma_legacy`).
2. Run on an **empty, migrated and seeded** target (the command refuses otherwise):

   ```bash
   php artisan migrate:fresh --seed
   php artisan legacy:migrate --cutover-date=2026-12-01 [--warehouse-code=DHK1] [--stock-source=products|warehouse]
   ```

   Rehearse on a separate database first (e.g. `DB_DATABASE=redpharma_migration`).
   Each step is one transaction. Speed depends on the database server: XAMPP's
   defaults (16 MB buffer pool, 5 MB redo log) manage about 1,000 rows/s, so a full
   run takes 30–40 minutes; `SET GLOBAL innodb_buffer_pool_size = 1073741824` (as
   root, not persisted) or a tuned server is much faster.
3. Review `storage/app/private/etl/legacy-migration-*.md` (row counts, monthly
   sales totals, payments, dues, points, stock, link checks that must be 0) and
   the `etl_rejects` table. Then enter the confirmed cash/bank balances
   (Finance › Accounts) and the reward rule (Administration › Reward points),
   and count stock to give the LEGACY batches real batch numbers and expiry dates.

Legacy documents (`is_legacy`, `source_type = legacy`, or listed in
`legacy_id_map`) posted no stock, ledger or account entries, so purchases,
expenses, adjustments and purchase returns imported from legacy cannot be
voided. Legacy sales can still be returned (into the product's LEGACY batch).
The report and `etl_rejects` contain customer data: keep them on the server.

## Rules the code relies on

- Stock changes only through `App\Services\StockLedger` (append-only movements plus a locked balance per warehouse and batch).
- Money is computed in integer paisa and stored as DECIMAL.
- Documents are numbered per type, warehouse and year (`S-DHK1-2026-00001`) under a row lock.
- Every POS route checks a permission from `config/pos.php`; Admin passes all checks.
