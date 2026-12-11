-- =====================================================
-- 037_security_events_append_only.sql
-- Restore append-only permissions for optional security event logs.
--
-- Migration 007b is intentionally manual-review-only and may or may not
-- have been applied by an operator. Migration 035 grants broad DML rights
-- to ruya_app on existing tables, so this forward-only migration corrects
-- that grant when the optional table is present.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 037 must run as ruya_migrate';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ruya_app') THEN
        RAISE EXCEPTION 'ruya_app role must be provisioned before migration 037';
    END IF;

    -- security_events is created only by the manual-review migration 007b.
    -- Do not fail clean installations where that optional table is absent.
    IF to_regclass('public.security_events') IS NOT NULL THEN
        EXECUTE 'REVOKE UPDATE, DELETE ON TABLE public.security_events FROM ruya_app';

        -- Fail closed if another grant path still gives the runtime role
        -- mutation rights; a silent partial revoke would undermine the policy.
        IF has_table_privilege('ruya_app', 'public.security_events', 'UPDATE')
           OR has_table_privilege('ruya_app', 'public.security_events', 'DELETE') THEN
            RAISE EXCEPTION
                'ruya_app still has UPDATE or DELETE on security_events through another grant path';
        END IF;
    END IF;
END;
$$;

SELECT 'Migration 037 complete: security_events is append-only for ruya_app when present' AS status;
