# Red Pharma rebuild: handoff

Status as of **26 Nov 2026** on `main`, last feature: legacy data migration (see §0)
(everything pushed to `origin` = github.com/trtayebee089/pharmecy-pos).

Read this file first on a new device or in a new AI session. It carries the
decisions, rules and state that are not obvious from the code.

---

## 0. Continue here: multi-tenant SaaS (15 Dec 2026)

The system is becoming a multi-tenant SaaS on `*.hivelabsbd.com`: one database per
pharmacy, every pharmacy's staff on the one shared POS **Pharnix**
(`https://pharnix.hivelabsbd.com`, API `https://pharnix-api.hivelabsbd.com`, also used by
the rider app), and a superadmin console for plans, subscriptions, billing
and platform settings. There is **no Red Pharma tenant** any more: Red Pharma was a
former customer, and its cutover is no longer planned.

- Design: `docs/superpowers/specs/2026-12-15-multi-tenant-saas-design.md`
- Plan 1 of 7 (**done**, branch `feature/multi-tenant-saas`):
  `docs/superpowers/plans/2026-12-15-tenancy-core-and-shared-login.md`.
  Tenancy core (central/tenant databases, `IdentifyTenant`, `TenantContext`,
  provisioning, `tenants:*` commands), the platform sign-in directory, staff and
  riders signing in with phone or email at the shared link, the POS on bearer
  tokens with `X-Tenant`, and the rider app sending the pharmacy code.
- How to run it locally: `api/README.md` › "Tenancy".
- Tests: `php vendor/bin/pest` → **316 passing** (SQLite). The MySQL suite was not
  run: the local `redpharma` user has no rights on `redpharma_pos_test_central`
  (grant it, then `php vendor/bin/pest -c phpunit.mysql.xml`).
  Rider app: `flutter test` → 9 passing.
- **Next: plan 2** (superadmin console and platform database), then plans 3–7 as
  listed in the design (plans and modules, billing and invoicing, notifications,
  platform settings, customer apps per pharmacy).

The customer app (`app/`) no longer has a built-in API host: build each pharmacy's
app with `--dart-define=API_BASE_URL=https://<code>.hivelabsbd.com/api`.

## 0a. Earlier: after the office PC (25 Nov 2026 evening)

The office PC built **Loyalty**, **Online orders & delivery**, **HR & payroll** and **Administration** on top of `6b4a7ca`. On any other machine:

```bash
git pull
cd api
php artisan migrate                        # 4 new additive migrations: 2026_11_25_101400 (loyalty), 101500 (online orders), 101600 (HR & payroll), 101700 (role descriptions)
php artisan db:seed                        # DatabaseSeeder: adds the "points" payment method and the three
                                           # membership plans (Silver/Gold/Platinum) INACTIVE with 0 discount
php vendor/bin/pest                        # expect 234 passing (also on MySQL: -c phpunit.mysql.xml)
php artisan db:seed --class=DemoSeeder     # dev only: 5 Dhaka shipping zones, 2 riders, 2 departments, 3 employees
```

Then add `loyalty`, `orders`, `hr` and `admin` to the live domains in **`pos/.env`** and restart `npm run dev`:

```
NUXT_PUBLIC_LIVE_DOMAINS=auth,catalog,customers,sales,dashboard,registers,purchases,inventory,finance,reports,loyalty,orders,hr,admin
```

Loyalty is **off** until an admin switches it on in Administration › Reward points (the API defaults are inactive,
membership discount mode `off`), and the three tiers do nothing until an admin activates and prices them in
Loyalty › Memberships.

**Office PC database (25 Nov):** MySQL Server 8.0.46 (already installed in `C:\Program Files\MySQL`) runs as a dev
server with a private data folder `D:\01 REDPHARMA\00 CODEBASE\.mysql80\` (outside the repo: `my.ini`, data, root
password in `root-password.txt`) on **port 3307**, because XAMPP's old MariaDB 10.4 on that PC may hold 3306. It is
started from `.claude/launch.json` (`redpharma-mysql`, before the API). `api/.env` there points at 127.0.0.1:3307,
databases `redpharma_pos` and `redpharma_pos_test`, user `redpharma`; the old SQLite settings are kept in the
ignored `api/.env.sqlite.bak`.

**Customer channel done (home PC, 25 Nov 2026 night):** `/api/v1` for the website and app, the installed app's legacy
paths, the website switched to `/api/v1`, small app-source fixes. After `git pull`: `cd api && php artisan migrate`
(1 new additive migration `2026_11_25_101800`: customer passwords, password-reset codes, account-removal requests,
discount/points/idempotency columns on online orders), `php vendor/bin/pest` → 206. Website locally:
`cd web && npm install && npm run dev` (Vite proxies `/api` to `http://localhost:8000`; no `.env` needed).
Rules: §3 "Customer channel". Endpoints: `api/README.md` "Customer API".

**Integrations done (home PC, 26 Nov 2026):** Administration › **Integrations** (email SMTP, any-provider SMS, GTM /
Pixel / GA4 / Google Ads + server-side purchases, product feed, SSLCommerz + bKash, Steadfast + Pathao, website details)
and **Website banners** (wide rotating main banner + three tiles, the owner's layout). After `git pull`: `cd api &&
php artisan migrate` (4 additive migrations `2026_11_26_1000..1003`: sms_messages, storefront_banners, online_payments
+ payment columns, courier columns + Pathao ids on zones), `php artisan db:seed` (adds the SSLCommerz and Courier COD
accounts/methods; the migrations add them too on an existing database), `php artisan storage:link` (banner images),
`php vendor/bin/pest` → 234 (one more migration `2026_11_26_100400`, medicine requests). Details: `api/README.md` "Integrations".

**Data migration built (home PC, 26 Nov 2026):** `php artisan legacy:migrate` imports the legacy dump (loaded into its
own database `redpharma_legacy`, read-only `legacy` connection) into a fresh, seeded target: full history as legacy
documents plus opening stock, dues and points. Owner decisions: supplier dues as-is, legacy qty as opening stock on one
LEGACY batch per product, full history. One additive migration `2026_11_26_100500` (`legacy_id_map`, `etl_rejects`).
Rehearsed on the 25 Nov dump into `redpharma_migration`: 10 min, every monthly sales total, payments, points and stock
reconcile, all link checks 0, 48 rejects. Legacy sales, purchases, expenses, adjustments and purchase returns cannot be
voided (returns of legacy sales still work). How to run and review: `api/README.md` "Legacy data migration";
mapping as built: `docs/rebuild/data-migration-plan.md` §7. `php vendor/bin/pest` → 237.

**Next task (superseded 15 Dec 2026, see §0: no Red Pharma cutover; next is SaaS plan 2):** §5 item 2, production readiness. Before going live with the
customer channel: fill Administration › Integrations (SMTP for reset codes, SMS, website address, gateways in sandbox
first), the website origin in `CORS_ALLOWED_ORIGINS`, the Laravel scheduler, and an app build tested on a phone (Flutter
is not installed on the home PC; the app-source changes are unbuilt).

---

## 1. Goal

Replace the legacy Red Pharma POS (Laravel 10 SalePro fork, Blade/jQuery,
MariaDB) with:

- a **new Laravel API** (`api/`) with a **new database schema**, and
- a **new Nuxt POS / admin panel** (`pos/`).

The legacy customer **website (Vue) and Android app stay unchanged for now** and
are rebuilt later. Until then a legacy bridge must keep them working (designed,
not built: see `docs/rebuild/rebuild-architecture.md`).

## 2. Rules from the owner (always apply)

- Audit first, rebuild second; preserve all legacy functionality.
- Commit every feature with a **short title** (e.g. `add sales api`). End commit messages with the
  `Co-Authored-By` line used in the history.
- Write tests for every rule that moves stock or money.
- **Never** expose secrets from `.env` files in docs, logs or commits; never commit `.env`, the SQLite DB,
  `vendor/`, `node_modules/` or build output.
- **Never** change DNS, production database records or live config without explicit approval.
  Do **not** point `pos.redpharmabd.com` at the new app until production readiness is verified.
- No Git history rewrite or force-push without approval. Never overwrite uncommitted user changes.
- No destructive database changes (migrations are additive).
- No fake data in production-facing modules (demo data only via `DemoSeeder`, which in production only runs in the pharmacy coded `demo`).
- Don't mark incomplete features as done. If behaviour is unclear: read code/docs first, then ask.
- Never copy customer PII from the legacy SQL dump.
- Never call legacy `GET /update-coupon` or `/migrate` over HTTP (they destroy data / run migrations).

## 3. Decisions already made (do not re-ask)

| Topic | Decision |
|---|---|
| Approach | Full rebuild with a new schema (not a patch of the legacy app) |
| Website & app | Rebuild later; keep legacy running meanwhile |
| Stock | Batch-level stock, **FEFO** allocation, **expired stock blocked** from sale |
| Units | Unit ladder **box / strip / piece**; stock is stored in base pieces |
| Extra modules kept | Online orders & delivery, Membership & rewards, Accounting & expenses, HRM & payroll |
| UI | Nuxt 4 SPA, Tailwind 4, GSAP animations; POS layout selectable in settings: **Grid** or **Classic** (legacy-style table) |
| Tables | Every table has an Actions column (View / Edit / Delete-or-Void / more) |
| Purchases menu | Legacy `product_order_quantity_alert` = purchase orders per supplier, plus **New purchase** |
| Reports added | Biller, Custom product sales, Customer report, Monthly summary |
| Admin added | POS settings (printers), Reward point settings |

Engineering decisions taken during the build (change only on purpose):

- Server prices every sale; client totals are ignored. Money is computed in integer paisa, stored as DECIMAL.
- Stock changes only through `App\Services\StockLedger` (append-only `stock_movements` + locked `stock_balances`).
- Documents are immutable: void or return with a reason, never edit or delete.
- Document numbers per type/warehouse/year under a row lock (`App\Services\DocumentNumbers`): sales `S-DHK1-2026-00001`,
  purchases `P-`, purchase orders `PO-`, sale returns `R-`, payments `PAY-`, purchase returns `PR-`, adjustments `ADJ-`,
  stock counts `SC-`, transfers `TR-`, held sales `H-`, purchase order drafts `POD-`, money transfers `MT-`,
  expenses `EXP-`, income `INC-`.
- Document-creating POSTs require an `Idempotency-Key` header (retry-safe).
- POS auth is Sanctum **SPA cookie** (no tokens in the browser); username login, 5 tries/min lockout.
- Permissions live in `api/config/pos.php` and match the Nuxt menu; Admin passes every check.
- Discount limits per role: Cashier 5 %, Manager 15 % (`role_limits`).
- Customer group discount (owner decision, 25 Nov 2026): every catalogue line gets the group %; a manual line discount
  replaces it only when larger, and only that larger manual part is checked against the role limit. The group % itself
  applies in full (a manager set it). Not applied to custom items or walk-ins; stored on `sales.group_discount_pct`.
  (Legacy treated the group % as a client-side price markup that compounded, KI-081.)
- Walk-in customers cannot buy on credit; customer credit limits are enforced.
- Voids: only while the sale's register session is open (or same day without a session) and before any return.
- Returns: per sold batch, never more than sold − returned; refund includes the order-discount share; restock or write off.
- A sale attaches to the cashier's open register if there is one. **Opening a register is not yet required to sell.**
- Cash refunds are not netted against a customer's due (ledger stays correct; prefer "customer credit" for credit customers).
- Purchase orders (`ordered`, shown as "draft") carry no stock or money; receiving with `orderId` sets the order to
  `fulfilled` (shown "Closed"). A received purchase can be voided only while its stock is unsold and unpaid.
- Supplier account payments are allocated to the oldest open invoices; suppliers with purchases are deactivated, not deleted.
- Purchase returns are per batch (expired allowed), priced at the batch cost, and refused for batches bought only from
  other suppliers. `reduce_due` lowers the source invoice then the oldest (`due = total − paid − returned`), the rest stays
  as supplier credit; `refund` records the supplier's cash. A purchase with returns cannot be voided.
- Inventory documents: adjustments need a reason and note (expiry write-offs only from expired batches); transfers move
  sellable batches only and are in transit until the destination receives them; stock counts post the difference
  between the counted and the system quantity at posting time, uncounted batches stay as they are. Stock value on the
  overview is sellable stock at batch cost. There is no warehouse list endpoint yet, so transfers go only to
  warehouses the user is assigned to (the API accepts any active one).
- Catalog: products are never deleted (deactivate); a unit used on a sale or purchase keeps its factor and cannot be
  removed; prices are versioned per price list (retail, wholesale) and changing one needs `products.price`; catalog
  masters used by products are deactivated, not deleted. Duplicated products start inactive.
- A new selling price can be set while receiving a purchase (needs `products.price`, one line per product). The product's
  other units move in the same proportion (`Pricing::repriceProduct`); wholesale prices are not changed. The product form
  still sets each unit's price on its own.
- Customers: due collections are allocated to the customer's open invoices (each at most its due); unallocated money
  only covers debt that is not on an invoice. A sale with a later due collection cannot be voided (use a return).
  Customer groups carry discounts, so they need the new `customer_groups.manage` permission (Manager and Admin), not
  the cashier's `customers.manage`. Customers who owe money cannot be deactivated.
- Held sales live on the server (with the sales domain live) and store lines, not prices: resuming re-prices from the
  current price list and live batches. Any counter of the warehouse may resume one; the first resume wins.
- Purchase order "AI" forecast is a transparent statistical model on the server (28-day rate, 7-day trend, 21 days of
  cover); no data leaves the system. A real model can replace `PurchaseOrderPlanner::forecast` behind the same endpoint.
- Finance: account balances are always derived from `account_transactions`; finance documents are voided with
  reversing transactions, never edited. Expenses and incomes share `finance_entries` / `finance_categories` (column
  `kind`) instead of the two table pairs in the design doc. Attachments live on the private `local` disk.
- Date columns compared as dates (`txn_date`, `entry_date` on finance entries and party ledger, `transfer_date`,
  `order_date`) must not get an Eloquent `date` cast without `whereDate`: the cast stores a time and string comparisons
  then fail on SQLite.
- Reports run on the server over the selected warehouse (or all the user's). A "biller" is the branch (warehouse) an
  invoice is issued from.
- Loyalty (owner decisions, 25 Nov 2026), rules in `App\Services\LoyaltySettings` (settings key `reward_points`, edited in
  Administration › Reward points):
  - **Earn** on the bill after all discounts, minus the part paid with points, custom items and (optional) discounted
    lines: `floor(base ÷ soldAmountPerPoint × membership multiplier × best active campaign multiplier)`; bills under
    `minimumSoldAmount` and walk-ins earn nothing.
  - **Redeem** = payment method `points` (no money account): the customer must hold at least `minRedeemPoints`, the bill
    must be at least `minRedeemSaleAmount` (new setting), points pay at most `maxRedeemPercent` of the bill, in whole
    points (1 point = `pointValue` ৳), checked against the locked wallet.
  - **Membership discount at the POS** is the admin's choice (`membershipDiscountMode`): `off` (group % only, as
    legacy), `larger` (larger of group and membership %), `stack` (both, compounded). The manual line discount rule is
    unchanged (replaces the automatic % only when larger; only that larger part counts against the role limit).
  - **Tiers**: automatic upgrade when the last-12-month spend (completed sales − returns) reaches an active plan's
    minimum; never auto-downgraded (a tier runs to its end date); staff can assign, renew (plan fee collected in cash),
    change plan or cancel, always with a reason.
  - **Reversals**: a void gives spent points back and takes earned points away (the wallet may go negative if they were
    already spent; a negative wallet cannot redeem). A return does the same in proportion to the value returned, and the
    share that was paid with points goes back as points, not cash.
- Online orders (owner decisions, 25 Nov 2026), rules in `App\Services\OnlineOrders`:
  - **Source**: staff place phone/WhatsApp orders (Online orders › New phone order); the website and app will call the
    same `place()` through `/api/v1` later. Prices are fixed at placement from the retail list; shipping from the active
    zone (free at or above its minimum). Customer matched by normalised phone, created if new. Sellable stock is checked
    at placement but only taken at confirm. Website/app orders of signed-in customers get the customer discount and may redeem points (see "Customer channel" below); phone orders get neither.
  - **Stock leaves once, at confirm**: a sale (channel = order channel, `OO-` order number kept on the order) is posted
    with FEFO batches from the **online branch** (setting `online_orders.warehouseId`, chosen on Delivery › Shipping
    zones). Cancelling before delivery voids that sale (the counter's time window does not apply) and puts the stock
    back into the same batches. A delivered order is closed; later returns go through the normal sale return.
  - Status flow pending → confirmed → packed → in_transit → delivered, cancel from any open status with a reason;
    in_transit and delivered need an active rider.
  - **COD**: delivered = a cash payment on the sale with no account, held by the rider (`rider_cash_entries` collect).
    Delivery › Riders › Receive COD cash records the handover (never more than held) into Cash in hand. A rider who
    holds cash or has open orders cannot be removed; riders/zones with history are deactivated, not deleted.
- HR & payroll (owner decisions, 25 Nov 2026), rules in `App\Services\Payroll`:
  - **Absence deduction = basic ÷ 30 × absent days** (capped at the basic). Leave is paid.
  - **Admin settings** (Payroll › Settings, settings key `hr_payroll`, needs `hr.payroll`): weekly off days (working days on
    payslips = days − off days − holidays of all branches or the employee's branch), the late rule (every N late days
    count as one absent day; 0 = lates are paid) and how advances are recovered (`installment` = the monthly amount set
    on each advance, `full` = the whole open balance in the next run). Recovery never exceeds the net pay.
  - Runs go draft → approved → paid; drafts take manual additions (bonus/overtime with a note) and can be deleted;
    approving recomputes from attendance and locks that month's attendance; paid runs are final.
  - **Paying** posts one cash-out per payslip (net) from the chosen account, one "Salaries & wages" expense for what was
    earned (net + advance recovered; linked to the run via `finance_entries.source_type = payroll_run`, so Finance
    refuses to void it alone) and the advance recoveries. Advances are paid out from an account (an asset "Staff salary
    advances" on the balance sheet, not an expense) and recovered by payroll or in cash into Cash in hand; an advance can
    be voided only before any recovery.
- Administration (owner decisions, 25 Nov 2026), `AdminController`, `AppSettings`:
  - **Only Admins** manage users, roles and permissions (`roles.manage`). Self-service (`/me/profile`) changes only name,
    email and phone (fixes KI-010). Nobody disables or changes their own role; the last active Admin always stays. The
    Admin role always has every permission and cannot be edited; other roles (permissions + discount limit) can.
  - **Passwords**: the admin sets a temporary password when creating or resetting a user; it is emailed to the user
    (`App\Mail\TemporaryPassword`, needs a real `MAIL_MAILER` in production: the development `log` mailer writes the
    message, password included, to the local log) and the user must change it at the next sign-in. Until then the
    `password.fresh` middleware only allows `/me`, `/me/password`, `/me/profile` and logout. Resets end the user's sessions.
  - **General settings** (`settings` key `general`): near/critical expiry days (dashboard and stock use them),
    **roundTo** = the server rounds every sale's grand total to 0.50 or 1 taka and stores the difference in
    `sales.rounding` (the cart previews the same rounding), and two **real stock switches** that default to the safe
    rule: `blockExpiredSale` (off = expired batches can be sold, but only after every unexpired batch) and
    `allowNegativeStock` (on = a sale may take more than is on hand; the shortfall goes onto the last batch used as a
    negative balance). These reverse the earlier fixed rules only when an admin switches them.
  - **POS settings** (key `pos`): counter layout and defaults, invoice layout, printers; payment methods are the
    `payment_methods` rows (Cash cannot be switched off); the PrintNode key is stored encrypted and never returned.
    Server-side printing (PrintNode / network) is not built: "Test print" says so.
  - Warehouses: new stores get a "Counter 1" register; codes are capital letters/digits and cannot change once a branch
    has documents; branches with history are deactivated, never deleted; one branch always stays active.
  - The reference seeder no longer resets role permissions or discount limits: it adds only permissions that are new
    since its last run (`settings` key `permissions_seeded`).
  - One append-only `reward_ledger` + `reward_wallets` projection under lock (`App\Services\RewardLedger`); spending and
    expiry consume the oldest-expiring points first; `php artisan loyalty:expire` (scheduled daily 00:15) expires points
    and memberships. Production needs the Laravel scheduler (`schedule:run` every minute).
- Customer channel (owner decisions, 25 Nov 2026), `routes/customer.php`, details in `api/README.md` "Customer API":
  - **New `/api/v1` + legacy paths**: the website (`web/`) and the app source (`app/`) call `/api/v1`; the paths and
    response shapes the *installed* Android app uses are served too (`LegacyAppController`) until old installs age out.
    This replaces the planned DB-sync legacy bridge.
  - **Sign-in**: phone or email + password; forgot password sends a 6-digit code to the account's **email** (no SMS).
    A customer without an email cannot reset online (staff add one at the counter).
  - **Prices**: server rules only. Retail price per piece + zone shipping. The customer discount (group / membership
    per the reward settings) and reward-point redemption apply to **signed-in** customers only; guests pay retail
    (the old 5 % web/app discount is gone).
  - **Guests may order**; the order is linked to the customer with that phone, but a guest gets no token, no points,
    no discount and no account access. Registering an existing phone is refused (no takeover); such a customer adds an
    email at checkout or the counter and uses "forgot password".
  - Points are taken from the wallet when the order is placed (and given back if it is cancelled); confirming posts
    them as a `points` payment on the sale. Membership renewal is at the counter (online answers 422).

## 4. What is done

### Audit and design (docs)
- `docs/` – legacy audit, navigation inventory, 450-row feature parity matrix, workflows, API, DB, 120-issue register.
- `docs/rebuild/` – rebuild architecture, **new database design**, data migration plan (legacy → new ETL).
- `phase0-hotfix/` – containment patch for the legacy production server (see §7).

### Nuxt POS (`pos/`) – UI complete
About 65 screens covering every module in the sidebar (sales, POS grid + classic, products, catalog, inventory,
purchases + purchase orders, customers, suppliers, loyalty, delivery, finance, reports, HR, admin).
Every screen works on a **development mock layer** (`pos/app/mocks`), and finished domains switch to the real API.

### Laravel API (`api/`) – live slices (234 Pest tests passing)

| Slice | Status |
|---|---|
| Auth: login/logout, `/me`, change password | live |
| Catalog: product search (FEFO batches, sellable stock), list, show | live |
| Customers: list, lookup, create | live |
| Sales: complete sale, list, detail | live |
| Voids, sale returns, returns list | live |
| Cash register: sessions, open, cash in/out, close & count | live |
| Purchases: receive, order, list, detail, pay invoice, void, duplicate, receive an order | live |
| Suppliers: CRUD, lookup, ledger, account payment | live |
| Purchase returns: post (reduce due or refund), list, void | live |
| Inventory: stock overview, batches, adjustments, stock counts, transfers | live |
| Catalog writes: products (units, prices, barcodes), deactivate, duplicate, CSV import; generics, manufacturers, dosage forms, categories | live |
| Customers: profile, edit, deactivate, groups, due list, open invoices, due collection | live |
| Held sales: hold (F8), list, resume on any counter of the warehouse, discard | live |
| Purchase orders: company report, forecast, drafts, convert to ordered purchase, drafts for all companies | live |
| Finance: accounts, statements, money transfers, expenses and income (with attachments), categories, balance sheet + P&L | live |
| Reports: sales, profit, billers, custom items, stock, expiry, purchases, customers, customer statement, suppliers, payments, cashiers, monthly summary | live |
| Loyalty: reward wallets + ledger, adjustments, campaigns, membership plans, members (auto tier, assign, renew, change, cancel), reward point settings, points as a POS payment | live |
| Online orders & delivery: phone orders, status flow (stock at confirm, COD held by riders), rider assignment, riders with cash handover, shipping zones, online branch setting | live |
| HR & payroll: employees, departments, designations, holidays, attendance (day + month), payroll runs (draft → approved → paid, manual additions), salary advances with installment/full recovery, payroll settings | live |
| Administration: users (temporary passwords, enable/disable, reset), roles & permissions, warehouses, general settings (rounding, stock switches), POS settings (layout, payment methods, invoice, printers), my account | live |
| Dashboard summary | live |
| Customer channel `/api/v1` (website + app): accounts with email reset codes, catalogue, guest/member checkout, orders, tracking, reorder, rewards, membership; legacy paths of the installed app | live |
| Integrations: SMTP, any-provider SMS (+ log, due reminders, order-update SMS), GTM/Pixel/GA4/Ads + server-side purchases, product feed, SSLCommerz + bKash payments, Steadfast + Pathao booking and webhooks, website details, home page banners | live (gateways untested against the real services) |

Endpoint details: `api/README.md`. Schema: `api/database/migrations/` (17 migrations). The database is **MySQL/MariaDB**
(`redpharma_pos`, tests also run on `redpharma_pos_test`); all tests pass on MariaDB 10.11, MySQL 8.0 and SQLite.

In `pos/.env` the live domains are:
`NUXT_PUBLIC_LIVE_DOMAINS=auth,catalog,customers,sales,dashboard,registers,purchases,inventory,finance,reports,loyalty,orders,hr,admin`
(everything else still runs on mocks while `NUXT_PUBLIC_USE_MOCKS=true`). A new domain needs three things: its name in
`ApiDomain` (`pos/app/composables/useApi.ts`), `useApi('<domain>')` in the service, and the name in `.env`.

Still on mocks: the inventory reorder suggestions screen. Every other POS screen is live.

## 5. What needs to be built (suggested order)

1. **Data migration**: built (`legacy:migrate`, see §0). Open for the business before cutover: review the report
   (walk-in sales with a due ৳87.7k are not carried; ৳48.3M supplier opening due; 15,401 products without a price stay
   inactive; 3,179 names without a parsed strength; 27 negative stock items opened at 0), finish or cancel the 24 open
   website orders in legacy (otherwise they arrive as pending orders to confirm again), enter the confirmed account
   balances and the reward rule (legacy: 1 point per ৳300, bill ≥ ৳100, 1-year expiry), copy product images from legacy
   `public/images/product/` to `storage/app/public/products/legacy/`, and count stock to replace the LEGACY batches.
   Legacy customers arrive without passwords: they use "forgot password" (needs an email on file; 92 of 2,468 have one).
2. **Production readiness**: deployment, backups, monitoring, then cutover (needs owner approval).

Small open items:
- Integrations (26 Nov): nothing has been tried against the **real** SSLCommerz, bKash, Steadfast, Pathao, Facebook or GA4
  services (tests fake their answers from the published APIs); test each in sandbox first. Check against current docs:
  Pathao's webhook reply header (`CourierWebhookController::PATHAO_INTEGRATION_*`) and whether Pathao still needs
  city/zone ids. Unpaid online orders are not cancelled automatically (staff cancel them). Refunds of paid-then-cancelled
  orders are done in the gateway panel (the order shows "refund due"). Purchase tracking fires when the order is placed,
  also for online orders not yet paid. Products without an image are rejected by Facebook catalogues. Courier COD sits on
  "Courier COD receivable" until a money transfer records the payout. The POS "SMS after sale" switch is stored but not
  wired (order-update SMS is).
- Medicine requests (26 Nov): the website's "Request a medicine" page uploads up to 5 prescription photos / PDFs
  (`POST v1/medicine-requests`, private disk); staff handle them in Online orders › Medicine requests (signed 5-minute
  file links). Requests are not yet turned into orders automatically (staff place a phone order) and the checkout has no
  upload of its own (prescription items point customers to this page).
- Customer channel: online orders **earn** no reward points yet (redeeming works); reset codes need SMTP set in
  Administration › Integrations (or `MAIL_*`); account-removal requests are stored (`account_removal_requests`) but the POS has no screen to
  handle them; the website needs its origin added to `CORS_ALLOWED_ORIGINS` when it is served from another domain.
- Android app (`app/`): the source still calls the legacy paths (served by the API); only checkout was touched (sends
  the delivery area and `Accept`, no 5 % guest discount, safe rate parsing). Unbuilt and untested here — build and
  test on a phone before release. Moving it to `/api/v1` and adding the current password to "change password" is
  the next app task; the legacy routes can go once old installs have aged out.
- Overdraw checks use the account's current balance, so an expense or transfer backdated to before the money arrived
  can show a negative balance on historic statements and balance sheets.
- Cash expenses are not tied to a cash register session (use the register's cash out for drawer money).
- Screens build date ranges from the browser clock; counter PCs must use Bangladesh time (Asia/Dhaka) or "today"
  can differ from the API's day around midnight.
- The inventory reorder suggestions screen (`useReorderApi`, `/reorder/*`) still runs on mocks; it overlaps with the
  purchase orders forecast and could reuse `PurchaseOrderPlanner`.
- Due reminder SMS: the endpoint answers 503 until an SMS gateway is chosen and configured.
- Transfers can still only target warehouses the user is assigned to (the API now lists every branch at `GET /admin/warehouses`).
- Admin: production needs a real mailer for temporary passwords; server-side printing (PrintNode, network printers) and the
  SMS-after-sale switch are stored but not wired; with no email on file the admin hands the temporary password over.
- Voiding a sale return (`POST /sale-returns/{id}/void`, permission `sales.void`) reverses the whole return: stock, refund,
  customer balance and points. Same window as voiding a sale (its register session still open, or the same day when there
  was none), and only while the restocked pieces are still in their batches. Imported returns cannot be voided. Anything
  that sums `sale_returns` must filter on `status = 'posted'`.
- The register page lists the current branch's registers; `warehouses.manage` can add one (`POST /cash-registers`). A new
  pharmacy starts with "Counter 1". Registers cannot be renamed or removed yet.
- Decide whether selling requires an open register.
- HR: payroll is paid from one account per run; salary expense is booked to the first active branch (no per-branch
  split yet); attendance has no check-in device integration (entered on the Attendance page).
- Online orders: phone orders get no discount or points (only website/app orders of signed-in customers do); delivery partners (Pathao, Steadfast, RedX) are
  only a label on the zone (no courier integration); the fulfilment board has no "New phone order" button (it is on the
  Online orders page).
- Loyalty: the POS has no screen yet to give a customer a membership by hand (`POST /loyalty/customers/{id}/membership`
  exists; tiers otherwise come from spend). Membership fees are collected in cash only and are not tied to the register
  session. Points paid at the counter show as "Reward points" under non-cash on the register.

## 6. Set up on another device

Requirements: Git, **PHP 8.3+** (8.4 and 8.5 used) with `pdo_mysql`, `pdo_sqlite`, `mbstring`, `intl`, `bcmath`,
`fileinfo`, `zip`; Composer 2; Node 20+ with npm; **MySQL 8 or MariaDB 10.11+** (XAMPP's MariaDB works).

```bash
git clone https://github.com/trtayebee089/pharmecy-pos.git
cd pharmecy-pos

# API
cd api
composer install
# create databases redpharma_pos + redpharma_pos_test and user redpharma (SQL in api/README.md)
cp .env.example .env           # MySQL by default; fill DB_PASSWORD. APP_TIMEZONE=Asia/Dhaka is already set
php artisan key:generate
php artisan migrate --seed --seeder=DemoSeeder   # demo catalogue, stock, users, registers
php vendor/bin/pest                              # expect 131 passing (in-memory SQLite)
php vendor/bin/pest -c phpunit.mysql.xml         # expect 131 passing on MySQL (uses redpharma_pos_test)
php artisan serve --port=8000                    # http://localhost:8000

# POS (second terminal)
cd ../pos
npm install
cp .env.example .env
#   NUXT_PUBLIC_API_BASE=http://localhost:8000/api/pos/v1
#   NUXT_PUBLIC_USE_MOCKS=true
#   NUXT_PUBLIC_LIVE_DOMAINS=auth,catalog,customers,sales,dashboard,registers,purchases,inventory,finance,reports
npm run dev                                      # http://localhost:3100
```

**Windows with XAMPP (home PC, 25 Nov):** XAMPP's MariaDB 10.11 holds `redpharma_pos` and `redpharma_pos_test`
(user `redpharma`, password only in `api/.env`). PHP 8.5 is `C:\xampp\php\php.exe`. The Claude Code desktop app starts
both dev servers from `.claude/launch.json` (not committed: it holds that machine's PHP path), roughly:

```json
{ "version": "0.0.1", "configurations": [
  { "name": "redpharma-api", "runtimeExecutable": "C:/xampp/php/php.exe", "runtimeArgs": ["api/artisan", "serve", "--host=localhost", "--port=8000"], "port": 8000 },
  { "name": "redpharma-pos", "runtimeExecutable": "npm", "runtimeArgs": ["--prefix", "pos", "run", "dev"], "port": 3100 } ] }
```

Use the same file on another PC with that PC's PHP path. After changing `pos/.env`, restart the POS dev server.

- Demo logins are listed in `api/database/seeders/DemoSeeder.php` (admin / cashier / store keeper).
- Keep the POS on `localhost:3100` and the API on `localhost:8000`: Sanctum (`SANCTUM_STATEFUL_DOMAINS`)
  and CORS (`CORS_ALLOWED_ORIGINS`) in `api/.env` must list the POS origin.
- Checks before committing: `php vendor/bin/pest`, `php vendor/bin/pest -c phpunit.mysql.xml`, `php vendor/bin/pint` (in `api/`), `npx nuxi typecheck` (in `pos/`).

**Windows with Laravel Herd (original machine):** Herd's php.ini auto-prepends a missing `dump-loader.php`,
which silently breaks Composer and artisan. The original machine uses a cleaned copy plus `php`/`composer`
wrappers in `D:\01 REDPHARMA\00 CODEBASE\.php84\` (outside the repo) and serves the API with
`.php84\serve-api.cmd` (PHP built-in server from `api/public`). On a new Windows machine either copy Herd's
php.ini without the `auto_prepend_file` line and point `PHPRC` at it, or use a non-Herd PHP.

The legacy source folders used for the audit (`backend - ocr pos`, `backend`, `web`, `web-v2`, `app`, SQL dump)
live **next to** this repo on the original machine and are **not** in Git. Copy them separately if needed for
parity checks; never commit them.

## 7. Legacy production (Phase 0)

`phase0-hotfix/` holds a containment patch for the live legacy server (remove the unauthenticated
`/update-coupon` DB wipe, stop the every-minute `reset:db` schedule, protect public SQL backups, etc.).
The owner was walked through it step by step and **paused after step 3**. Applying it to production is the
owner's decision and requires explicit approval for each production action.

## 8. Repository map

```
HANDOFF.md            this file
README.md             index of audit and design documents
docs/                 audit + docs/rebuild (architecture, database design, migration plan)
phase0-hotfix/        legacy containment patch and verification script
api/                  Laravel 13 API (README.md lists endpoints and rules)
  app/Services/       one class per set of rules:
                        stock     StockLedger (only writer of stock), StockAdjustmentService, StockCountService, StockTransferService
                        sales     SaleService, SaleReversalService (voids, returns), HeldSales, Pricing, DiscountLimits
                        buying    PurchaseService, PurchaseReturnService, PurchaseOrderPlanner, SupplierPayments
                        money     CustomerPayments (due collection), Finance (accounts, transfers, expenses, income,
                                  balance sheet), RegisterService
                        catalog   ProductService
                        shared    DocumentNumbers
  app/Reports/        report queries: SalesReports, StockReports, PartyReports (+ ReportScope helpers)
  app/Support/        Present*.php: JSON shapes matching pos/app/types
  app/Http/Controllers/Pos/   one controller per area
  tests/Feature/      Pest tests, one file per area (shared helpers in tests/Pest.php)
  phpunit.mysql.xml   runs the same suite on MySQL/MariaDB (database redpharma_pos_test)
pos/                  Nuxt 4 POS
  app/composables/useApi.ts   API client + per-domain live/mock switch
  app/services/       one module per domain (mock branch + API branch)
  app/mocks/          development-only mock data
  app/config/navigation.ts    sidebar and permission keys
```

## 9. How to continue (a prompt for a new AI session)

> Read `HANDOFF.md` (start with §0) and `api/README.md`. Continue the Red Pharma rebuild with the next item in §5.
> For each slice: read the Nuxt service and page contracts first, add additive migrations, services that keep
> stock/money rules in one place, controllers with permission checks, Pest tests for every rule (run them on SQLite
> and on MySQL with `-c phpunit.mysql.xml`, plus Pint), switch the domain live (`ApiDomain`, the service's
> `useApi('<domain>')`, `pos/.env`), typecheck and verify in the browser, then commit API and POS separately with
> short titles and update this file. Ask the owner before deciding business rules that change money (as with the
> group discount). Follow the rules in §2.

## 10. Commit history

```
6f057fb connect administration in pos
849f174 add administration api
020a4e2 update handoff notes
cf27187 connect hr and payroll in pos
f0f8943 add hr and payroll api
4f4107e update handoff notes
52808b3 connect online orders in pos
a91ae5f add online orders and delivery api
996a115 update handoff notes
302abd9 connect loyalty in pos
2b509f8 add loyalty api
6b4a7ca update handoff notes
9b1de8d connect reports in pos
61072c5 add reports api
64c4b31 connect finance in pos
d2eb461 add finance api
e898967 show group discount in pos cart
98e6105 apply customer group discount in sales api
a4725ac connect purchase orders in pos
b930598 add purchase order planning api
9b9d0cc connect held sales in pos
102ef19 add held sales api
51038b5 connect customers in pos
a5a9876 add customer accounts api
8bef3f4 connect catalog writes in pos
3756243 add catalog writes api
6531187 connect inventory in pos
cd51d38 add inventory api
d00254e connect purchase returns in pos
7b4371c add purchase returns api
2924b79 configure mysql database
62dd94b add handoff notes
688cef7 connect suppliers and purchases in pos
15b97ba add suppliers and purchases api
5378877 connect returns and register in pos
cfebb42 add returns, voids and register api
66b601d connect pos to live api domains
0bfb0a8 add catalog, sales and purchase api
a720e1a add pos auth api
6e8cdc4 add core database schema
1884f70 setup laravel api
9e8808b add table actions and classic pos layout
850adad add purchase orders, reports and pos settings
8c68757 complete pos ui for all modules
8cbaae0 add pos operations and admin screens
a6f7078 setup nuxt pos admin ui
6e8802e design full rebuild
9829d13 prepare phase 0 hotfix
677f1b7 audit existing pos
```
