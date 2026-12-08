# Gold & Silver Jewellery POS SaaS — Architecture

## 1. System overview

Modular monolith.

```
 React SPA (Vite, TS)  ──HTTPS, same-origin cookies──►  Nginx
                                                          │
                                         PHP-FPM (Laravel 12, /api/v1, /api/platform/v1)
                                                          │
                     ┌────────────────────┬───────────────┴─────────┐
                 PostgreSQL 17        Redis (cache,            Queue workers
                 (RLS enforced,       rate-limit, queue)       (exports, notifications)
                  app role = gold_app)
```

Backend modules (`backend/app`):

| Module | Responsibility |
|---|---|
| `Support/Tenancy` | `TenantContext`, request/job tenant initialisation, RLS session variables |
| `Support/Decimal` | `Dec` – bcmath decimal arithmetic, explicit rounding (half-up) |
| `Services/Auth` | Login, lockout, MFA hooks, login activity |
| `Services/Access` | Effective permissions, delegation checks (anti privilege-escalation), cache invalidation |
| `Services/Pricing` | `PricingEngine` – the **single** calculation engine used by POS, quick sale, previews, returns, purchases, exchange |
| `Services/Rates` | Rate resolution (location > business, purity-specific > derived), rate versions |
| `Services/Inventory` | Stock ledger, balances, locking, weighted-average costing, transfers, adjustments, counts |
| `Services/Sales` | Draft/hold/quotation/finalise, returns, cancellation, invoice numbering |
| `Services/Exchange` | Old metal exchange, old-metal batches |
| `Services/Purchases` | Purchases, returns, supplier ledger |
| `Services/Finance` | Payments, customer/supplier ledgers, double-entry journal, cash registers, expenses |
| `Services/Approvals` | Generic request → approve / reject workflow |
| `Services/Audit` | Append-only audit trail with redaction |
| `Services/Reports` | Tenant/location-safe aggregate reports + CSV export |

## 2. ER diagram (core)

```mermaid
erDiagram
  TENANTS ||--o{ BUSINESS_LOCATIONS : has
  TENANTS ||--o{ USERS : employs
  TENANTS ||--o{ SUBSCRIPTIONS : holds
  SUBSCRIPTION_PLANS ||--o{ SUBSCRIPTIONS : defines
  USERS ||--o{ USER_LOCATION_ASSIGNMENTS : "assigned to"
  BUSINESS_LOCATIONS ||--o{ USER_LOCATION_ASSIGNMENTS : ""
  ROLES ||--o{ ROLE_PERMISSIONS : grants
  PERMISSIONS ||--o{ ROLE_PERMISSIONS : ""
  USERS ||--o{ USER_ROLE_ASSIGNMENTS : has
  ROLES ||--o{ USER_ROLE_ASSIGNMENTS : ""
  BUSINESS_LOCATIONS o|--o{ USER_ROLE_ASSIGNMENTS : "scoped to (null = all assigned)"

  METALS ||--o{ PURITIES : has
  METALS ||--o{ CATEGORIES : has
  CATEGORIES ||--o{ CATEGORIES : subcategory
  PURITIES ||--o{ METAL_RATES : priced
  BUSINESS_LOCATIONS o|--o{ METAL_RATES : "location override"
  PRODUCTS }o--|| PURITIES : ""
  PRODUCTS }o--|| CATEGORIES : ""
  PRODUCTS ||--o{ PRODUCT_TAGS : "tagged items"
  PRODUCTS ||--o{ STOCK_POOLS : "bulk stock per location"
  PRODUCTS ||--o{ INVENTORY_BALANCES : "projection per location"
  PRODUCTS ||--o{ INVENTORY_MOVEMENTS : ledger

  CUSTOMERS ||--o{ SALES : buys
  SALES ||--o{ SALE_ITEMS : contains
  SALE_ITEMS }o--o| PRODUCT_TAGS : "sold tag"
  SALE_ITEMS }o--o| STOCK_POOLS : "sold from pool"
  SALES ||--o{ SALE_RETURNS : ""
  SALE_RETURNS ||--o{ SALE_RETURN_ITEMS : ""
  SALES ||--o{ PAYMENTS : settled
  SALES o|--o{ EXCHANGE_TRANSACTIONS : "credit applied"
  EXCHANGE_TRANSACTIONS ||--o{ EXCHANGE_ITEMS : ""
  EXCHANGE_ITEMS ||--|| OLD_METAL_BATCHES : "inward"

  SUPPLIERS ||--o{ PURCHASES : supplies
  PURCHASES ||--o{ PURCHASE_ITEMS : ""
  PURCHASES ||--o{ PURCHASE_RETURNS : ""

  STOCK_TRANSFERS ||--o{ STOCK_TRANSFER_ITEMS : ""
  STOCK_ADJUSTMENTS ||--o{ STOCK_ADJUSTMENT_ITEMS : ""
  STOCK_COUNTS ||--o{ STOCK_COUNT_ITEMS : ""

  CASH_REGISTERS ||--o{ CASH_REGISTER_SESSIONS : ""
  CASH_REGISTER_SESSIONS ||--o{ CASH_REGISTER_MOVEMENTS : ""
  JOURNAL_ENTRIES ||--o{ JOURNAL_ENTRY_LINES : balanced
  ACCOUNTS ||--o{ JOURNAL_ENTRY_LINES : ""
  APPROVAL_REQUESTS }o--|| USERS : "requested / decided by"
```

Relationship notes
* Every tenant-owned table has `tenant_id`; location-owned tables also have `location_id`.
* Cross-tenant relationships are blocked with **composite foreign keys** `(tenant_id, id)` on parents that children reference
  (locations, products, customers, suppliers, sales, purchases). A sale can therefore never point at another tenant's customer.
* Master data (metals, purities, categories, products, customers, suppliers) is tenant-wide; stock, sales, purchases,
  registers, transfers, exchanges are location-scoped.

## 3. Tenant & location isolation (defence in depth)

1. **Authentication context** – tenant is resolved only from the authenticated user (`users.tenant_id`). No header/body tenant id is trusted.
2. **Location context** – `X-Location-Id` header is accepted only if the location is in the user's assignments; otherwise 403.
   Single-location users are auto-selected.
3. **Eloquent global scopes** – `BelongsToTenant` / `BelongsToLocation` traits scope every query and auto-fill ids on create.
   Route-model binding therefore resolves only in-scope records (foreign IDs → 404).
4. **PostgreSQL RLS** – every tenant table has `ENABLE + FORCE ROW LEVEL SECURITY` with policy
   `tenant_id = current_setting('app.tenant_id')::bigint`. The application connects as `gold_app` (NOSUPERUSER, NOBYPASSRLS);
   migrations run as owner `root`. Platform (super-admin) requests set `app.platform = on` only inside the platform middleware.
5. **Context lifecycle** – `set_config(..., false)` is executed at the start of each request / job and **reset in `terminate`
   and job `finally`**, so pooled/persistent connections never leak context.
6. **Cache keys** – `t{tenant}:l{location}:...`; permission cache keyed by user and versioned (bumped on any role/assignment change).
7. **Jobs** – `TenantAware` jobs serialise tenant/location/user id and re-initialise context in `handle()`.
8. **Exports/files** – stored under `tenants/{tenant_id}/...`, served only via authorised controller.

Tables without RLS (documented): `users` (needed for login lookup; protected by application scope), `sessions`, `cache`,
`jobs`, `failed_jobs`, `permissions` (global catalogue), `subscription_plans`, `metals`'s *system defaults* are copied per tenant.

## 4. RBAC

* `permissions` – global catalogue (`module.action`).
* `roles` – per tenant, `is_system` flag for seeded defaults (editable copies), never referenced by name in code.
* `user_role_assignments(user_id, role_id, location_id NULL)` – NULL = applies at every location the user is assigned to.
* **Effective permissions** = union of permissions of roles whose `location_id` is NULL or equals current location.
* Approval limits on role: `max_discount_percent`, `max_rate_override_percent`. Above limit → approval request.
* **Delegation rule** – a user can only grant permissions they themselves hold, and only assign locations they are assigned to.
  Users cannot edit their own roles. Enforced in `AccessService::assertCanDelegate()`.
* Cache invalidated through `users.permissions_version` bump.

## 5. Calculation engine (see `docs/CALCULATION_ENGINE.md`)

All arithmetic uses bcmath strings with 8-dp intermediate precision; weights stored NUMERIC(18,3), rates NUMERIC(20,6),
money NUMERIC(20,2).

## 6. Transaction boundaries

| Operation | One DB transaction containing |
|---|---|
| Finalise sale | idempotency key lock → rate snapshot → `SELECT … FOR UPDATE` on tags/pools → stock movements & balances → sale + items snapshot → exchange inward → payments → ledgers → journal → register movements → invoice number |
| Finalise purchase | items → stock inward (weighted-average cost update) → supplier ledger → journal |
| Exchange | items → old-metal batches → credit / payout → journal |
| Transfer dispatch / receive | lock source → movement out to in-transit / in-transit to destination |
| Return | validates against remaining returnable qty/weight → inward to *pending inspection* → credit note / refund → journal |
| Approval decision | lock request row → status change → execute approved action |

Idempotency: `Idempotency-Key` header required on transaction-creating endpoints; `idempotency_keys` row (unique per tenant+key)
stores the response; replays return the original response; concurrent duplicates serialise on the unique row.

## 7. Approval workflow

`approval_requests` – `type` (discount, rate_override, sale_cancel, refund, stock_adjustment, stock_transfer,
exchange, purchase, register_close), `status` (pending, approved, rejected, cancelled), requester, decider, reason,
decision note, JSON payload, polymorphic subject. Requesters cannot approve their own requests. Each type is authorised by its
own permission (e.g. `inventory.approve_transfer`). The Approvals inbox shows pending items the user can decide.

## 8. Assumptions

* Costing method: **weighted average** for bulk pools; specific cost for tagged items. FIFO is a documented pending item.
* Invoice rounding: round invoice total to nearest ₹1 (configurable: none / 1 / 0.10), round-off stored separately.
* Financial year April–March; invoice sequence per location per FY: `{prefix}/{FY}/{seq}`.
* Place of supply: customer state code (from GSTIN or address state) vs location state code → CGST+SGST or IGST.
* Default HSN 7113 (jewellery), GST 3 %. Making charges are taxed at the item's rate (composite supply); configurable per tax rate.
* Exchange credit is a separate settlement instrument (purchase from customer), never reduces taxable value.
* Local development uses database cache/queue (Redis not installed); Docker/production uses Redis.
