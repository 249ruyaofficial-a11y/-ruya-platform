# PostgreSQL tenant RLS rollout

This change adds database-enforced tenant filtering. It is **not** applied to any live database by merging the code.

## Required authentication role

The application now uses a separate `ruya_auth` login for identity-only operations that must happen before a tenant is selected (login, API-token lookup, MFA status, password reset, and user creation).

- `ruya_auth` must be a dedicated login with `NOBYPASSRLS`, no superuser/DDL privileges, and no membership in `ruya_app` or `ruya_migrate`.
- The PostgreSQL bootstrap script provisions it automatically on a fresh database.
- For an existing database, create the role as the trusted bootstrap administrator before deploying the application code:

```sql
CREATE ROLE ruya_auth
  WITH LOGIN PASSWORD 'REPLACE_WITH_A_LONG_RANDOM_PASSWORD'
  NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
GRANT CONNECT, TEMPORARY ON DATABASE ruya TO ruya_auth;
GRANT USAGE ON SCHEMA public TO ruya_auth;
```

Use the same generated password in both places:
- `.env`: `DB_AUTH_USER=ruya_auth`, `DB_AUTH_PASS=...`
- `.env.postgres`: `AUTH_DB_USER=ruya_auth`, `AUTH_DB_PASS=...`

Do not reuse the application, migration, or bootstrap passwords.

## Safe rollout order

The old application code cannot serve traffic after migration 038 enables user RLS, and the new code expects the `ruya_auth` grants created by migration 038. Perform this as one coordinated maintenance release:

1. Take and verify a restorable PostgreSQL backup.
2. Provision `ruya_auth` and configure the matching application/database environment variables.
3. Enter maintenance mode and stop web traffic, queue workers, and cron jobs.
4. Deploy the application code containing `AuthDatabase` and transaction-local tenant context while services remain stopped.
5. Apply migrations through the dedicated DDL role: `docker compose run --rm migrate`.
6. Run the two-tenant integration checks and verify the auth role can read identity data but cannot read tenant business tables.
7. Restart services, then verify password login, API tokens, MFA, password reset, tenant-scoped reads/writes, and queue/backup workers.
8. Keep rollback credentials and the pre-migration backup available until post-deployment verification completes.

## Data reconciliation before production

Migration 038 backfills legacy `payment_receipts`, `student_requests`, `audit_logs`, and `upload_audit_log` rows only when the owning user's institution membership is unambiguous. Rows with missing or multiple possible memberships are deliberately not assigned to an arbitrary institution; tenant roles will not see those rows until an operator reconciles them.

Review unresolved rows before rollout, for example:

```sql
SELECT 'payment_receipts' AS table_name, COUNT(*) AS unresolved
FROM payment_receipts WHERE institution_id IS NULL
UNION ALL
SELECT 'student_requests', COUNT(*)
FROM student_requests WHERE institution_id IS NULL
UNION ALL
SELECT 'audit_logs', COUNT(*)
FROM audit_logs WHERE institution_id IS NULL
UNION ALL
SELECT 'upload_audit_log', COUNT(*)
FROM upload_audit_log WHERE institution_id IS NULL;
```

Institution-neutral public courses and announcements remain readable under their explicit read policies; tenant roles cannot create or modify global catalogue rows/notices.

## Migration 039: relational and identity hardening

Migration 039 is a forward-only extension to migration 038. Apply it in the same
coordinated maintenance release; do not apply only the SQL file without the
matching application code.

It adds composite foreign keys so lessons, sections, quizzes, questions, and
attempt answers cannot be cross-linked across different parent records or
courses. It also requires enrolments, grades, receipts, requests, and teacher
notes to reference a membership in the same institution. These new constraints
are initially `NOT VALID`: PostgreSQL enforces them for newly inserted or
updated rows, while existing legacy rows remain available for controlled review.

Before validating legacy rows, run this report using the dedicated migration
connection:

```sql
SELECT issue_key, row_count
FROM public.v_ruya_integrity_findings
WHERE row_count > 0
ORDER BY issue_key;
```

The view contains counts only and is readable by `ruya_migrate`. Reconcile each
issue from verified business records; do not guess an institution or delete
historical academic/financial records. Once an issue is resolved and the count
is zero, validate its matching constraint individually using
`ALTER TABLE ... VALIDATE CONSTRAINT ...`. Keep unresolved legacy records
documented and do not mark the migration fully reconciled until all relevant
counts are zero.

Institution deletion is now restricted while institution-owned courses remain.
Archive or explicitly re-home those courses through an approved data operation;
never set their institution to NULL as a shortcut, because NULL is reserved for
the platform-wide public catalogue.

Quiz answer details and quiz reports now have tenant RLS. The application can
no longer read the underlying global materialized-report caches directly. It
must continue querying the existing `mv_*` names, which are now security-barrier
views filtered by the active tenant. The refresh worker calls
`public.fn_refresh_all_views()`; do not refresh the private `*_cache` relations
directly using the web role. Refreshes are non-concurrent because the prior
worker attempted `REFRESH ... CONCURRENTLY` inside the database wrapper's
transaction, which PostgreSQL does not permit. Schedule refreshes during a
low-traffic window because a non-concurrent refresh can briefly block readers.

MFA secrets and backup codes are scoped to the authenticated session user.
Pre-login MFA secret reads and one-time backup-code consumption now use the
dedicated `ruya_auth` connection. Pending MFA tokens cannot be selected or
deleted directly by either application role; they are inserted with an explicit
auth-user context and consumed through a one-time database function. Password
reset records likewise use `ruya_auth`; the ordinary application role no
longer has direct table access. API tokens are scoped to the current session
user for normal application operations.

## Security boundary

The application database connection supplies `ruya.tenant_id`, `ruya.user_id`, and the explicit system-bypass flag as transaction-local PostgreSQL settings. This prevents accidental cross-tenant access caused by missing query filters and ensures context is reset at transaction end. It does not make arbitrary SQL execution safe: a successful SQL injection running as the application role could set custom PostgreSQL settings. Parameterized queries, least-privilege roles, and input validation remain mandatory.

The global `users` identity table is RLS-protected too: `ruya_app` sees/updates users only through the active institution membership; the non-BYPASSRLS `ruya_auth` role has narrowly granted identity access. Global operational `process_audit_log` remains outside tenant RLS by design.


## Migration 040: authentication privilege correction

Migration 040 is a forward-only permission correction for the dedicated
authentication role. It grants only the password-reset sequence privileges
needed by the identity reset flow and INSERT-only access to create pending MFA
sessions. It deliberately does not grant SELECT, UPDATE, or DELETE on the
pending-session table; one-time consumption remains a separate controlled
operation. The matching application code establishes the auth-user context
inside the same transaction before inserting the pending session.


## Migration 041: actor and staff membership integrity

Migration 041 extends composite foreign keys to the people who create or
process institutional records. A course instructor, assignment teacher,
attendance teacher/student, grade teacher, institution staff member,
announcement author, receipt uploader/verifier, request submitter/processor,
and quiz-attempt student must reference a membership in the same institution.
Assignments, attendance, and quiz attempts receive an institution key derived
from their authoritative course/quiz parent. Constraints are initially
`NOT VALID`: new writes are protected immediately, while existing mismatches
are reported for controlled reconciliation before constraint validation.


Migration 041 also preserves the public-catalogue learning path: tenant members
can read quizzes for institution-neutral public courses and create their own
quiz attempts, lesson progress, assignment submissions, certificates, and
answer details only when their student membership belongs to the active
institution. This avoids treating public course content as tenant-owned while
keeping each learner's activity scoped to a real institutional membership.
