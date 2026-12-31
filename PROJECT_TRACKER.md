# Pharnix / Red Pharma: project tracker (master handoff)

> **Read this first** on any device or Claude account. It says what exists, what was done, what is next, and how to
> work here. **At the end of every work session, add an entry to the session log (§9).**
>
> Last updated: **31 Dec 2026**. This file is in the `pharmecy-pos` repo
> (`github.com/trtayebee089/pharmecy-pos`). On the office PC the repo is at
> `D:\01 REDPHARMA\00 CODEBASE\CLAUDE_AUDIT_NEW_VERSION\`. Paths below are relative to the repo root. Paths starting
> with `../` are folders next to the repo that are **not in this repo** (only on the office PC, or in their own repos).
>
> Rule details and owner decisions are in [HANDOFF.md](HANDOFF.md). This tracker is the overview and the log.

---

## 0. Where things stand (TL;DR)

**Big change (15 Dec 2026):** the rebuild is now a **multi-tenant pharmacy SaaS called Pharnix** on `*.hivelabsbd.com`.
It has one database per pharmacy, one shared POS for all pharmacies' staff, and a superadmin console.
**There is no Red Pharma tenant any more and no Red Pharma cutover is planned** (Red Pharma was a former customer).

| Track | State | Next step |
|---|---|---|
| **Pharnix SaaS** (`api/`, `pos/`, `rider-app/`, `web/`, `app/`) | SaaS plan **1 of 7 done** and merged to `main` (tenancy core, shared sign-in). 335 Pest tests pass on SQLite (7 skipped). | **Plan 2: superadmin console + platform database.** Then plans 3 to 7. See §4. |
| **Shared-hosting deploy** | **Live** on the hivelabsbd.com Hostinger account since 15 Dec 2026, merged to `main` (PR #4). One pharmacy exists: `demo`, with sample data. Guide: `deploy/shared-hosting/README.md`. | Confirm the scheduler cron in hPanel. Storefronts, payment callbacks and courier webhooks need DNS for `*.hivelabsbd.com`. |
| **MySQL test suite** | Not run since tenancy. The local `redpharma` user has no rights on `redpharma_pos_test_central`. | Grant the rights, then run `php vendor/bin/pest -c phpunit.mysql.xml`. |
| **Live Red Pharma Android app** (`../app`, its own repo) | **v1.0.5 (build 10)** was submitted to Google Play on 8 Dec 2026 for a full rollout. Status: in review. | Confirm Google approved it. |
| **Live Red Pharma legacy API**, api.redpharmabd.com | The 8 Dec patch (membership, rewards and reorder routes) is deployed and verified. | Nothing pending. |
| **Live Red Pharma storefront** (`../web`, its own repo) | The 25 Nov image fixes are still **uncommitted** in `../web`. | Review them and commit. |
| **Legacy production hotfix** (`phase0-hotfix/`) | Paused after step 3. Probably moot now that the cutover is dropped. | Owner decision. |

---

## 1. Context

- **Pharnix** (new product): the SaaS for many pharmacies. Shared POS at `https://pharnix.hivelabsbd.com`, shared API at
  `https://pharnix-api.hivelabsbd.com` (also used by the rider app), and each pharmacy's storefront and API at
  `https://<code>.hivelabsbd.com`. Superadmin console planned at `admin.hivelabsbd.com`.
  Design: `docs/superpowers/specs/2026-12-15-multi-tenant-saas-design.md`.
- **Red Pharma** (original client, Bangladesh, about 24,000 products, currency ৳, timezone Asia/Dhaka): it still runs the
  **legacy** system:
  - `pos.redpharmabd.com`: legacy POS (Laravel 10 "SalePro" fork, Blade and jQuery, MariaDB)
  - `api.redpharmabd.com/api`: legacy customer API
  - `redpharmabd.com`: Vue storefront
  - Google Play package `com.zonhack.redpharmabd`: Flutter app
- The new system began as the Red Pharma rebuild (Aug to Nov 2026) and became Pharnix.

---

## 2. Repository map (`pharmecy-pos`)

| Path | What it is |
|---|---|
| `api/` | Laravel 13 API: tenancy, POS API (`/api/pos/v1`), customer API (`/api/v1`), legacy app paths, integrations, legacy ETL. `api/README.md` lists the endpoints and has sections on "Tenancy", "Customer API", "Integrations" and "Legacy data migration". |
| `pos/` | Nuxt 4 POS and admin panel (about 65 screens), Tailwind 4, GSAP. Signs in through the shared platform login with a bearer token and `X-Tenant`. |
| `web/` | Vue storefront, rebuilt from `redpharmabd-frontend-v2`, on `/api/v1`: checkout, payments, order tracking with maps, prescription uploads, banners. |
| `app/` | Flutter customer app on `/api/v1`. Build it per pharmacy with `--dart-define=API_BASE_URL=https://<code>.hivelabsbd.com/api`. |
| `rider-app/` | Flutter rider app (`redpharma_rider` 1.0.0): deliveries and live GPS tracking. Sends the pharmacy code. |
| `docs/` | Legacy audit, parity matrix, issue register; `docs/rebuild/` (architecture, DB design, migration plan); `docs/superpowers/` (SaaS spec and plans). |
| `phase0-hotfix/` | Containment patch for the legacy production server. |
| `HANDOFF.md` | Detailed rules, owner decisions, setup and commit history. |

Next to the repo on the office PC (`D:\01 REDPHARMA\00 CODEBASE\`), **not in this repo**:

| Path | What it is |
|---|---|
| `../app` | **Live** Red Pharma Flutter app v1.0.5. Own repo: `trtayebee089/redpharma-app`. Release notes: `RELEASE-1.0.5.md`. |
| `../web` | **Live** Red Pharma storefront. Own repo: `trtayebee089/redpharma-vue-frontend`. |
| `../web-v2` | Storefront v2. Own repo: `trtayebee089/redpharmabd-frontend-v2`. It was copied into this repo as `web/`. |
| `../backend - ocr pos`, `../backend` | Legacy POS source, read-only references. |
| `../deployment-redpharma-2026-11-20/` | 20 Nov legacy release (AI camera search, AI purchase-order drafts). |
| `../deployment-work/` | Evidence from the live fixes in Nov and Dec (scripts, logs, screenshots, the Dec 8 backend patch). |
| `../presentation/` | Source for the client deck (pptxgenjs). |
| `../u241572975_redpharma_app.sql` | Production dump. **Contains customer PII.** Never copy PII from it and never commit it. |
| `../.mysql80/`, `../.php84/`, `../.claude/launch.json` | Local MySQL 8 (port 3307), clean PHP 8.4, and the dev-server config (mysql 3307, api 8000, pos 3100). These are specific to one machine. |

---

## 3. Functionality inventory (all on `main` unless noted)

**Platform / SaaS:**
- Central database plus one database per pharmacy, `IdentifyTenant` and `TenantContext`.
- Provisioning and `tenants:*` commands.
- Platform sign-in directory: staff and riders sign in with phone or email at the shared link.

**POS back office (API + Nuxt):**
- Auth, catalog (FEFO batches, box/strip/piece units, versioned prices, CSV import, masters), sales (server-priced,
  rounding), voids and returns, cash registers, held sales.
- Buying: purchases, purchase orders with a statistical forecast, suppliers, purchase returns.
- Inventory: stock overview, adjustments, counts, transfers.
- Customers: groups, credit, due collection.
- Finance: accounts, transfers, expenses and income, balance sheet, P&L. Reports (13 kinds).
- Loyalty: points, campaigns, Silver/Gold/Platinum tiers.
- Online orders and delivery: phone orders, riders, COD, zones.
- HR and payroll. Administration: users, roles, warehouses, settings. Dashboard. Every dropdown is searchable.

**Customer channel:**
- `/api/v1`: customer accounts with passwords and reset codes, catalogue, checkout through `OnlineOrders::place`, order
  tracking, rewards, account removal.
- Legacy app paths, so the installed app keeps working.

**Integrations (Administration › Integrations):**
- SMTP email and SMS from any provider.
- GTM, Meta Pixel, GA4, Google Ads, and server-side purchase events. Product feed.
- Payments: **SSLCommerz and bKash**. Couriers: **Steadfast and Pathao** booking.
- Website details and website banners.

**Storefront and apps:**
- Website: fast catalogue on real data, prescription uploads, 4-column category grid, tracking timeline with live
  delivery map, medicine requests.
- Rider app: live delivery tracking.
- The brand is now the configurable shop name instead of "RedPharma".

**Legacy data migration:**
- `php artisan legacy:migrate` imports the legacy dump with full history.
- Rehearsed: it takes 10 minutes and the totals reconcile.

**Engineering rules** (details in HANDOFF.md §2 and §3; **do not re-ask decisions recorded there**):
- Stock changes only through `StockLedger`.
- Documents are immutable: void or return, never edit.
- Money is computed in integer paisa.
- Document-creating POSTs need an `Idempotency-Key`.
- Migrations are additive only.

---

## 4. What's next (in order)

1. **SaaS plan 2:** superadmin console and platform database (spec §9, §12).
2. Plans 3 to 7: plans and modules per pharmacy, billing and invoicing, billing notifications, platform settings,
   customer apps per pharmacy.
3. Shared hosting: confirm the scheduler cron, then add DNS for `*.hivelabsbd.com` (the deploy itself is live and merged).
4. Fix the MySQL test grants and run the MySQL suite.
5. Small open items: HANDOFF.md §5.
6. Red Pharma live side: confirm Play approval of 1.0.5 and commit the `../web` changes.

---

## 5. Rules (always apply)

- Commit each feature with a short title (for example `add sales api`) and end it with the Co-Authored-By line used in
  the history. Commit and push only when the owner says so. Use feature branches and PRs (as in Dec).
- Write tests for every rule that moves stock or money. Run Pest on SQLite **and** MySQL, run Pint, and run
  `npx nuxi typecheck`.
- **Never** put `.env` secrets, passwords, signing keys (`*.jks`, `key.properties`) or the MySQL root-password file into
  docs, logs or commits.
- **Never** change DNS, production databases, live servers or live config without explicit approval.
- No history rewrite and no force-push. No destructive migrations. No fake data in production modules.
- Never copy customer PII from the SQL dump.
- Never call legacy `GET /update-coupon` or `/migrate`.
- The legacy console kernel runs `reset:db` every minute. Never enable that scheduler as it is.
- Ask the owner before deciding any business rule that changes money.

---

## 6. Set up on a new device

You need: Git, PHP 8.3+ (with `pdo_mysql`, `pdo_sqlite`, `mbstring`, `intl`, `bcmath`, `fileinfo`, `zip`),
Composer 2, Node 20+, MySQL 8 or MariaDB 10.11+, and Flutter (for `app/` and `rider-app/`).

```bash
git clone https://github.com/trtayebee089/pharmecy-pos.git
cd pharmecy-pos/api && composer install && cp .env.example .env && php artisan key:generate
# Tenancy setup (central + tenant DBs, tenants:* commands): see api/README.md › "Tenancy"
php vendor/bin/pest                          # expect 316 passing
cd ../pos && npm install && cp .env.example .env && npm run dev      # http://localhost:3100
cd ../web && npm install && npm run dev                              # Vite proxies /api to :8000
```

Keep the POS on `localhost:3100` and the API on `localhost:8000` (CORS). `.claude/launch.json` is not in Git; make it
again with that machine's PHP path (example in HANDOFF.md §6).

---

## 7. Claude tooling and skills

How work is done here:
- Bash, Edit and Write for code changes.
- The **built-in browser** (`preview_start` with `.claude/launch.json`) to check screens.
- Subagents for wide audits.
- Since Dec, **superpowers** specs and plans saved in `docs/superpowers/`, then feature branches and PRs.

| Skill / tool | Used for | Source |
|---|---|---|
| `superpowers:brainstorming`, `writing-plans`, `executing-plans` / `subagent-driven-development` | SaaS design (`docs/superpowers/specs`) and plans (`docs/superpowers/plans`) | `superpowers` plugin |
| `superpowers:test-driven-development`, `systematic-debugging`, `verification-before-completion`, `requesting-code-review` | Feature and bug-fix discipline ("fix review findings in tenancy") | `superpowers` plugin |
| `anthropic-skills:pptx` | Client presentation deck | built-in |
| `anthropic-skills:built-in-browser` | Checking the POS and website in the preview pane | built-in |
| `anthropic-skills:docx` / `xlsx` / `pdf` | Reports and exports | built-in |
| `find-skills`, `framer-motion` | Finding skills; animation guidance | personal skills in `~/.claude/skills/` |
| `searchfit-seo:*`, `seo-audit:*`, `marketing:*`, `social-media-skills:*` | Available for storefront SEO and marketing (not used yet) | plugins |

On a new account: install the `superpowers` plugin and copy `~/.claude/skills/`. Claude's memory stays with one
account. **This file and HANDOFF.md are the memory that travels.**

---

## 8. Key documents (reading order)

1. This file → 2. `HANDOFF.md` → 3. `api/README.md` → 4. `docs/superpowers/specs/2026-12-15-multi-tenant-saas-design.md`
and `docs/superpowers/plans/` → 5. `docs/rebuild/` → 6. `docs/` (legacy audit) → 7. `../app/RELEASE-1.0.5.md` (live app)

---

## 9. Session log (newest first, one entry per session)

Format: `### YYYY-MM-DD: <device/account>: <topic>`, then 2 to 5 bullets: what was done, what is left, the main files.

### 2026-12-31: home PC: voiding customer returns, and choosing a cash register
- Voiding a sale return now works (it had a button but no API). It needs `sales.void` (managers), the same time window as
  voiding a sale, and the restocked pieces still in stock. Reports, profit, membership spend and points ignore void returns.
- The register page shows the branch's registers, who has each one open, and lets you pick a free one. It used to always
  open register 1. Managers can add registers, and a new pharmacy now starts with "Counter 1" (it had none).
- Checked in the browser on a throwaway pharmacy. 335 tests pass.
- Left: not pushed or deployed. The new tenant migration runs during the deploy (`tenants:migrate`).
- Main files: `api/app/Services/SaleReversalService.php`, `pos/app/pages/finance/registers.vue`,
  `pos/app/pages/sales/returns.vue`, `api/database/migrations/tenant/2026_12_31_000100_add_void_to_sale_returns.php`.

### 2026-12-31: home PC: selling price while receiving stock
- Checked a prospect's needs: batch purchasing, returns and HR are built; **VAT/tax is not** (only unused columns).
- The receiving screen can now change the selling price, previews the other units' prices and warns when an item sells
  below cost. Tried in the browser on a throwaway pharmacy.
- Fixed: the POS always started on branch 1. It now opens on the user's default branch (or their first), keeps a switched
  branch after a page refresh, and never uses a branch they are not assigned to (`pos/app/stores/auth.ts`).
- Left: not pushed or deployed; VAT needs the owner's rules (inclusive or added, rates, reports).
- Main files: `pos/app/pages/purchases/new.vue`, `api/app/Services/Pricing.php`, `api/app/Services/PurchaseService.php`.

### 2026-12-15 to 31: home PC: Pharnix live on shared hosting
- Deployed to `https://pharnix.hivelabsbd.com` and `https://pharnix-api.hivelabsbd.com` (Cloudflare DNS, SSL, PHP 8.4 for
  the API folder only). PR #4 merged.
- Each pharmacy can have its own database login (`tenants:create --db-user=…`, password stored encrypted), because Hostinger
  gives every database its own MySQL user.
- Created the `demo` pharmacy and gave it sample data. On the live server `DemoSeeder` only runs in the pharmacy coded
  `demo`, and adds no logins, riders or real phone numbers.
- Left: scheduler cron not confirmed, no DNS for `*.hivelabsbd.com`, MySQL test suite still not run, plan 2 not started.
- Main files: `deploy/shared-hosting/`, `api/app/Tenancy/`, `api/database/seeders/DemoSeeder.php`.

### 2026-12-17: office PC: project tracker
- Created this tracker and `CLAUDE.md` (Claude reads and updates this file every session). Pulled `main` (up to
  `4e54bb3`). Noted that `feature/shared-hosting-deploy` is not merged.

### 2026-12-15 / 16: other device: Pharnix SaaS
- Multi-tenant SaaS design and plan 1 (tenancy core, shared sign-in, POS bearer tokens with `X-Tenant`, rider app sends the
  pharmacy code). PRs #1 to #3 merged, including "serve the platform as Pharnix on its own hosts".
- Started the shared-hosting deploy on its own branch (unmerged).

### 2026-12-08: other device: Red Pharma app 1.0.5 and live API patch (in `../app`)
- Fixed the app's account API contracts (380 tests pass). Deployed `LegacyAppController` and route fixes to
  api.redpharmabd.com (verified). The signed AAB is in Play review.

### 2026-11-25 / 26: office PC + home PC: rebuild completed
- Office PC: Loyalty, Online orders, HR and payroll, Administration. Local MySQL on port 3307. Added the app and web
  snapshots.
- Home PC: customer API v1 and legacy app paths, website on v1, integrations (SMTP, SMS, analytics, SSLCommerz, bKash,
  Steadfast, Pathao), banners, prescription uploads, searchable dropdowns, legacy data migration, rider app, fast
  catalogue, configurable shop name.
- `../web` storefront image fixes (uncommitted).

### 2026-11-20 / 21: legacy release package
- `../deployment-redpharma-2026-11-20` (AI camera search, AI purchase-order drafts). App: rewards, membership, reorder.

### Aug to Nov 2026: audit and rebuild
- Phase 1/2 reports, unified architecture proposal and decks (Sep; client deck redesigned 15 Sep).
- Legacy audit → rebuild design → Phase 0 hotfix (paused at step 3) → Nuxt POS UI → Laravel API, one area at a time.
  Full commit list: HANDOFF.md §10.
