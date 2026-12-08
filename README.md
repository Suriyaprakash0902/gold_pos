# Swarna POS — Gold & Silver Jewellery POS SaaS

Multi-tenant, multi-location jewellery billing: weight & purity pricing, daily metal rates, VA / making / GST,
old gold & silver exchange, purchases, stock ledger, transfers, cash registers, approvals and reports.

| | |
|---|---|
| Backend | Laravel 12 (PHP 8.2+), Sanctum SPA cookies, PostgreSQL 17 with Row-Level Security |
| Frontend | React 18 + TypeScript, Vite, Tailwind 4, TanStack Query/Table, Zustand, Radix, Recharts |
| Docs | [Architecture & ER](docs/ARCHITECTURE.md) · [Calculation engine](docs/CALCULATION_ENGINE.md) · [API](docs/API.md) · [Operations, security & deployment](docs/OPERATIONS.md) · [User guides](docs/USER_GUIDES.md) · [Known limitations](docs/KNOWN_LIMITATIONS.md) |

## Run locally (Windows dev setup used to build this)

Prerequisites: PHP 8.2 with `pdo_pgsql`, `bcmath`; Composer; Node 22; PostgreSQL 17.

```bash
# one-time database roles (owner runs migrations, gold_app is the restricted runtime role → RLS applies)
psql -U root -d postgres -c "CREATE ROLE gold_app LOGIN PASSWORD 'gold_app_dev_1234' NOSUPERUSER NOBYPASSRLS"
#   …plus grants – see docker/postgres/init.sh

cd backend
composer install
php artisan migrate:fresh --database=pgsql_owner --force   # DDL as table owner
php artisan db:seed --force                                # plans, permissions, super admin, DEMO tenant
php artisan storage:link
php artisan serve --port=8000
php artisan queue:work      # background exports
php artisan schedule:work   # housekeeping

cd ../frontend
npm install
npx vite --port 5180        # proxies /api and /sanctum to :8000 (same origin)
```

Open http://127.0.0.1:5180

### Demo logins (development seed only – password `Demo@12345`)

| Email | Role | Locations |
|---|---|---|
| admin@demo.local | Business Admin | Coimbatore Main, Tiruppur Branch |
| manager@demo.local | Branch Manager (approves up to 10 % discount) | Main |
| cashier@demo.local | Cashier (2 % discount limit) | Main |
| sales@demo.local · inventory@ · purchase@ · accounts@ · reports@demo.local | other default roles | |
| branch.cashier@demo.local · branch.manager@demo.local | Branch staff | Tiruppur |
| superadmin@swarnapos.local / `SuperAdmin@2026` | Platform Super Admin (MFA set-up forced on first login) | |

Change `SUPER_ADMIN_PASSWORD` before seeding anything other than a dev database.

## Tests

```bash
cd backend && php vendor/bin/phpunit        # 68 tests: engine, sales, inventory, security/isolation, concurrency
cd frontend && npm run typecheck && npm run build
```

The test suite runs against `gold_saas_test` as the restricted `gold_app` role, so RLS is exercised for real.
