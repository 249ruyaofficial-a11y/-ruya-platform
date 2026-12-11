-- =====================================================
-- 035_runtime_role_separation.sql
-- Keep runtime DML separate from DDL; only the four refreshable
-- materialized views are owned by the runtime role.
-- Run as ruya_migrate after roles are provisioned by the DB bootstrap.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 035 must run as ruya_migrate';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='ruya_app')
       OR NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='ruya_readonly') THEN
        RAISE EXCEPTION 'ruya_app and ruya_readonly must be provisioned before migration 035';
    END IF;
    IF NOT pg_has_role(current_user, 'ruya_app', 'MEMBER') THEN
        RAISE EXCEPTION 'ruya_migrate must be a member of ruya_app to transfer materialized view ownership';
    END IF;
END$$;

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ruya_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ruya_app;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO ruya_readonly;

ALTER DEFAULT PRIVILEGES FOR ROLE ruya_migrate IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ruya_app;
ALTER DEFAULT PRIVILEGES FOR ROLE ruya_migrate IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO ruya_app;
-- Do not default-grant EXECUTE on every future function. Add narrow grants
-- only for specific application entry points after reviewing their bodies.
ALTER DEFAULT PRIVILEGES FOR ROLE ruya_migrate IN SCHEMA public
    GRANT SELECT ON TABLES TO ruya_readonly;

-- The worker runs refresh jobs as ruya_app. Transfer only these views,
-- not the base tables, to avoid granting general DDL to the web runtime.
GRANT CREATE ON SCHEMA public TO ruya_app;
ALTER MATERIALIZED VIEW mv_student_progress OWNER TO ruya_app;
ALTER MATERIALIZED VIEW mv_institution_stats OWNER TO ruya_app;
ALTER MATERIALIZED VIEW mv_attendance_summary OWNER TO ruya_app;
ALTER MATERIALIZED VIEW mv_quiz_performance OWNER TO ruya_app;
REVOKE CREATE ON SCHEMA public FROM ruya_app;

REVOKE DELETE, UPDATE ON activity_log FROM ruya_app;
REVOKE DELETE, UPDATE ON audit_logs FROM ruya_app;
-- activity_log_legacy is the preserved pre-partitioning archive: app may read it, never mutate it.
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON activity_log_legacy FROM ruya_app;

SELECT 'Migration 035 complete: runtime DML separated from DDL' AS status;
