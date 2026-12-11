-- =====================================================
-- 040_auth_sequence_and_mfa_insert_privileges.sql
-- Forward-only correction for auth-role operations.
-- The auth role may create a one-time MFA pending token only
-- for its transaction-local auth user; it cannot read/delete it.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 040 must run as ruya_migrate';
    END IF;
END;
$$;

GRANT USAGE, SELECT ON SEQUENCE public.password_resets_id_seq TO ruya_auth;
GRANT INSERT ON TABLE public.mfa_pending_sessions TO ruya_auth;

-- Reassert least privilege if a previous grant path was broader.
REVOKE SELECT, UPDATE, DELETE, TRUNCATE ON TABLE public.mfa_pending_sessions
    FROM PUBLIC, ruya_app, ruya_readonly, ruya_auth;

-- INSERT is deliberately re-granted after the broad revoke.
GRANT INSERT ON TABLE public.mfa_pending_sessions TO ruya_auth;

SELECT 'Migration 040 complete: restricted auth sequence and MFA insert access' AS status;
