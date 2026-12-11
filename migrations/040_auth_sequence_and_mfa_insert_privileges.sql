-- =====================================================
-- 040_auth_sequence_and_mfa_insert_privileges.sql
-- Forward-only correction for auth-role operations.
-- The auth role creates and consumes MFA pending tokens only through
-- narrowly scoped SECURITY DEFINER functions; it has no table privileges.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 040 must run as ruya_migrate';
    END IF;
END;
$$;

GRANT USAGE, SELECT ON SEQUENCE public.password_resets_id_seq TO ruya_auth;
-- Revoke every direct table privilege. The SECURITY DEFINER entry points
-- in migration 039 are the only permitted access path for ruya_auth.
REVOKE ALL ON TABLE public.mfa_pending_sessions
    FROM PUBLIC, ruya_app, ruya_readonly, ruya_auth;

SELECT 'Migration 040 complete: restricted auth sequence and MFA insert access' AS status;
