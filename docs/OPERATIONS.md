# Operations: deployment, security, backup & recovery

## Environments
| | Development | Staging | Production |
|---|---|---|---|
| Env file | `backend/.env` | `.env.staging` | `.env.production` (secret store, never in git) |
| `APP_ENV` / `APP_DEBUG` | local / true | staging / false | production / false |
| Cache, queue, session | database | redis | redis |
| Demo data | yes | no (`SKIP_DEMO=true`) | **never** |

## Deploy (Docker)
1. Put TLS certs in `docker/certs/` (or terminate TLS at a load balancer and drop the 443 block).
2. Create `.env.production` from `backend/.env.example`: `APP_KEY` (`php artisan key:generate --show`), DB owner/app passwords,
   `REDIS_PASSWORD`, `SESSION_SECURE_COOKIE=true`, `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS=pos.yourdomain.com`, `APP_URL`,
   `SUPER_ADMIN_EMAIL/PASSWORD`, `SKIP_DEMO=true`.
3. `docker compose --env-file .env.production up -d --build` → `migrate` service runs migrations as the owner role.
4. First time only: `docker compose run --rm app php artisan db:seed --force` (plans, permissions, super admin).
5. Sign in as super admin → forced MFA set-up → onboard businesses.

Upgrades: build → `docker compose run --rm migrate` → `docker compose up -d`. Migrations are additive; never edit an applied migration.

## Security checklist
- [x] Tenant from authenticated user only; `X-Location-Id` verified on every request; tenant middleware runs **before** route-model binding.
- [x] Eloquent tenant/location global scopes + PostgreSQL **RLS (FORCE)** with a NOSUPERUSER/NOBYPASSRLS runtime role.
- [x] Composite `(tenant_id, id)` foreign keys – rows cannot reference another tenant's records.
- [x] Context reset after each request and queue job (pooled / long-lived connections safe).
- [x] Permission checks on every endpoint (server side); UI hides what the user cannot do.
- [x] Anti-escalation: users grant only permissions & locations they hold; no self-editing; approval limits ≤ own limits.
- [x] Maker-checker approvals (requester ≠ approver enforced in DB), single-use expiring tokens.
- [x] Argon2id passwords, lockout after 5 failures (15 min), login throttling, session regeneration, sessions revoked on password reset / suspension.
- [x] Mandatory TOTP MFA for super admin; optional for staff. Support access read-only, time-limited, reason required, audited in tenant log, DB session set read-only.
- [x] CSRF (Sanctum), HttpOnly + SameSite cookies, encrypted sessions, same-origin SPA (no CORS surface).
- [x] Security headers, CSP (nginx), HSTS, no stack traces in production (`request_id` reference only).
- [x] Append-only audit log, stock ledger, party ledgers, journal lines, cash movements, rate history (DB triggers + revoked UPDATE/DELETE).
- [x] Sensitive data masking (mobile, PAN, ID proof) and cost/profit hidden without permission; audit redaction of secrets.
- [x] CSV formula-injection guard in exports; uploads validated (type, size, dimensions); exports stored per tenant and served only to their owner.
- [x] `composer audit` and `npm audit` in CI.
- [ ] External penetration test before go-live (recommended).

## Backup & disaster recovery
* **Continuous WAL archiving** is enabled in compose (`archive_command` → `/backups/wal`). Mount that path on separate, encrypted storage.
* **Nightly base backup** (cron on the host):
  ```bash
  docker compose exec -T postgres pg_basebackup -U $DB_OWNER_USERNAME -D - -Ft -z -X fetch \
    | gpg --encrypt -r backup@yourco > /secure/backups/base-$(date +%F).tar.gz.gpg
  ```
  plus a logical dump for portability: `pg_dump -Fc gold_saas | gpg … > dump-$(date +%F).dump.gpg`.
* Retention: 7 daily, 4 weekly, 12 monthly (prune with your storage lifecycle rules). Copy off-site.
* **Point-in-time restore**: restore the latest base backup into a fresh data dir, set `restore_command='cp /backups/wal/%f %p'`
  and `recovery_target_time='YYYY-MM-DD HH:MM:SS+05:30'`, create `recovery.signal`, start postgres, verify, promote.
* **Restore test monthly**: restore last night's dump into a scratch DB and run `php artisan migrate:status` plus
  `SELECT journal_entry_id FROM journal_entry_lines GROUP BY 1 HAVING SUM(debit)<>SUM(credit)` (must return 0 rows).
* Backups are never downloadable from the admin UI.
* RPO ≈ minutes (WAL), RTO ≈ 1 h for a single-server install.

## Monitoring
* Health: `GET /api/health` (DB check) and `/up`. Point uptime monitoring at both.
* Logs: daily rotated, every line carries `request_id`; ship `storage/logs` to your log platform.
* Slow queries: `log_min_duration_statement=500` ms in postgres.
* Queue: super admin dashboard shows pending/failed jobs; `php artisan queue:failed`.
* Security events: platform "Security & activity" tab (failed logins, support sessions, admin actions).

## Production readiness checklist
- [ ] Real secrets in a secret manager; `.env*` never committed
- [ ] TLS certificate & HTTPS redirect verified; `SESSION_SECURE_COOKIE=true`
- [ ] `APP_DEBUG=false`, config/route caches built (container start does this)
- [ ] Super admin password changed + MFA enrolled
- [ ] Backups + WAL archive on encrypted off-site storage; first restore test done
- [ ] Load test billing (target: cached reads < 200 ms, finalise < 1 s) with production-like data – **not yet performed**
- [ ] GST invoice format reviewed by the business's CA (see KNOWN_LIMITATIONS)
