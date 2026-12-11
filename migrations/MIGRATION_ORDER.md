# Migration order

The CLI migration runner discovers every `.sql` file in this directory and applies
approved pending files in lexicographical filename order. Files whose header contains
`-- RUYA-MIGRATION: MANUAL-REVIEW` are listed as manual-review items and never auto-applied. The numeric prefixes are therefore
part of the migration contract; do not renumber or reorder an already released file.

Current sequence:

- `001_security_hardening.sql`
- `003_authorization.sql`
- `004_api_tokens.sql`
- `005_db_optimization.sql`
- `006_missing_indexes.sql`
- `007_exam_system.sql`
- `007b_security_logging.sql` — manual review only; not approved for automatic execution.
- `008_db_integrity.sql` — manual review only; not approved for automatic execution.
- `008b_saas_preparation.sql`
- `009_pg_integrity.sql`
- `010_materialized_views.sql`
- `011_pg_native.sql`
- `012_performance_tuning.sql`
- `013_security_hardening.sql`
- `014_job_queue.sql`
- `015_cache_security.sql`
- `016_health_and_cleanup.sql`
- `017_query_optimization.sql`
- `018_queue_and_notifications.sql`
- `019_api_stability.sql`
- `020_monitoring.sql`
- `021_password_resets.sql`
- `022_feature_flags.sql`
- `023_fulltext_search.sql`
- `024_rbac_dynamic.sql`
- `025_audit_trail.sql`
- `026_notification_center.sql`
- `027_backup_system.sql`
- `028_two_factor_auth.sql`
- `029_search_log.sql`
- `030_tenant_isolation_columns.sql`
- `031_missing_indexes.sql`
- `032_audit_tables.sql`
- `033_activity_log_partitioning.sql`
- `034_teacher_notes_tenant_scope.sql`
- `035_runtime_role_separation.sql`
- `036_job_queue_tenant_ownership.sql`
- `037_security_events_append_only.sql` — conditionally revokes UPDATE/DELETE on the optional security event log.
- `038_postgres_tenant_rls.sql` — enables transaction-context PostgreSQL RLS on institution-owned tables and course child records.
- `039_relational_integrity_hardening.sql` — adds composite relational constraints, tenant-scoped exam reports/answers, user-scoped MFA/API token/password-reset access, private reporting caches, caller-filtered views, and safe institution deletion behavior.
- `040_auth_sequence_and_mfa_insert_privileges.sql` — restores only the required password-reset sequence and MFA pending-session INSERT privileges for `ruya_auth`.\n- `041_composite_tenant_membership_integrity.sql` — adds same-institution foreign keys for instructors, teachers, staff, authors, submitters, processors, receipt actors, and quiz attempts.

## Rules

- Add new migrations with the next unused numeric prefix.
- Keep suffix variants (for example `007b`) only for historical compatibility.
- Never edit a migration after it has been applied in a shared environment; add a new
  forward-only migration instead.
- Verify the migration status with `php cli/migrate.php --status` before deployment.
- Apply migrations using `php cli/migrate.php`; this project does not use Laravel Artisan.
