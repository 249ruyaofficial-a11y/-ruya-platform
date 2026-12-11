<?php
namespace Ruya\Queue\Jobs;

/**
 * RefreshMaterializedViewsJob
 *
 * The materialized views are private global caches. Refresh is delegated to a
 * tightly-scoped SECURITY DEFINER database function owned by ruya_migrate.
 * Do not refresh the cache relations directly from the web runtime role.
 */
class RefreshMaterializedViewsJob
{
    public string $queue = 'low';

    public function handle(array $payload, \Database $db): void
    {
        // System maintenance job; dispatched only with explicit global scope.
        $institutionId = $payload['institution_id'] ?? null;
        \Logger::info('RefreshMaterializedViewsJob started', [
            'institution_id' => $institutionId,
        ]);

        $start = hrtime(true);
        $result = $db->query('SELECT public.fn_refresh_all_views()');

        if (!$result) {
            \Logger::error('Materialized view refresh failed');
            throw new \RuntimeException('Database materialized view refresh failed');
        }

        \Logger::info('All tenant reporting caches refreshed', [
            'duration_ms' => (int)((hrtime(true) - $start) / 1e6),
        ]);
    }
}
