-- =====================================================
-- Phase 13: PostgreSQL Security Hardening
-- Least-privilege roles, schema protection, audit
-- =====================================================

-- ══════════════════════════════════════════════════
-- 1. Application roles — least privilege
-- ══════════════════════════════════════════════════

-- Roles are provisioned by the database bootstrap with separate strong secrets.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='ruya_app') THEN
        RAISE EXCEPTION 'ruya_app role must be provisioned before migrations';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='ruya_migrate') THEN
        RAISE EXCEPTION 'ruya_migrate role must be provisioned before migrations';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='ruya_readonly') THEN
        RAISE EXCEPTION 'ruya_readonly role must be provisioned before migrations';
    END IF;
END$$;

-- ══════════════════════════════════════════════════
-- 2. Revoke public schema access
-- ══════════════════════════════════════════════════
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
REVOKE ALL    ON SCHEMA public FROM PUBLIC;
GRANT  USAGE  ON SCHEMA public TO ruya_app;
GRANT  USAGE  ON SCHEMA public TO ruya_readonly;
GRANT  ALL    ON SCHEMA public TO ruya_migrate;

-- ══════════════════════════════════════════════════
-- 3. ruya_app — DML only (no DDL, no DROP)
-- ══════════════════════════════════════════════════
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES    IN SCHEMA public TO ruya_app;
GRANT USAGE, SELECT                  ON ALL SEQUENCES IN SCHEMA public TO ruya_app;
-- Do not blanket-grant EXECUTE on every function: extension-owned functions
-- (for example pg_stat_statements_reset) are not owned by ruya_migrate, so
-- this grant fails under least-privilege credentials. PostgreSQL's default
-- PUBLIC EXECUTE remains in effect; grant extra access only per app function
-- when a concrete caller requires it, using that function's owner.

-- Default privileges for future tables
ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES    TO ruya_app;
ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT USAGE, SELECT                  ON SEQUENCES TO ruya_app;

-- ══════════════════════════════════════════════════
-- 4. ruya_readonly — SELECT only
-- ══════════════════════════════════════════════════
GRANT SELECT ON ALL TABLES IN SCHEMA public TO ruya_readonly;
GRANT SELECT ON ALL SEQUENCES IN SCHEMA public TO ruya_readonly;

ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT SELECT ON TABLES TO ruya_readonly;

-- ══════════════════════════════════════════════════
-- 5. ruya_migrate — full DDL (for migrations only)
-- ══════════════════════════════════════════════════
GRANT ALL ON ALL TABLES    IN SCHEMA public TO ruya_migrate;
GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO ruya_migrate;
GRANT ALL ON SCHEMA public                  TO ruya_migrate;

-- ══════════════════════════════════════════════════
-- 6. Sensitive table protection
-- activity_log و security_events: app يكتب فقط، لا يحذف
-- ══════════════════════════════════════════════════
REVOKE DELETE ON activity_log    FROM ruya_app;
REVOKE DELETE ON security_events FROM ruya_app;
REVOKE UPDATE ON activity_log    FROM ruya_app;
REVOKE UPDATE ON security_events FROM ruya_app;

-- ══════════════════════════════════════════════════
-- 7. Password protection on users table
-- تأكد أن password column لا يظهر في SELECT * للـ API
-- ══════════════════════════════════════════════════
-- الحل: revoke SELECT على عمود password من ruya_app
-- لكن لا يزال login query يحتاجه — استخدم column-level security
-- بدلاً من ذلك: نفّذ column privilege
REVOKE SELECT (password) ON users FROM ruya_readonly;
-- ruya_app تحتفظ بصلاحية password للـ login — مقبول

-- ══════════════════════════════════════════════════
-- 8. pg_hba.conf recommendations
-- ══════════════════════════════════════════════════
-- أضف في pg_hba.conf:
--
-- # Application user — local only (or SSL)
-- host  ruya  ruya_app      127.0.0.1/32   scram-sha-256
-- host  ruya  ruya_app      ::1/128        scram-sha-256
--
-- # Migration user — localhost only
-- host  ruya  ruya_migrate  127.0.0.1/32   scram-sha-256
--
-- # Read-only — localhost only
-- host  ruya  ruya_readonly 127.0.0.1/32   scram-sha-256
--
-- # Block remote superuser access
-- host  all   postgres      0.0.0.0/0      reject
--
-- # SSL required for remote connections
-- hostssl ruya ruya_app     0.0.0.0/0      scram-sha-256

-- ══════════════════════════════════════════════════
-- 9. SSL enforcement check
-- ══════════════════════════════════════════════════
-- تحقق من SSL status:
-- SHOW ssl;
-- SELECT * FROM pg_stat_ssl WHERE pid = pg_backend_pid();

-- ══════════════════════════════════════════════════
-- 10. Search path hardening
-- يمنع search_path injection attacks
-- ══════════════════════════════════════════════════
-- Role search_path values are set by the bootstrap superuser before
-- application traffic is enabled; the migration role cannot alter peer roles.

-- ══════════════════════════════════════════════════
-- 11. Login audit trigger
-- يسجّل كل login/logout في security_events تلقائياً
-- ══════════════════════════════════════════════════
CREATE OR REPLACE FUNCTION fn_audit_user_login()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
BEGIN
    -- تسجيل last_login updates كـ audit event
    IF OLD.last_login IS DISTINCT FROM NEW.last_login THEN
        INSERT INTO security_events (
            event_type, user_id, ip_address, details, created_at
        ) VALUES (
            'login_update',
            NEW.user_id,
            NEW.last_ip,
            jsonb_build_object(
                'prev_login', OLD.last_login,
                'new_login',  NEW.last_login
            ),
            NOW()
        );
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_audit_login ON users;
CREATE TRIGGER trg_audit_login
    AFTER UPDATE ON users
    FOR EACH ROW
    WHEN (OLD.last_login IS DISTINCT FROM NEW.last_login)
    EXECUTE FUNCTION fn_audit_user_login();

-- ══════════════════════════════════════════════════
-- 12. Prepared statements — enforce via PDO config
-- Already set in core/Database.php:
--   PDO::ATTR_EMULATE_PREPARES => false
-- This forces true server-side prepared statements
-- which are immune to SQL injection ✅
-- ══════════════════════════════════════════════════

-- ══════════════════════════════════════════════════
-- 13. Verify no superuser access needed by app
-- ══════════════════════════════════════════════════
-- SELECT rolsuper, rolcreaterole, rolcreatedb
-- FROM pg_roles WHERE rolname = 'ruya_app';
-- Should return: f | f | f

SELECT 'Phase 13 security hardening complete' AS status;
